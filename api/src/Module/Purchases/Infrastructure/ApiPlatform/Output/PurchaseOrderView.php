<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Infrastructure\ApiPlatform\Output;

use App\Fiscal\Application\CurrencyScales;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Module\Purchases\Application\OrderProducts;
use App\Module\Purchases\Application\Printing\PurchaseOrderPrintSettings;
use App\Module\Purchases\Application\Receivers\PurchaseReceiptSettings;
use App\Module\Purchases\Application\VendorNames\VendorNamesShown;
use App\Module\Purchases\Domain\Model\PurchaseOrder;
use App\Module\Purchases\Domain\ValueObject\PurchaseOrderStatus;
use App\Module\Purchases\Infrastructure\ApiPlatform\Resource\PurchaseOrderResource;
use App\Records\Application\DraftCancels;
use App\Settings\Application\ReadSetting;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Psr\Clock\ClockInterface;

/**
 * How every orders endpoint answers an order: its prices and costs only to whoever may read costs, its net amounts at
 * the company's currency scale, and how each ordered product is tracked today, read once for a whole page, so a receipt
 * knows which lines name a lot.
 */
final readonly class PurchaseOrderView
{
    public function __construct(private OrderProducts $products, private VendorNamesShown $vendorNames, private CompanyGuard $guard, private CurrencyScales $scales, private ReadSetting $settings, private DraftCancels $drafts, private ClockInterface $clock)
    {
    }

    /** One order, with the company's « Reçu par » rule its receipts are recorded and put right under, read once. */
    public function of(PurchaseOrder $order): PurchaseOrderResource
    {
        $resource = $this->page([$order])[0];
        $resource->receiverRule = PurchaseReceiptSettings::receiverRule($this->settings, $order->getCompany())->value;

        return $resource;
    }

    /**
     * @param list<PurchaseOrder> $orders one company's
     *
     * @return list<PurchaseOrderResource>
     */
    public function page(array $orders): array
    {
        if ([] === $orders) {
            return [];
        }
        $company = $orders[0]->getCompany();
        $seesCost = $this->guard->may($company, ProductPermission::COST_READ);
        $printable = $seesCost || PurchaseOrderPrintSettings::printsWithoutPrices($this->settings, $company);
        $scale = $this->scales->of($company->getCurrency());
        $tolerance = PurchaseReceiptSettings::overReceiptTolerance($this->settings, $company);
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d'), new \DateTimeZone('UTC'));
        $lateBefore = PurchaseReceiptSettings::lateBefore($this->settings, $company, $today);
        $named = [];
        foreach ($orders as $order) {
            foreach ($order->getLines() as $line) {
                $named[$line->getProductId()->toRfc4122()] = $line->getProductId();
            }
        }
        $tracking = [];
        foreach ([] === $named ? [] : $this->products->ofIds($company, array_values($named)) as $product) {
            $tracking[$product->id->toRfc4122()] = $product->tracking;
        }

        // An order names its vendor as it was saved or sent; the list shows the vendor standing for it now, the one kept
        // when it was merged away, unless the company names the one recorded; a sent order's printed vendor stays in its
        // snapshot either way.
        $vendors = [];
        foreach ($orders as $order) {
            $vendors[$order->getVendorId()->toRfc4122()] = $order->getVendorId();
        }
        $shown = $this->vendorNames->of($company, array_values($vendors)) ?? [];

        $drafts = array_values(array_map(static fn (PurchaseOrder $order) => $order->getId(), array_filter($orders, static fn (PurchaseOrder $order): bool => PurchaseOrderStatus::Draft === $order->getStatus())));
        $deleteAlone = $this->drafts->notOffered($company, 'purchase_order', $drafts);

        return array_map(static function (PurchaseOrder $order) use ($seesCost, $printable, $scale, $tracking, $tolerance, $shown, $deleteAlone, $lateBefore): PurchaseOrderResource {
            $resource = PurchaseOrderResource::of($order, $seesCost, $scale, $tracking, $tolerance);
            $resource->offersCancel = !isset($deleteAlone[$order->getId()->toRfc4122()]);
            $resource->printable = $printable;
            $awaited = PurchaseOrderStatus::Sent === $order->getStatus() || PurchaseOrderStatus::PartlyReceived === $order->getStatus();
            $resource->late = $awaited && null !== $resource->expectedOn && $resource->expectedOn < $lateBefore;
            $resource->vendorName = $shown[$order->getVendorId()->toRfc4122()] ?? $resource->vendorName;

            return $resource;
        }, $orders);
    }
}
