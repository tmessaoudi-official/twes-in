<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\DocumentNames;
use App\Fiscal\Domain\Model\Unit;
use App\Module\Customers\Application\PartyAtIssueSettings;
use App\Module\Purchases\Application\Receivers\ChooseReceiptReceiver;
use App\Module\Purchases\Application\Receivers\GoodsReceiptNotFound;
use App\Module\Purchases\Application\Receivers\PurchaseReceiptSettings;
use App\Module\Purchases\Domain\Exception\InvalidPurchaseOrder;
use App\Module\Purchases\Domain\Exception\PurchaseOrderTransitionRefused;
use App\Module\Purchases\Domain\Model\GoodsReceipt;
use App\Module\Purchases\Domain\Model\GoodsReceiptLine;
use App\Module\Purchases\Domain\Model\PurchaseOrder;
use App\Module\Purchases\Domain\Model\PurchaseOrderLine;
use App\Module\Purchases\Domain\Repository\PurchaseOrderRepository;
use App\Module\Purchases\Domain\ValueObject\ReceivedGoods;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Receivers\ReceiverChoice;
use App\Shared\Application\Transactions;
use App\Shared\Domain\ValueObject\Receiver;
use App\Shared\Domain\ValueObject\Refusal;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Application\Numbering\AllocateNumber;
use App\Tenancy\Application\Numbering\NoNumberingSeries;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Application\PrintedWordings;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * An order past its draft: sent (numbered, in the transaction that stores it, keeping who the vendor was that day and
 * how the order prints),
 * received in parts, each receipt putting its goods on the shelves in the same transaction, then closed short or
 * cancelled when nothing came. The order is held for every move, so two receipts typed at once cannot both bring the
 * last of a line. Every move is audited.
 */
final readonly class PurchaseOrderWorkflow implements DeclaresAuditActions
{
    public const string DOCUMENT_TYPE = 'purchase_order';
    public const string SENT = 'purchase_order.sent';
    public const string RECEIVED = 'purchase_order.received';
    public const string CLOSED = 'purchase_order.closed';
    public const string CANCELLED = 'purchase_order.cancelled';
    public const string RECEIVER_CORRECTED = 'purchase_order.receiver_corrected';
    public const string RECEIPT_CANCELLED = 'purchase_order.receipt_cancelled';

    public function __construct(
        private PurchaseOrderRepository $orders,
        private OrderVendors $vendors,
        private OrderProducts $products,
        private StockIntake $stock,
        private AllocateNumber $numbers,
        private Transactions $transactions,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private ChooseReceiptReceiver $receivers,
        private ReadSetting $settings,
        private DocumentNames $names,
        private CompanyLogo $logos,
        private PrintedWordings $wordings,
    ) {
    }

    /**
     * @throws PurchaseOrderNotFound
     * @throws PurchaseOrderTransitionRefused
     * @throws InvalidPurchaseOrder
     * @throws NoNumberingSeries              when the order's establishment numbers no purchase order
     * @throws InvalidNumbering               when the company's day comes before the month of the series' last number
     * @throws PurchaseOrderNumberTaken       when another establishment of the company already gave the number
     */
    public function send(Company $company, Uuid $id, ?Uuid $actorUserId): PurchaseOrder
    {
        return $this->transactions->run(function () use ($company, $id, $actorUserId): PurchaseOrder {
            // Held and read as it stands before the series: a request that read the draft before another sent it is
            // refused here, and takes no number.
            $order = $this->locked($company, $id);
            $order->assertDraft('is sent', sending: true);
            if ([] === $order->getLines()) {
                throw new InvalidPurchaseOrder('lines', 'An order is sent with at least one line.', 'lines_required');
            }
            $vendor = $this->vendors->ofId($company, $order->getVendorId())
                ?? throw new InvalidPurchaseOrder('vendorId', 'The vendor of this order is gone: choose another.', 'unknown_choice');
            // A draft put back from the bin after a merge still names the vendor merged away, which the merge never moved.
            if (null !== $vendor->keptNumber) {
                throw new InvalidPurchaseOrder('vendorId', \sprintf('The vendor %s was merged into %s: an order sent names the vendor kept.', $vendor->number, $vendor->keptNumber), 'vendor_merged_draft', ['number' => $vendor->number, 'kept' => $vendor->keptNumber]);
            }
            // A vendor deactivated since the draft was written, where the company refuses it a new document.
            if (!$vendor->active && PartyAtIssueSettings::REFUSED === $this->settings->text(new SettingContext($company), PartyAtIssueSettings::INACTIVE_PARTY)) {
                throw new InvalidPurchaseOrder('vendorId', \sprintf('The vendor %s is retired.', $vendor->number), 'vendor_deactivated', ['number' => $vendor->number]);
            }
            $this->refuseMergedProducts($company, $order);
            $allocated = $this->numbers->allocate($company, $order->getEstablishment(), self::DOCUMENT_TYPE);
            if ($this->orders->numberTaken($company->getId(), $allocated->number)) {
                throw new PurchaseOrderNumberTaken(\sprintf('The number %s is already on another purchase order of this company: give the purchase order series of establishment %s a format with {EST}, so that establishments number apart.', $allocated->number, $order->getEstablishment()->getCode()), $allocated->number, $order->getEstablishment()->getCode(), self::DOCUMENT_TYPE);
            }
            // The vendor's codes as the order goes out, whatever was last read when the draft was saved.
            $order->keepVendorCodes($this->products->vendorCodes($company, $order->getVendorId(), \array_map(static fn (PurchaseOrderLine $line): Uuid => $line->getProductId(), $order->getLines())));
            $printing = PurchaseOrderPrinting::today($this->settings, $order);
            $units = \array_map(static fn (PurchaseOrderLine $line): Unit => $line->getUnit(), $order->getLines());
            $order->send($allocated->number, $allocated->issueDate, VendorCard::of($vendor), $printing, $this->names->now($company, $printing->language, $units), $this->clock->now(), logo: $this->logos->currentFile($company), wording: $this->wordings->inForce($company->getId(), $printing->language));
            $this->orders->save($order);
            $this->record($company, $order, self::SENT, ['number' => $allocated->number], $actorUserId);

            return $order;
        });
    }

    /**
     * Such a draft names a product merged away as it may name such a vendor: the vendor would be asked for a reference
     * the shop no longer keeps, without its own code for it, which went to the product kept.
     *
     * @throws InvalidPurchaseOrder
     */
    private function refuseMergedProducts(Company $company, PurchaseOrder $order): void
    {
        $products = [];
        foreach ($this->products->ofIds($company, \array_map(static fn (PurchaseOrderLine $line): Uuid => $line->getProductId(), $order->getLines())) as $product) {
            $products[$product->id->toRfc4122()] = $product;
        }
        foreach ($order->getLines() as $index => $line) {
            $product = $products[$line->getProductId()->toRfc4122()] ?? null;
            if (null !== $product?->keptReference) {
                throw new InvalidPurchaseOrder(\sprintf('lines[%d].productId', $index), \sprintf('The product %s was merged into %s: an order sent names the product kept.', $product->reference, $product->keptReference), 'product_merged_choose', ['reference' => $product->reference, 'kept' => $product->keptReference]);
            }
        }
    }

    /**
     * Records goods that arrived on `$receivedOn`, a day of the company's, and puts them on the shelves. What one unit
     * cost is the person's to say when they may read costs, and the order's price when they leave it out; for anyone
     * else it is the order's price, and a line the order gave no price is left for a cost reader to complete. Who
     * received is a member of the company or a name typed, as the company's « Reçu par » rule asks.
     *
     * @param list<ReceivedGoods> $goods
     *
     * @throws PurchaseOrderNotFound
     * @throws PurchaseOrderTransitionRefused
     * @throws InvalidPurchaseOrder
     */
    public function receive(Company $company, Uuid $id, \DateTimeImmutable $receivedOn, ?string $supplierReference, array $goods, bool $seesCost, ?IntakeCost $apply, ?Uuid $actorUserId, ?ReceiverChoice $receivedBy = null): GoodsReceipt
    {
        return $this->transactions->run(function () use ($company, $id, $receivedOn, $supplierReference, $goods, $seesCost, $apply, $actorUserId, $receivedBy): GoodsReceipt {
            $order = $this->locked($company, $id);
            $receiver = $this->receiver($company, $receivedBy, null);
            $now = $this->clock->now();
            $today = new \DateTimeImmutable($now->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d'));
            if (!$seesCost) {
                // Whoever may not read costs gives none: a cost sent anyway is not theirs to set.
                $goods = \array_map(static fn (ReceivedGoods $part): ReceivedGoods => new ReceivedGoods($part->orderLineId, $part->locationId, $part->quantity, $part->lotCode, $part->lotExpiresOn), $goods);
            }
            $receipt = $order->receive($receivedOn, $today, $supplierReference, $goods, $actorUserId, $now, PurchaseReceiptSettings::receiverRule($this->settings, $company), $receiver, PurchaseReceiptSettings::overReceiptTolerance($this->settings, $company));

            $lines = [];
            foreach ($receipt->getLines() as $line) {
                $cost = $line->getUnitCost() ?? $line->getOrderLine()->getUnitPriceNet();
                $lines[] = new IntakeLine($line->getId(), $line->getOrderLine()->getProductId(), $line->getOrderLine()->getUnit()->getId(), $line->getLocationId(), $line->getQuantity(), $line->getLotCode(), $line->getLotExpiresOn(), $cost, !$seesCost && null === $cost);
            }
            if ([] === $lines) {
                throw new \LogicException('The order records no receipt without lines.');
            }
            try {
                $this->stock->receive($company, new IntakeDocument($order->getVendorId(), $receipt->getSupplierReference(), $receipt->getReceivedOn(), $order->getId(), $order->getNumber() ?? throw new \LogicException('An order goods arrive against was sent, and numbered.')), $lines, $seesCost ? $apply : null, $actorUserId);
            } catch (IntakeRefused $refused) {
                throw new InvalidPurchaseOrder(null === $refused->index ? $refused->field : \sprintf('lines[%d].%s', $refused->index, $refused->field), $refused->getMessage(), $refused->reason, $refused->params);
            }
            $this->orders->save($order);
            $this->record($company, $order, self::RECEIVED, ['receiptId' => $receipt->getId()->toRfc4122(), 'status' => $order->getStatus()->value], $actorUserId);

            return $receipt;
        });
    }

    /**
     * « Annuler cette réception »: a receipt recorded by mistake, its goods taken off the shelves in the same
     * transaction and expected again by the order. What the stock refuses, goods counted or gone since, refuses it whole.
     *
     * @param bool $seesCost whether whoever cancels reads costs, so what the receipt leaves of them is said with its figures
     *
     * @throws PurchaseOrderNotFound
     * @throws GoodsReceiptNotFound           when the order has no receipt of that id
     * @throws PurchaseOrderTransitionRefused
     */
    public function cancelReceipt(Company $company, Uuid $id, Uuid $receiptId, bool $seesCost, ?Uuid $actorUserId): PurchaseOrder
    {
        return $this->transactions->run(function () use ($company, $id, $receiptId, $seesCost, $actorUserId): PurchaseOrder {
            $order = $this->locked($company, $id);
            if (!$order->hasReceipt($receiptId)) {
                throw new GoodsReceiptNotFound('No such receipt of this order.');
            }
            $receipt = $order->cancelReceipt($receiptId, $this->clock->now(), $actorUserId);
            $lines = \array_map(static fn (GoodsReceiptLine $line): Uuid => $line->getId(), $receipt->getLines());
            if ([] === $lines) {
                throw new \LogicException('The order records no receipt without lines.');
            }
            try {
                $this->stock->takeBack($company, $lines, $seesCost, $actorUserId);
            } catch (IntakeRefused $refused) {
                throw new PurchaseOrderTransitionRefused($refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params);
            }
            $this->orders->save($order);
            $this->record($company, $order, self::RECEIPT_CANCELLED, ['receiptId' => $receiptId->toRfc4122(), 'status' => $order->getStatus()->value], $actorUserId);

            return $order;
        });
    }

    /**
     * Who received a receipt's goods, put right, or nobody when someone was named by mistake. Recorded on the order by
     * the field it changed, never the name: the journal keeps no one's name. The same receiver sent again changes and
     * records nothing.
     *
     * @throws PurchaseOrderNotFound
     * @throws GoodsReceiptNotFound  when the order has no receipt of that id
     * @throws InvalidPurchaseOrder
     */
    public function correctReceiver(Company $company, Uuid $id, Uuid $receiptId, ?ReceiverChoice $receivedBy, ?Uuid $actorUserId): PurchaseOrder
    {
        return $this->transactions->run(function () use ($company, $id, $receiptId, $receivedBy, $actorUserId): PurchaseOrder {
            $order = $this->locked($company, $id);
            $receipt = $order->receipt($receiptId) ?? throw new GoodsReceiptNotFound('No such receipt of this order.');
            $receiver = $this->receiver($company, $receivedBy, $receipt->receiver());
            if ($order->correctReceiver($receiptId, PurchaseReceiptSettings::receiverRule($this->settings, $company), $receiver, $this->clock->now(), $actorUserId)) {
                $this->orders->save($order);
                $this->record($company, $order, self::RECEIVER_CORRECTED, ['fields' => ['receivedBy']], $actorUserId);
            }

            return $order;
        });
    }

    /**
     * @throws PurchaseOrderNotFound
     * @throws PurchaseOrderTransitionRefused
     */
    public function close(Company $company, Uuid $id, ?Uuid $actorUserId): PurchaseOrder
    {
        return $this->transactions->run(function () use ($company, $id, $actorUserId): PurchaseOrder {
            $order = $this->locked($company, $id);
            $order->close($this->clock->now());
            $this->orders->save($order);
            $this->record($company, $order, self::CLOSED, [], $actorUserId);

            return $order;
        });
    }

    /**
     * @throws PurchaseOrderNotFound
     * @throws PurchaseOrderTransitionRefused
     */
    public function cancel(Company $company, Uuid $id, ?Uuid $actorUserId): PurchaseOrder
    {
        return $this->transactions->run(function () use ($company, $id, $actorUserId): PurchaseOrder {
            $order = $this->locked($company, $id);
            $order->cancel($this->clock->now());
            $this->orders->save($order);
            $this->record($company, $order, self::CANCELLED, [], $actorUserId);

            return $order;
        });
    }

    /**
     * Who the person named, a member or a name typed; null for nobody; `$current` when that is who they named again.
     *
     * @throws InvalidPurchaseOrder
     */
    private function receiver(Company $company, ?ReceiverChoice $receivedBy, ?Receiver $current): ?Receiver
    {
        $receiver = $this->receivers->receiver($company, $receivedBy, $current);
        if ($receiver instanceof Refusal) {
            throw new InvalidPurchaseOrder('receivedBy', $receiver->message, $receiver->reason, $receiver->params);
        }

        return $receiver;
    }

    private function locked(Company $company, Uuid $id): PurchaseOrder
    {
        return $this->orders->lockedOfIdInCompany($id, $company->getId()) ?? throw new PurchaseOrderNotFound();
    }

    /** @param array<string, mixed> $changes */
    private function record(Company $company, PurchaseOrder $order, string $action, array $changes, ?Uuid $actorUserId): void
    {
        $this->audit->record(new AuditEntry(ManagePurchaseOrders::ENTITY_TYPE, $order->getId(), $action, $actorUserId, $changes, $company->getId()));
    }

    public function auditActions(): array
    {
        return [
            self::CANCELLED => new Recorded(ManagePurchaseOrders::ENTITY_TYPE, AuditScope::Company),
            self::CLOSED => new Recorded(ManagePurchaseOrders::ENTITY_TYPE, AuditScope::Company),
            self::RECEIPT_CANCELLED => new Recorded(ManagePurchaseOrders::ENTITY_TYPE, AuditScope::Company),
            self::RECEIVED => new Recorded(ManagePurchaseOrders::ENTITY_TYPE, AuditScope::Company),
            self::RECEIVER_CORRECTED => new Recorded(ManagePurchaseOrders::ENTITY_TYPE, AuditScope::Company),
            self::SENT => new Recorded(ManagePurchaseOrders::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
