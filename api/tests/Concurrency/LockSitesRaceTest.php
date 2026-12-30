<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Identity\Domain\Model\User;
use App\Licensing\Application\ManagePayments as ManageSubscriptionPayments;
use App\Licensing\Domain\Model\PaymentDeclaration;
use App\Licensing\Domain\Model\Subscription;
use App\Licensing\Domain\ValueObject\DeclaredPayment;
use App\Licensing\Domain\ValueObject\PaymentMethod as SubscriptionPaymentMethod;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Expenses\Application\ManageExpenseCategories;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Application\OrderedGoods;
use App\Module\Inventory\Domain\ValueObject\NamedLot;
use App\Module\Inventory\Domain\ValueObject\ReceiptDocument;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Inventory\Domain\ValueObject\StockLossReason;
use App\Module\Invoices\Application\Credit\ManageCustomerCredit;
use App\Module\Invoices\Application\InvoiceWorkflow;
use App\Module\Invoices\Application\Payment\ManagePayments;
use App\Module\Invoices\Domain\ValueObject\PaymentDetails;
use App\Module\Products\Application\Category\ManageProductCategories;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Purchases\Application\PurchaseOrderWorkflow;
use App\Module\Purchases\Domain\ValueObject\ReceivedGoods;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\SaleRaceTestCase;
use App\Tests\Concurrency\Support\Signal;
use App\Tests\Concurrency\Support\Steps\ApplyCustomerCredit;
use App\Tests\Concurrency\Support\Steps\CancelReceipt;
use App\Tests\Concurrency\Support\Steps\ChangeCost;
use App\Tests\Concurrency\Support\Steps\CorrectLotDateWhileReleasing;
use App\Tests\Concurrency\Support\Steps\DateALotTwice;
use App\Tests\Concurrency\Support\Steps\DecidePaymentDeclaration;
use App\Tests\Concurrency\Support\Steps\DeleteRecords;
use App\Tests\Concurrency\Support\Steps\FollowByLotsWhileReceiving;
use App\Tests\Concurrency\Support\Steps\HoldTwoSerialsWhileTheyLeave;
use App\Tests\Concurrency\Support\Steps\IssueOrMergeCustomer;
use App\Tests\Concurrency\Support\Steps\MoveUnderTheOther;
use App\Tests\Concurrency\Support\Steps\PayWhileReminding;
use App\Tests\Concurrency\Support\Steps\ReceiveLot;
use App\Tests\Concurrency\Support\Steps\RunRecurring;
use App\Tests\Concurrency\Support\Steps\TakeBackLossOrReceiveLot;
use App\Tests\Concurrency\Support\Steps\UndoImportRun;
use App\Tests\Concurrency\Support\Steps\UndoMergeWhileSending;
use App\Tests\Concurrency\Support\Steps\WithdrawWhileConfirmingPayment;
use App\Tests\Concurrency\Support\Steps\WriteWhileMerging;
use App\Tests\Support\PastFiscalGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * The money and stock lock sites, each contested by two racers at the same moment. Each test passes only while its lock
 * is taken: removing the lock named beside it turns the test red (the sabotage of each row).
 *
 * | Lock site                                                                  | Test                                                        | What the lock keeps                                     |
 * |----------------------------------------------------------------------------|-------------------------------------------------------------|---------------------------------------------------------|
 * | Licensing DoctrinePaymentDeclarationRepository::lockedOfId (FOR UPDATE)    | testOnePaymentDeclarationConfirmedTwiceAtOnceIsDecidedOnce   | a declaration decided once, the paid time moved once    |
 * | Customers DoctrineCustomerRepository::lockedOfIdInCompany (FOR UPDATE),     | testACreditSpentOnTwoInvoicesAtOnceIsSpentOnce              | a customer's credit never spent twice                   |
 * |   held by ManageCustomerCredit::apply through CustomerAccountsHeld         |                                                             |                                                         |
 * | Inventory DoctrineStockLotRepository::lock (advisory, product and code)    | testOneSerialNumberReceivedTwiceAtOnceIsInStockOnce         | a serial number in stock once, its lot opened once      |
 * |   the same, taken by TakeBackStockMovement for a serial number coming back  | testALossTakenBackWhileItsSerialNumberIsReceivedLeaves…     | a serial number in stock once                           |
 * |   the same, taken by CorrectLotDate for a lot whose date is put right       | testALotDatedWhileMoreOfItComesInUnderAnotherDayKeepsOne…   | one lot, one date                                       |
 * | Inventory DoctrineStockLotRepository::heldOfIdInCompany (FOR UPDATE)       | testALotReleasedWhileItsDateIsCorrectedKeepsNoRelease       | no lot in date carrying a release                       |
 * | Products DoctrineProductRepository::lockedOfIdInCompany (FOR UPDATE)       | testTwoCostChangesOfOneProductAtOnceAreBothKeptInOrder       | each cost change taken in, its history one chain        |
 * | ImportExport DoctrineImportRunRepository::lockedOfId (FOR UPDATE)          | testOneImportUndoneTwiceAtOnceIsUndoneOnce                  | an import taken back once                               |
 * | ImportExport DoctrineImportRunRepository::holdFile (advisory, company,      | ImportRaceTest's stock file                                 | the later of two runs of one file told it was imported  |
 * |   subject and the file's SHA-256), first of an import's locks, before any  |                                                             |                                                         |
 * |   stock lock; taken by nothing else, and never by a preview                |                                                             |                                                         |
 * | Invoices DoctrineInvoiceRepository::ofLineIdsInCompany (FOR UPDATE), held  | DeliverableRaceTest                                         | a note never delivers goods a credit note took back     |
 * |   by DeliveryNoteWorkflow::stillDeliverable, against a credit note's issue |                                                             |                                                         |
 * | Records DbalRecordStore::lockedLabels (FOR UPDATE OF the records)          | testTheSameRecordsDeletedTwiceAtOnceGoOnce                  | one delete per record, one removal in the bin           |
 * | Recurring DoctrineRecurringInvoiceRepository::lockedOfIdInCompany (FOR UPDATE) | testTheRecurringPassRunTwiceAtOnceDraftsOnce            | an occurrence drafted once                              |
 * | Invoices AdvisoryCreditAccountsHeld::hold (advisory, company and customer), | CreditAlertRaceTest's two-series cases                      | a credit limit's crossing told once, never by nobody    |
 * |   held by TellCreditWatchers::whileIssuing, last of an issue's locks       |                                                             |                                                         |
 * | FC#80: the invoice's row (issue) against the merge's moves                 | testACustomerMergedWhileItsDraftIsIssuedLeavesOneTruth      | an issued invoice bills whom it printed, no draft left  |
 * |                                                                            |                                                             | on a customer merged away, never a 500 carrying SQL     |
 * | Records DbalRecordStore::lockMoved (FOR UPDATE OF what a merge moved)      | testAMergeIsNotUndoneAroundASendOfTheDraftItMoved           | a document sent during the undo refuses it              |
 * | Customers ManageContacts::heldCustomer, Settings HoldsSettingRecord (both  | testNothingWrittenDuringAMergeStaysUnderTheCustomerMergedAway | nothing left under a customer merged away             |
 * |   FOR UPDATE), Shared NothingUnderAnAlias and Records NamedRecordsHeld     | testNothingWrittenDuringAMergeStaysInTheCategoryMergedAway  | nor in a category merged away, which is removed         |
 * |   (both FOR KEY SHARE)                                                     |                                                             |                                                         |
 * | Shared HeldTree::hold (advisory, table and company), first of a move's,    | testTwoRecordsMovedUnderEachOtherAtOnceKeepTheTree          | no two categories or places under each other            |
 * |   a merge's and a restore's locks                                          |                                                             |                                                         |
 * | Invoices GoodsAlreadyOut::settle (FOR UPDATE, each other invoice of the    | GoodsAlreadyOutRaceTest, two copies issued                  | goods counted out once by two invoices of one sale      |
 * |   same goods), first of what an issue reads of them                        |                                                             |                                                         |
 * | Invoices ManageInvoices::duplicate (FOR UPDATE, the delivery notes a copy  | GoodsAlreadyOutRaceTest, two copies made                    | a delivery note billed once                             |
 * |   bills again)                                                             |                                                             |                                                         |
 * | Tenancy AcceptInvitation (FOR UPDATE, the company a first owner opens)     | InvitationRaceTest, two first owners                        | a waiting company opened once, by one owner             |
 * | Tenancy DoctrineRoleRepository::lockedOfIdForCompany (FOR UPDATE)          | CompanyRulesRaceTest, a role somebody is invited at         | no invitation left at no role                           |
 * | Tenancy DoctrineCompanyRepository::holdName (advisory, the name)           | CompanyRulesRaceTest, two companies of one name             | one company opened under a name                         |
 * | Inventory MovedAsTheProductIs, through ProductsAsRead (FOR KEY SHARE)      | testGoodsReceivedWithNoLotWhileTheirProductIsFollowedBy…    | no stock without a lot on a product followed by lots    |
 * | Invoices RemindLateInvoices::remind (FOR UPDATE, the late invoice)         | testAnInvoicePaidWhileItsReminderIsDueIsNotReminded         | nobody is reminded, nor charged, for what was just paid |
 */
final class LockSitesRaceTest extends SaleRaceTestCase
{
    use PastFiscalGuard;

    private const string OWNER_PASSWORD = 'password-1234';

    protected function saleWithoutStock(): string
    {
        return 'allow';
    }

    protected function onHand(): string
    {
        return '10';
    }

    public function testOnePaymentDeclarationConfirmedTwiceAtOnceIsDecidedOnce(): void
    {
        [$operator, $declaration] = $this->declaredPayment();
        $before = $this->subscription()->getTerms();

        $outcomes = Race::run(DecidePaymentDeclaration::class, 2, ['declaration' => $declaration->getId()->toRfc4122(), 'operator' => $operator->getId()->toRfc4122()]);

        $this->oneWonOneRefused($outcomes, 'already decided');
        self::assertSame(1, $this->rows("SELECT count(*) FROM audit_log WHERE action = 'subscription.payment_confirmed' AND entity_id = ?", $declaration->getId()->toRfc4122()), 'decided once');
        $this->em()->clear();
        self::assertNotNull($before->paidUntil);
        $oneMore = $before->paidUntil->setTimezone(new \DateTimeZone($this->company->getTimezone()))->modify($before->period->shift());
        self::assertEquals($oneMore, $this->subscription()->getTerms()->paidUntil, 'one period carried forward, not two');
    }

    /** Confirmed by the operator as its company takes it back: one of the two, and time is covered only by the confirmation. */
    public function testAPaymentConfirmedWhileItsCompanyWithdrawsItIsOneOrTheOther(): void
    {
        [$operator, $declaration] = $this->declaredPayment();
        $before = $this->subscription()->getTerms()->paidUntil;

        $outcomes = Race::run(WithdrawWhileConfirmingPayment::class, 2, ['company' => $this->companyId(), 'declaration' => $declaration->getId()->toRfc4122(), 'account' => $operator->getId()->toRfc4122()]);

        $this->oneWonOneRefused($outcomes, 'already decided or withdrawn');
        $this->em()->clear();
        $status = $this->em()->getConnection()->fetchOne('SELECT status FROM payment_declaration WHERE id = ?', [$declaration->getId()->toRfc4122()]);
        self::assertContains($status, ['confirmed', 'withdrawn']);
        self::assertSame('confirmed' === $status, $this->subscription()->getTerms()->paidUntil > $before, 'covered when confirmed, and only then');
    }

    /**
     * Two invoices, so no invoice's lock lines the two up: only the customer's row, which every spending of the credit
     * holds, keeps both from fitting the balance read before either.
     */
    public function testACreditSpentOnTwoInvoicesAtOnceIsSpentOnce(): void
    {
        $customer = $this->customer();
        $paid = $this->issued($this->draft('invoices', $customer));
        $today = self::dayAsDate($this->company, 'today');
        static::getContainer()->get(ManagePayments::class)->record($this->freshCompany(), Uuid::fromString($paid), new PaymentDetails($today, $this->due($paid), PaymentMethod::Cash), null);
        static::getContainer()->get(ManageCustomerCredit::class)->overpayment($this->freshCompany(), Uuid::fromString($paid), new PaymentDetails($today, '100.000', PaymentMethod::Cash), null);
        $invoices = [$this->issued($this->draft('invoices', $customer)), $this->issued($this->draft('invoices', $customer))];

        $outcomes = Race::run(ApplyCustomerCredit::class, 2, ['company' => $this->companyId(), 'invoices' => $invoices, 'amount' => '100.000']);

        $this->oneWonOneRefused($outcomes, "to the customer's credit");
        self::assertSame('0.000', static::getContainer()->get(ManageCustomerCredit::class)->balance($this->freshCompany(), Uuid::fromString($customer)), 'the credit spent once, never below zero');
        self::assertSame(1, $this->rows("SELECT count(*) FROM payment WHERE invoice_id IN (?, ?) AND reference = 'credit_balance'", ...$invoices), 'one payment made of credit');
    }

    /** @return iterable<string, array{bool}> */
    public static function serialHistories(): iterable
    {
        yield 'a serial number never seen' => [false];
        yield 'a serial number received and gone before' => [true];
    }

    /**
     * The lot's lock is the only one a receipt takes before it reads the lot: a receipt locks no place's stock, so two
     * receipts of one serial number are lined up by the lock on its code or not at all.
     */
    #[DataProvider('serialHistories')]
    public function testOneSerialNumberReceivedTwiceAtOnceIsInStockOnce(bool $seenBefore): void
    {
        $product = $this->serialProduct();
        $location = $this->defaultPlace();
        if ($seenBefore) {
            $stock = static::getContainer()->get(KeepStock::class);
            $stock->receive($this->freshCompany(), Uuid::fromString($product), Uuid::fromString($location), '1', null, new NamedLot('SN-0001'));
            $stock->writeOff($this->freshCompany(), Uuid::fromString($product), Uuid::fromString($location), '1', StockLossReason::Lost, null, null, new NamedLot('SN-0001'));
        }

        $outcomes = Race::run(ReceiveLot::class, 2, ['company' => $this->companyId(), 'product' => $product, 'location' => $location, 'lot' => 'SN-0001']);

        $this->oneWonOneRefused($outcomes, 'is already in stock');
        self::assertSame(1, $this->rows("SELECT count(*) FROM stock_lot WHERE product_id = ? AND code = 'SN-0001'", $product), 'the lot opened once');
        self::assertSame('1.000', Rows::text($this->em()->getConnection()->fetchOne(
            "SELECT SUM(m.quantity) FROM stock_movement m JOIN stock_lot l ON l.id = m.lot_id WHERE m.product_id = ? AND l.code = 'SN-0001'",
            [$product],
        )), 'the serial number in stock once');
    }

    /** Received as the product was, the goods would have no lot and nobody could give them one. */
    public function testGoodsReceivedWithNoLotWhileTheirProductIsFollowedByLotsAreRefused(): void
    {
        $product = $this->serialProduct(ProductTracking::None);

        $outcomes = Race::run(FollowByLotsWhileReceiving::class, 2, ['company' => $this->companyId(), 'product' => $product, 'location' => $this->defaultPlace(), 'signal' => Signal::draw()]);

        $this->oneWonOneRefused($outcomes, 'was changed since this movement of it was decided');
        self::assertSame(0, $this->rows('SELECT count(*) FROM stock_movement WHERE product_id = ?', $product));
    }

    /** The pass reads the late invoices once: a payment recorded while it goes through them is heard. */
    public function testAnInvoicePaidWhileItsReminderIsDueIsNotReminded(): void
    {
        $invoice = $this->issued($this->draft('invoices', $this->customer()));
        $this->em()->wrapInTransaction(fn (): int|string => $this->pastFiscalGuard('places an issued invoice\'s due day in the past, where the reminders read it', 'UPDATE invoice SET due_date = :day WHERE id = :id', ['day' => self::dayOf($this->company, '-20 days'), 'id' => $invoice]));

        $outcomes = Race::run(PayWhileReminding::class, 2, ['company' => $this->companyId(), 'invoice' => $invoice, 'amount' => $this->due($invoice), 'day' => self::dayOf($this->company), 'signal' => Signal::draw()]);

        self::assertSame([Outcome::OK, Outcome::OK], array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes)));
        self::assertSame(0, $this->rows('SELECT count(*) FROM invoice_reminder WHERE invoice_id = ?', $invoice));
    }

    /** Read before the correction, the lot looks expired: a release written then would stand on goods now in date. */
    public function testALotReleasedWhileItsDateIsCorrectedKeepsNoRelease(): void
    {
        $product = $this->serialProduct(ProductTracking::Lot);
        static::getContainer()->get(KeepStock::class)->receive($this->freshCompany(), Uuid::fromString($product), Uuid::fromString($this->defaultPlace()), '1', null, new NamedLot('L-0001', new \DateTimeImmutable(self::dayOf($this->company, '-3 days'))));
        $lot = Rows::text($this->em()->getConnection()->fetchOne("SELECT id FROM stock_lot WHERE product_id = ? AND code = 'L-0001'", [$product]));

        $outcomes = Race::run(CorrectLotDateWhileReleasing::class, 2, ['company' => $this->companyId(), 'lot' => $lot, 'day' => self::dayOf($this->company, '+30 days'), 'actor' => Uuid::v7()->toRfc4122(), 'signal' => Signal::draw()]);

        $this->oneWonOneRefused($outcomes, 'is still in date');
        self::assertSame(0, $this->rows('SELECT count(*) FROM stock_lot WHERE id = ? AND released_at IS NOT NULL', $lot), 'in date, with no release');
    }

    /**
     * A lot with no date takes the first one it is given. Read before the correction, it still has none: the goods coming
     * in then would write their own day over the one just put right, and nobody would be told.
     */
    #[DataProvider('waysALotIsDated')]
    public function testALotDatedWhileMoreOfItComesInUnderAnotherDayKeepsOneDate(?string $merged): void
    {
        $product = $this->serialProduct(ProductTracking::Lot);
        $place = Uuid::fromString($this->defaultPlace());
        $stock = static::getContainer()->get(KeepStock::class);
        $stock->receive($this->freshCompany(), Uuid::fromString($product), $place, '1', null, new NamedLot('L-0002'));
        $lot = Rows::text($this->em()->getConnection()->fetchOne("SELECT id FROM stock_lot WHERE product_id = ? AND code = 'L-0002'", [$product]));
        [$day, $otherDay] = [self::dayOf($this->company, '+30 days'), self::dayOf($this->company, '+60 days')];
        $arguments = ['company' => $this->companyId(), 'product' => $product, 'location' => $place->toRfc4122(), 'lot' => $lot, 'code' => 'L-0002', 'day' => $day, 'otherDay' => $otherDay, 'actor' => Uuid::v7()->toRfc4122(), 'signal' => Signal::draw()];
        if (null !== $merged) {
            $other = $this->serialProduct(ProductTracking::Lot, 'ART-SN-2');
            $stock->receive($this->freshCompany(), Uuid::fromString($other), $place, '1', null, new NamedLot('L-0002', new \DateTimeImmutable($otherDay)));
            $arguments = [...$arguments, ...('kept' === $merged ? ['merged' => $other] : ['product' => $other, 'merged' => $product])];
        }

        $outcomes = Race::run(DateALotTwice::class, 2, $arguments);

        $this->oneWonOneRefused($outcomes, 'one lot has one date');
        self::assertSame([$day, '1.000'], $this->em()->getConnection()->fetchNumeric('SELECT l.expires_on::text, SUM(m.quantity)::text FROM stock_lot l JOIN stock_movement m ON m.lot_id = l.id WHERE l.id = ? GROUP BY l.id', [$lot]), 'the day put right, and nothing more of it');
    }

    /** @return iterable<string, array{?string}> whether the product of the lot dated is the one a merge keeps, or the one it takes away */
    public static function waysALotIsDated(): iterable
    {
        yield 'more of it received' => [null];
        yield 'another holding it merged into its product' => ['kept'];
        yield 'its product merged into another holding it' => ['taken away'];
    }

    /**
     * Two serial numbers leave the shelves while a receipt holds them, by code: whatever takes them back holds them in
     * the same order, or each side would hold the one the other waits for and PostgreSQL would fail one of the two.
     */
    #[TestWith([true], 'their receipt cancelled')]
    #[TestWith([false], 'the stock reset')]
    public function testTwoSerialNumbersLeavingWhileAReceiptHoldsThemAreHeldInItsOrder(bool $cancelled): void
    {
        $product = $this->serialProduct();
        $place = Uuid::fromString($this->defaultPlace());
        $container = static::getContainer();
        self::assertInstanceOf(TestContainer::class, $container);
        $unit = RacerContext::unitOf($container, Uuid::fromString($product));
        $piece = static fn (string $code): OrderedGoods => new OrderedGoods(Uuid::v7(), Uuid::fromString($product), $unit, $place, '1', new NamedLot($code), null, false);
        // The later code comes in first, so neither the rows' ids nor the receipt's lines follow the codes.
        $received = [$piece('SN-0009'), $piece('SN-0001')];
        static::getContainer()->get(KeepStock::class)->receiveOrdered($this->freshCompany(), [$received[0]], new ReceiptDocument(), null, null);
        static::getContainer()->get(KeepStock::class)->receiveOrdered($this->freshCompany(), [$received[1]], new ReceiptDocument(), null, null);
        $arguments = ['company' => $this->companyId(), 'product' => $product, 'first' => 'SN-0001', 'second' => 'SN-0009', 'actor' => Uuid::v7()->toRfc4122(), 'signal' => Signal::draw()];
        if ($cancelled) {
            $arguments['lines'] = implode(' ', array_map(static fn (OrderedGoods $line): string => $line->sourceId->toRfc4122(), $received));
        }

        $outcomes = Race::run(HoldTwoSerialsWhileTheyLeave::class, 2, $arguments);

        self::assertSame([Outcome::OK, Outcome::OK], array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes)));
        self::assertSame('0.000', Rows::text($this->em()->getConnection()->fetchOne('SELECT SUM(quantity) FROM stock_movement WHERE product_id = ?', [$product])), 'both off the shelves');
    }

    /** Two people cancel one receipt: the order's row holds the second, whose goods are given back once. */
    public function testOneReceiptCancelledTwiceAtOnceTakesItsGoodsBackOnce(): void
    {
        $company = $this->freshCompany();
        $order = Uuid::fromString($this->draft('purchase-orders', $this->vendor()));
        $workflow = static::getContainer()->get(PurchaseOrderWorkflow::class);
        $line = $workflow->send($company, $order, null)->getLines()[0];
        $today = new \DateTimeImmutable(self::dayOf($this->company));
        $receipt = $workflow->receive($company, $order, $today, null, [new ReceivedGoods($line->getId(), Uuid::fromString($this->defaultPlace()), $line->getQuantity())], true, null, null);
        $before = Rows::text($this->em()->getConnection()->fetchOne('SELECT SUM(quantity) FROM stock_movement WHERE product_id = ?', [$this->productId]));

        $outcomes = Race::run(CancelReceipt::class, 2, ['company' => $this->companyId(), 'order' => $order->toRfc4122(), 'receipt' => $receipt->getId()->toRfc4122()]);

        $this->oneWonOneRefused($outcomes, 'was cancelled already');
        $after = Rows::text($this->em()->getConnection()->fetchOne('SELECT SUM(quantity) FROM stock_movement WHERE product_id = ?', [$this->productId]));
        self::assertSame($line->getQuantity(), Decimal::format(Decimal::of($before)->sub(Decimal::of($after)), 3), 'taken off the shelves once');
    }

    /** A loss taken back brings the piece back while somebody receives it again: whichever holds its number first wins. */
    public function testALossTakenBackWhileItsSerialNumberIsReceivedLeavesThePieceInStockOnce(): void
    {
        $product = $this->serialProduct();
        $location = $this->defaultPlace();
        $stock = static::getContainer()->get(KeepStock::class);
        $stock->receive($this->freshCompany(), Uuid::fromString($product), Uuid::fromString($location), '1', null, new NamedLot('SN-0002'));
        $loss = $stock->writeOff($this->freshCompany(), Uuid::fromString($product), Uuid::fromString($location), '1', StockLossReason::Lost, null, null, new NamedLot('SN-0002'));

        $outcomes = Race::run(TakeBackLossOrReceiveLot::class, 2, ['company' => $this->companyId(), 'product' => $product, 'location' => $location, 'lot' => 'SN-0002', 'movement' => $loss->getId()->toRfc4122(), 'lingerMs' => 1500]);

        $this->oneWonOneRefused($outcomes, 'is already in stock');
        self::assertSame('1.000', Rows::text($this->em()->getConnection()->fetchOne('SELECT SUM(quantity) FROM stock_movement WHERE product_id = ?', [$product])), 'the piece in stock once');
    }

    /** The second change waits for the first and is taken in after it: none refused, the history a chain. */
    public function testTwoCostChangesOfOneProductAtOnceAreBothKeptInOrder(): void
    {
        $outcomes = Race::run(ChangeCost::class, 2, ['company' => $this->companyId(), 'product' => $this->productId, 'costs' => ['11.0000', '12.0000']]);

        foreach ($outcomes as $outcome) {
            self::assertSame([Outcome::OK, true], [$outcome->kind, $outcome->value], $outcome->describe());
        }
        $history = $this->em()->getConnection()->fetchAllAssociative(
            "SELECT old_cost, new_cost FROM product_cost_change WHERE product_id = ? AND source = 'edited' ORDER BY at, id",
            [$this->productId],
        );
        self::assertCount(2, $history);
        $first = $history[0]['old_cost'] === $history[1]['new_cost'] ? 1 : 0;
        self::assertSame($history[$first]['new_cost'], $history[1 - $first]['old_cost'], 'the later change starts from the earlier: '.json_encode($history));
        self::assertSame($history[1 - $first]['new_cost'], Rows::text($this->em()->getConnection()->fetchOne('SELECT cost_price FROM product WHERE id = ?', [$this->productId])), 'the product costs what the later change said');
    }

    public function testOneImportUndoneTwiceAtOnceIsUndoneOnce(): void
    {
        $owner = $this->owner();
        $this->regimes();
        $this->importFile($this->path('import-jobs/customers'), 'customers.csv', "number,name\nCLI-0100,Atlas Bois\nCLI-0101,Sonia Ben Ali\n", ['mode' => 'create', 'dryRun' => '0']);
        $this->assertImportStands();
        $run = $this->stringAt($this->json(), 'run');

        $outcomes = Race::run(UndoImportRun::class, 2, ['company' => $this->companyId(), 'run' => $run, 'actor' => $owner]);

        $this->oneWonOneRefused($outcomes, 'taken back already');
        self::assertSame(1, $this->rows("SELECT count(*) FROM audit_log WHERE action = 'import.undone' AND entity_id = ?", $run), 'undone once');
        self::assertSame(1, $this->rows("SELECT count(*) FROM record_removal WHERE company_id = ? AND kind = 'import'"), 'one delete in the bin');
        self::assertSame(0, $this->rows("SELECT count(*) FROM customer WHERE company_id = ? AND number IN ('CLI-0100', 'CLI-0101')"));
    }

    public function testTheSameRecordsDeletedTwiceAtOnceGoOnce(): void
    {
        $ids = [$this->aCustomer('CLI-0200', 'Atlas Bois'), $this->aCustomer('CLI-0201', 'Sonia Ben Ali')];
        sort($ids);

        $outcomes = Race::run(DeleteRecords::class, 2, ['company' => $this->companyId(), 'subject' => 'customer', 'ids' => $ids]);

        $this->oneWonOneRefused($outcomes, 'has not every customer');
        self::assertSame(1, $this->rows("SELECT count(*) FROM record_removal WHERE company_id = ? AND subject = 'customer'"), 'one delete in the bin');
        self::assertSame(2, $this->rows("SELECT count(*) FROM record_removal_row WHERE company_id = ? AND table_name = 'customer'"), 'each record copied once');
        self::assertSame(0, $this->rows("SELECT count(*) FROM customer WHERE company_id = ? AND number IN ('CLI-0200', 'CLI-0201')"));
    }

    public function testTheRecurringPassRunTwiceAtOnceDraftsOnce(): void
    {
        $model = $this->issued($this->draft('invoices', $this->customer()));
        $today = self::dayOf($this->company);
        $this->postJson($this->path('recurring-invoices'), ['modelInvoiceId' => $model, 'unit' => 'month', 'every' => 1, 'anchor' => 'date', 'monthDay' => (int) new \DateTimeImmutable($today)->format('j'), 'startsOn' => $today, 'endsOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $outcomes = Race::run(RunRecurring::class, 2, ['company' => $this->companyId()]);

        $drafted = 0;
        foreach ($outcomes as $outcome) {
            self::assertSame(Outcome::OK, $outcome->kind, $outcome->describe());
            $drafted += \is_int($outcome->value) ? $outcome->value : 0;
        }
        self::assertSame(1, $drafted, 'the occurrence drafted by one pass');
        self::assertSame(1, $this->rows("SELECT count(*) FROM invoice WHERE company_id = ? AND status = 'draft'"), 'one draft');
    }

    /**
     * FC#80. Either may go first: an invoice issued first keeps billing the customer it printed, and the merge then
     * leaves it there; a merge first moves the draft, which is then issued to the customer kept. A deadlock (40P01) is
     * the one failure this race tolerates, unlike every other here: the kernel answers it 409 /problems/busy and the
     * screen sends again (it reached the person as a 500 with its SQL before). What must never be is a state the two
     * left half each: an issued invoice whose printed customer is not the one it names, or a draft still billing a
     * customer merged away.
     */
    public function testACustomerMergedWhileItsDraftIsIssuedLeavesOneTruth(): void
    {
        $owner = $this->owner();
        $merged = $this->customer();
        $kept = $this->aCustomer('CLI-0002', 'Carthage Conseil SARL', business: true);
        $invoice = $this->draft('invoices', $merged);

        $outcomes = Race::run(IssueOrMergeCustomer::class, 2, ['company' => $this->companyId(), 'invoice' => $invoice, 'merged' => $merged, 'kept' => $kept, 'actor' => $owner]);

        $said = implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        $won = 0;
        foreach ($outcomes as $outcome) {
            self::assertContains($outcome->kind, [Outcome::OK, Outcome::DEADLOCK], $said);
            $won += Outcome::OK === $outcome->kind ? 1 : 0;
        }
        self::assertGreaterThanOrEqual(1, $won, $said);
        $row = $this->em()->getConnection()->fetchAssociative('SELECT status, number, customer_id::text AS customer, customer_snapshot->>\'name\' AS printed FROM invoice WHERE id = ?', [$invoice]);
        self::assertIsArray($row);
        $issued = Outcome::OK === $outcomes[0]->kind;
        self::assertSame($issued ? 'issued' : 'draft', $row['status'], $said);
        if ($issued) {
            self::assertNotNull($row['number']);
            self::assertSame(Rows::text($this->em()->getConnection()->fetchOne('SELECT name FROM customer WHERE id = ?', [$row['customer']])), $row['printed'], 'an issued invoice names the customer it printed');
        }
        if (Outcome::OK === $outcomes[1]->kind) {
            self::assertSame($kept, Rows::text($this->em()->getConnection()->fetchOne('SELECT merged_into_id::text FROM customer WHERE id = ?', [$merged])), 'the customer merged away points at the one kept');
            self::assertSame(0, $this->rows("SELECT count(*) FROM invoice WHERE customer_id = ? AND status = 'draft'", $merged), 'no draft left billing the customer merged away');
        }
    }

    /**
     * The merge moved the draft and its paper will name the customer kept: once it is being sent, the undo waits for the
     * send and is refused as after it, never pointing a sent quote at a customer its paper does not name.
     */
    public function testAMergeIsNotUndoneAroundASendOfTheDraftItMoved(): void
    {
        $owner = $this->owner();
        $merged = $this->customer();
        $kept = $this->aCustomer('CLI-0002', 'Carthage Conseil SARL', business: true);
        $quote = $this->draft('quotes', $merged);
        $this->postJson($this->path('record-merges'), ['subject' => 'customer', 'keptId' => $kept, 'ids' => [$merged]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        $outcomes = Race::run(UndoMergeWhileSending::class, 2, ['company' => $this->companyId(), 'quote' => $quote, 'merge' => $this->stringAt($this->json(), 'id'), 'actor' => $owner, 'lingerMs' => 3000]);

        $said = implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame(Outcome::OK, $outcomes[0]->kind, $said);
        self::assertStringContainsString('MergeTransacted', $outcomes[1]->message, $said);
        self::assertSame(['sent', $kept], $this->em()->getConnection()->fetchNumeric('SELECT status, customer_id::text FROM quote WHERE id = ?', [$quote]));
    }

    /** @return iterable<string, array{string, string}> what is written, and how its writer is answered */
    public static function writtenDuringAMerge(): iterable
    {
        yield 'a contact, which lands on the customer kept' => ['contact', Outcome::OK];
        yield 'a setting, whose screen reads the customer again' => ['setting', 'RecordChanged'];
        yield 'a quote, sent again a moment later' => ['quote', 'MergedMeanwhile'];
        yield 'a price list, naming the customer by its id alone' => ['price list', 'MergedMeanwhile'];
    }

    /** Written under a customer read just before it was merged away, nothing is left where no screen shows it. */
    #[DataProvider('writtenDuringAMerge')]
    public function testNothingWrittenDuringAMergeStaysUnderTheCustomerMergedAway(string $writing, string $answered): void
    {
        $owner = $this->owner();
        $merged = $this->customer();
        $kept = $this->aCustomer('CLI-0002', 'Carthage Conseil SARL', business: true);

        $outcomes = Race::run(WriteWhileMerging::class, 2, ['company' => $this->companyId(), 'merged' => $merged, 'kept' => $kept, 'writing' => $writing, 'actor' => $owner, 'lingerMs' => 3000]);

        $said = implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame(Outcome::OK, $outcomes[0]->kind, $said);
        self::assertSame(1, $this->rows('SELECT count(*) FROM customer WHERE id = ? AND merged_into_id = ?', $merged, $kept));
        self::assertSame(0, $this->rows('SELECT (SELECT count(*) FROM contact WHERE customer_id = CAST(? AS uuid)) + (SELECT count(*) FROM quote WHERE customer_id = CAST(? AS uuid)) + (SELECT count(*) FROM setting WHERE level_id = ?) + (SELECT count(*) FROM price_list WHERE customer_id = CAST(? AS uuid))', $merged, $merged, $this->companyId().'/'.$merged, $merged), $said);
        if (Outcome::OK === $answered) {
            self::assertSame(Outcome::OK, $outcomes[1]->kind, $said);
            self::assertSame(1, $this->rows('SELECT count(*) FROM contact WHERE customer_id = ?', $kept));
        } else {
            self::assertStringContainsString($answered, $outcomes[1]->message, $said);
        }
    }

    /** @return iterable<string, array{string, string}> what is written, and how its writer is answered */
    public static function writtenInACategoryMerged(): iterable
    {
        yield 'a setting, whose screen reads the category again' => ['category setting', 'RecordChanged'];
        yield 'a product, refused by its foreign key and sent again a moment later' => ['category product', 'ForeignKeyConstraintViolationException'];
    }

    /** A category merged away is removed, so what is written into it meanwhile has nowhere to land. */
    #[DataProvider('writtenInACategoryMerged')]
    public function testNothingWrittenDuringAMergeStaysInTheCategoryMergedAway(string $writing, string $answered): void
    {
        $owner = $this->owner();
        [$merged, $kept] = array_map(fn (string $name): string => static::getContainer()->get(ManageProductCategories::class)->create($this->freshCompany(), $name, null, null)->getId()->toRfc4122(), ['Visserie', 'Quincaillerie']);

        $outcomes = Race::run(WriteWhileMerging::class, 2, ['company' => $this->companyId(), 'subject' => 'product_category', 'merged' => $merged, 'kept' => $kept, 'writing' => $writing, 'actor' => $owner, 'lingerMs' => 3000]);

        $said = implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame(Outcome::OK, $outcomes[0]->kind, $said);
        self::assertStringContainsString($answered, $outcomes[1]->message, $said);
        self::assertSame(0, $this->rows('SELECT (SELECT count(*) FROM product_category WHERE id = CAST(? AS uuid)) + (SELECT count(*) FROM setting WHERE level_id = ?)', $merged, $this->companyId().'/'.$merged), $said);
    }

    /** @return iterable<string, array{string}> every table whose records a person moves under one another */
    public static function trees(): iterable
    {
        yield 'product categories' => ['product_category'];
        yield 'expense categories' => ['expense_category'];
        yield 'stock locations' => ['stock_location'];
    }

    #[DataProvider('trees')]
    public function testTwoRecordsMovedUnderEachOtherAtOnceKeepTheTree(string $table): void
    {
        $company = $this->freshCompany();
        $top = 'stock_location' === $table ? Uuid::fromString($this->defaultPlace()) : null;
        $ids = [];
        foreach (['Z0', 'Z1'] as $name) {
            $ids[] = match ($table) {
                'product_category' => static::getContainer()->get(ManageProductCategories::class)->create($company, $name, null, null)->getId()->toRfc4122(),
                'expense_category' => static::getContainer()->get(ManageExpenseCategories::class)->create($company, $name, null, true, null)->getId()->toRfc4122(),
                default => static::getContainer()->get(ManageStockLocations::class)->create($this->freshCompany(), Uuid::fromString($this->establishmentOf($top)), $top, StockLocationKind::Zone, $name, $name, null)->getId()->toRfc4122(),
            };
        }

        $outcomes = Race::run(MoveUnderTheOther::class, 2, ['company' => $this->companyId(), 'kind' => $table, 'ids' => $ids, 'lingerMs' => 1500]);

        $this->oneWonOneRefused($outcomes, 'never sits under itself');
        self::assertSame(1, $this->rows("SELECT count(*) FROM $table WHERE id IN (?, ?) AND parent_id IN (?, ?)", ...$ids, ...$ids), 'one under the other, never both');
    }

    private function establishmentOf(?Uuid $place): string
    {
        return Rows::text($this->em()->getConnection()->fetchOne('SELECT establishment_id::text FROM stock_location WHERE id = ?', [$place?->toRfc4122()]));
    }

    /** @return array{User, PaymentDeclaration} an operator, and the payment the company declared that waits for one */
    private function declaredPayment(): array
    {
        $operator = $this->createUser('op-'.bin2hex(random_bytes(6)).'@twes.local', self::OWNER_PASSWORD, operator: true);
        $this->login($operator->getEmail()->value, self::OWNER_PASSWORD);
        $this->stepUp(self::OWNER_PASSWORD);
        $this->sendJson('PUT', '/api/platform/companies/'.$this->companyId().'/subscription', [
            'periodCount' => 1, 'periodUnit' => 'month', 'trialEndsOn' => null, 'paidThrough' => self::dayOf($this->company, '+30 days'),
            'price' => null, 'currency' => null, 'graceDays' => null, 'unpaidMode' => null, 'holdDays' => null, 'version' => 0,
        ]);
        self::assertResponseIsSuccessful();
        $declaration = static::getContainer()->get(ManageSubscriptionPayments::class)->declare(
            $this->freshCompany(),
            new DeclaredPayment('600.000', 'TND', SubscriptionPaymentMethod::Cash, self::dayAsDate($this->company, '-1 day')),
            Uuid::fromString($this->sellerId),
        );

        return [$operator, $declaration];
    }

    /** @param list<Outcome> $outcomes */
    private function oneWonOneRefused(array $outcomes, string $refusal): void
    {
        $said = implode("\n", array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        $kinds = array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes);
        sort($kinds);
        self::assertSame([Outcome::ERROR, Outcome::OK], $kinds, $said);
        foreach ($outcomes as $outcome) {
            if (Outcome::ERROR === $outcome->kind) {
                self::assertStringContainsString($refusal, $outcome->message, 'refused for the lock\'s own reason: '.$said);
            }
        }
    }

    private function issued(string $draft): string
    {
        static::getContainer()->get(InvoiceWorkflow::class)->issue($this->freshCompany(), Uuid::fromString($draft), null);

        return $draft;
    }

    private function due(string $invoice): string
    {
        return Rows::text($this->em()->getConnection()->fetchOne('SELECT amount_due FROM invoice WHERE id = ?', [$invoice]));
    }

    /** A customer of the company with nothing naming it; a business one bills as the race's first customer does. */
    private function aCustomer(string $number, string $name, bool $business = false): string
    {
        $this->regimes();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $profile = $business ? self::aTunisianBusiness($name) : new CustomerProfile(CustomerKind::Individual, $name, null, [], null, null, null, new PostalAddress(countryCode: 'TN'), null);
        $customer = Customer::create($this->freshCompany(), $number, $profile, null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return $customer->getId()->toRfc4122();
    }

    /** The preset's customer regimes, as at start: each case runs alone as well as after the others. */
    private function regimes(): void
    {
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
    }

    private function serialProduct(ProductTracking $tracking = ProductTracking::Serial, string $reference = 'ART-SN'): string
    {
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $product = Product::create($this->freshCompany(), $reference, new ProductDetails('Meuleuse', null, ProductKind::Goods, '400'), $piece, null, [], self::heldNow());
        $product->track($tracking, self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();

        return $product->getId()->toRfc4122();
    }

    private function defaultPlace(): string
    {
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    /** An owner of the company signed in, who has just proved who they are: its id. */
    private function owner(): string
    {
        $email = 'owner-'.bin2hex(random_bytes(6)).'@twes.local';
        $owner = $this->createUser($email, self::OWNER_PASSWORD, $this->freshCompany());
        $this->login($email, self::OWNER_PASSWORD);
        self::assertResponseIsSuccessful();
        $this->stepUp(self::OWNER_PASSWORD);

        return $owner->getId()->toRfc4122();
    }

    private function subscription(): Subscription
    {
        $subscription = $this->em()->getRepository(Subscription::class)->findOneBy(['company' => $this->company->getId()]);
        self::assertInstanceOf(Subscription::class, $subscription);

        return $subscription;
    }

    /** The company as this kernel reads it: a request since reboots the kernel, and the one set up is detached. */
    private function freshCompany(): Company
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);

        return $company;
    }

    private function companyId(): string
    {
        return $this->company->getId()->toRfc4122();
    }

    private function rows(string $sql, string ...$parameters): int
    {
        return Rows::int($this->em()->getConnection()->fetchOne($sql, [] === $parameters ? [$this->companyId()] : $parameters));
    }
}
