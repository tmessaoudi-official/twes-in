<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Domain\Model\PostalAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\MakesPictures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Products merged into one stay, switched off, pointing at the product kept: the drafts selling or ordering them, their
 * codes, the vendors they are bought from and their prices in a list move to it, while an issued document keeps the
 * product it names. « Annuler la fusion » puts everything back, until the product kept has been sold since.
 */
final class ProductMergeTest extends ApiTestCase
{
    use MakesPictures;

    private const string PASSWORD = 'password-1234';

    private Company $company;

    /** @var array<string, string> product id by reference */
    private array $products = [];

    private string $customerId;

    private string $vendorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $now = self::heldNow();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->aProduct('VIS-6', 'C62', ProductKind::Goods, ProductTracking::None, $now);
        $this->aProduct('VIS-6B', 'C62', ProductKind::Goods, ProductTracking::None, $now);
        $this->aProduct('VIS-6C', 'C62', ProductKind::Goods, ProductTracking::None, $now);
        $this->aProduct('VIS-P', 'H87', ProductKind::Goods, ProductTracking::None, $now);
        $this->aProduct('POSE', 'C62', ProductKind::Service, ProductTracking::None, $now);
        $this->aProduct('VIS-L', 'C62', ProductKind::Goods, ProductTracking::Lot, $now);
        $this->aProduct('VIS-L2', 'C62', ProductKind::Goods, ProductTracking::Lot, $now);
        $this->aProduct('PC-S', 'C62', ProductKind::Goods, ProductTracking::Serial, $now);
        $this->aProduct('PC-S2', 'C62', ProductKind::Goods, ProductTracking::Serial, $now);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->company, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Carthage Conseil', identifiers: ['matricule_fiscal' => '7654321B/A/M/000'], billingAddress: new PostalAddress('4, rue de Marseille', null, '1000', 'Tunis')), null, $regime, [], $now);
        $this->em()->persist($customer);
        $this->customerId = $customer->getId()->toRfc4122();
        $vendor = Vendor::create($this->company, 'F-001', new VendorProfile('Sotumag'), $now);
        $this->em()->persist($vendor);
        $this->vendorId = $vendor->getId()->toRfc4122();
        $this->em()->flush();
    }

    public function testDraftsCodesAndVendorsMoveWhileIssuedDocumentsKeepTheProductMergedAway(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        $draftInvoice = $this->anInvoice($merged);
        $issuedInvoice = $this->anInvoice($merged, issued: true);
        $draftQuote = $this->aQuote($merged);
        $draftNote = $this->aDeliveryNote($merged);
        $validatedNote = $this->aDeliveryNote($merged, validated: true);
        $draftOrder = $this->anOrder($merged);
        $sentOrder = $this->anOrder($merged, sent: true);
        $this->aCode($merged, 'SFX-88');
        $this->supplies($merged);
        $invoiceVersion = $this->versionOf('invoice', $draftInvoice);

        $merge = $this->merged($kept, [$merged, $other]);

        self::assertSame(['merge', ['id' => $kept, 'label' => 'VIS-6 VIS-6']], [$merge['kind'], $merge['kept']]);
        foreach ([$merged, $other] as $id) {
            self::assertSame(['merged_into_id' => $kept, 'is_active' => false], $this->em()->getConnection()->fetchAssociative('SELECT merged_into_id::text AS merged_into_id, is_active FROM product WHERE id = ?', [$id]));
        }
        self::assertSame([$kept, $merged], [$this->productOf('invoice_line', 'invoice_id', $draftInvoice), $this->productOf('invoice_line', 'invoice_id', $issuedInvoice)]);
        self::assertSame($kept, $this->productOf('quote_line', 'quote_id', $draftQuote));
        self::assertSame([$kept, $merged], [$this->productOf('delivery_note_line', 'delivery_note_id', $draftNote), $this->productOf('delivery_note_line', 'delivery_note_id', $validatedNote)]);
        self::assertSame([$kept, $merged], [$this->productOf('purchase_order_line', 'purchase_order_id', $draftOrder), $this->productOf('purchase_order_line', 'purchase_order_id', $sentOrder)]);
        self::assertSame($kept, $this->em()->getConnection()->fetchOne("SELECT product_id::text FROM product_barcode WHERE code = 'SFX-88'"));
        self::assertSame([$kept], $this->em()->getConnection()->fetchFirstColumn('SELECT product_id::text FROM product_vendor WHERE vendor_id = ?', [$this->vendorId]));
        // A draft whose lines moved is another version of it: an editor that had it open saves over it only knowingly.
        self::assertSame($invoiceVersion + 1, $this->versionOf('invoice', $draftInvoice));
        self::assertEqualsCanonicalizing([$merged, $other], $this->em()->getConnection()->fetchFirstColumn("SELECT entity_id::text FROM audit_log WHERE action = 'product.merged'"));
    }

    public function testUndoingTheMergeSwitchesTheProductsBackOnAndPointsEveryLineBack(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $draftInvoice = $this->anInvoice($merged);
        $draftOrder = $this->anOrder($merged);
        $this->aCode($merged, 'SFX-88');
        $orderVersion = $this->versionOf('purchase_order', $draftOrder);

        $merge = $this->merged($kept, [$merged]);
        $this->postJson($this->path('record-removals/'.$this->stringAt($merge, 'id').'/restore'), null);

        self::assertResponseIsSuccessful();
        self::assertSame(['merged_into_id' => null, 'is_active' => true], $this->em()->getConnection()->fetchAssociative('SELECT merged_into_id::text AS merged_into_id, is_active FROM product WHERE id = ?', [$merged]));
        self::assertSame([$merged, $merged], [$this->productOf('invoice_line', 'invoice_id', $draftInvoice), $this->productOf('purchase_order_line', 'purchase_order_id', $draftOrder)]);
        self::assertSame($merged, $this->em()->getConnection()->fetchOne("SELECT product_id::text FROM product_barcode WHERE code = 'SFX-88'"));
        // Its lines moved there and back: two versions, so an editor opened in between saves over neither unknowingly.
        self::assertSame($orderVersion + 2, $this->versionOf('purchase_order', $draftOrder));
    }

    /**
     * Every row the merge moved whole keeps what was changed on it since beside the product kept, and the product merged
     * away finds its own as it was: a reorder point, a price of a list. A price taken off the list since stays off.
     */
    public function testWhatWasChangedOnTheProductKeptSinceStaysWithItAndTheOtherFindsItsOwnAgain(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $connection = $this->em()->getConnection();
        $establishment = $connection->fetchOne('SELECT id::text FROM establishment WHERE company_id = ?', [$this->companyId()]);
        $connection->insert('product_reorder_point', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'product_id' => $merged, 'establishment_id' => $establishment, 'quantity' => '4', 'created_at' => '2026-10-20 08:00:00', 'updated_at' => '2026-10-20 08:00:00']);
        $list = Uuid::v7()->toRfc4122();
        $connection->insert('price_list', ['id' => $list, 'company_id' => $this->companyId(), 'name' => 'Pros', 'is_active' => 'true', 'created_at' => '2026-10-20 08:00:00', 'updated_at' => '2026-10-20 08:00:00']);
        foreach (['1' => '10.0000', '10' => '9.0000', '100' => '8.0000'] as $from => $price) {
            $connection->insert('price_list_item', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'price_list_id' => $list, 'product_id' => $merged, 'min_quantity' => $from, 'unit_price_net' => $price]);
        }
        $merge = $this->merged($kept, [$merged]);

        $connection = $this->em()->getConnection();
        $connection->executeStatement("UPDATE product_reorder_point SET quantity = 12, updated_at = '2026-10-21 08:00:00' WHERE product_id = ?", [$kept]);
        $connection->executeStatement('UPDATE price_list_item SET unit_price_net = 7.5 WHERE product_id = ? AND min_quantity = 10', [$kept]);
        $connection->executeStatement('DELETE FROM price_list_item WHERE product_id = ? AND min_quantity = 100', [$kept]);
        $this->undone($merge);

        $said = $this->effects('records.merge_values_kept');
        $points = fn (string $product): array => $this->em()->getConnection()->fetchFirstColumn('SELECT quantity::text FROM product_reorder_point WHERE product_id = ?', [$product]);
        self::assertSame([['12.000'], ['4.000']], [$points($kept), $points($merged)]);
        $prices = fn (string $product): array => $this->em()->getConnection()->fetchAllKeyValue('SELECT min_quantity::text, unit_price_net::text FROM price_list_item WHERE product_id = ? ORDER BY min_quantity', [$product]);
        self::assertSame([['10.000' => '7.5000'], ['1.000' => '10.0000', '10.000' => '9.0000']], [$prices($kept), $prices($merged)]);
        self::assertSame([['table' => 'price_list_item', 'count' => 1], ['table' => 'product_reorder_point', 'count' => 1]], array_column($said, 'params'));
    }

    /**
     * Two products merged into the same one, one after the other, each bringing a value of the same kind: whichever merge
     * is undone first, the product kept has what the other brought, and undoing both leaves the three as they were.
     */
    #[DataProvider('eachOfTwoMerges')]
    public function testUndoingOneOfTwoMergesLeavesTheProductKeptWhatTheOtherBrought(int $undoneFirst): void
    {
        $this->signedIn();
        $kept = $this->products['VIS-6'];
        $merged = [$this->products['VIS-6B'], $this->products['VIS-6C']];
        $this->keptAt($merged[0], ['R2']);
        // Its own first place, which comes after the kept product's there, written last though that one is.
        $this->keptAt($merged[1], ['R2', 'R3']);
        $this->keptAt($kept, ['R1']);
        $connection = $this->em()->getConnection();
        $at = ['company_id' => $this->companyId(), 'created_at' => '2026-10-20 08:00:00', 'updated_at' => '2026-10-20 08:00:00'];
        $list = Uuid::v7()->toRfc4122();
        $connection->insert('price_list', ['id' => $list, 'name' => 'Pros', 'is_active' => 'true', ...$at]);
        $establishment = $connection->fetchOne('SELECT id::text FROM establishment WHERE company_id = ?', [$this->companyId()]);
        foreach ($merged as $index => $product) {
            $this->supplies($product);
            $connection->insert('product_reorder_point', ['id' => Uuid::v7()->toRfc4122(), 'product_id' => $product, 'establishment_id' => $establishment, 'quantity' => 4 + $index, ...$at]);
            $connection->insert('price_list_item', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'price_list_id' => $list, 'product_id' => $product, 'min_quantity' => 1, 'unit_price_net' => 10 + $index]);
            $connection->insert('setting', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'level' => 'product', 'level_id' => $this->companyId().'/'.$product, 'key' => 'article.stock_tracking', 'value' => 0 === $index ? 'true' : 'false', 'updated_at' => '2026-10-20 08:00:00']);
        }
        $before = \array_map($this->ownOf(...), [$kept, ...$merged]);
        $merges = \array_map(fn (string $product): array => $this->merged($kept, [$product]), $merged);

        $this->undone($merges[$undoneFirst]);

        $brought = $before[2 - $undoneFirst];
        self::assertSame([...$brought, 'places' => []], [...$this->ownOf($kept), 'places' => []], 'what the merge still standing brought');
        self::assertSame(['R1' => true, ...array_fill_keys(0 === $undoneFirst ? ['R2', 'R3'] : ['R2'], false)], $this->placesOf($kept));
        self::assertSame($before[1 + $undoneFirst], $this->ownOf($merged[$undoneFirst]));

        $this->undone($merges[1 - $undoneFirst]);

        self::assertSame($before, \array_map($this->ownOf(...), [$kept, ...$merged]));
        self::assertSame([], $this->effects('records.merge_values_kept'));
    }

    /** @return iterable<string, array{int}> */
    public static function eachOfTwoMerges(): iterable
    {
        yield 'the first undone first' => [0];
        yield 'the second undone first' => [1];
    }

    /** A draft deleted after the merge comes back selling the product its line named before, once the merge is undone. */
    #[DataProvider('draftsOfAProduct')]
    public function testADraftDeletedAfterTheMergeComesBackNamingItsOwnProductOnceTheMergeIsUndone(string $subject): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $id = $this->draftOf($subject, $merged);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $version = $this->versionOf($subject, $id);
        $this->postJson($this->path('record-removals'), ['subject' => $subject, 'ids' => [$id]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');

        foreach ([$merge, $removal] as $undone) {
            $this->postJson($this->path("record-removals/$undone/restore"), null);
            self::assertResponseIsSuccessful();
        }

        self::assertSame($merged, $this->productOf($subject.'_line', $subject.'_id', $id));
        self::assertSame($version + 1, $this->versionOf($subject, $id), 'its lines changed: another version than the one a form opened before');
    }

    /** What was deleted before the merge comes back selling the product kept, and goes back with the merge's undo. */
    #[DataProvider('draftsOfAProduct')]
    public function testADraftDeletedBeforeTheMergeComesBackNamingTheProductKeptAndGoesBackWithTheMergesUndo(string $subject): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $id = $this->draftOf($subject, $merged);
        $version = $this->versionOf($subject, $id);
        $this->postJson($this->path('record-removals'), ['subject' => $subject, 'ids' => [$id]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');

        foreach ([[$removal, $kept, $version + 1], [$merge, $merged, $version + 2]] as [$undone, $named, $then]) {
            $this->postJson($this->path("record-removals/$undone/restore"), null);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
            self::assertSame([$named, $then], [$this->productOf($subject.'_line', $subject.'_id', $id), $this->versionOf($subject, $id)]);
        }
    }

    private function draftOf(string $subject, string $product): string
    {
        return match ($subject) {
            'invoice' => $this->anInvoice($product),
            'quote' => $this->aQuote($product),
            'delivery_note' => $this->aDeliveryNote($product),
            'purchase_order' => $this->anOrder($product),
            default => throw new \LogicException('A document whose lines name products.'),
        };
    }

    /** @return iterable<string, array{string}> */
    public static function draftsOfAProduct(): iterable
    {
        yield 'invoice' => ['invoice'];
        yield 'quote' => ['quote'];
        yield 'delivery note' => ['delivery_note'];
        yield 'purchase order' => ['purchase_order'];
    }

    /**
     * Two products each holding a main photo merge into one gallery with one main photo, the kept product's, the others
     * after it in their own order; undone, each gallery is as it was.
     */
    public function testGalleriesJoinUnderTheKeptProductsMainPhotoAndComeApartAgain(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        [$k1, $k2] = [$this->aPhoto($kept), $this->aPhoto($kept)];
        [$m1, $m2] = [$this->aPhoto($merged), $this->aPhoto($merged)];
        $o1 = $this->aPhoto($other);
        $this->postJson($this->photos($merged)."/$m2/main", null);
        self::assertResponseIsSuccessful();

        $merge = $this->merged($kept, [$merged, $other]);

        self::assertSame([$k1 => true, $k2 => false, $m1 => false, $m2 => false, $o1 => false], $this->gallery($kept));

        $this->undone($merge);
        self::assertSame([$k1 => true, $k2 => false], $this->gallery($kept));
        self::assertSame([$m1 => false, $m2 => true], $this->gallery($merged));
        self::assertSame([$o1 => true], $this->gallery($other));
    }

    /** Where the product kept has no photo, the first merged away product's main one is its main one, and goes back. */
    public function testTheFirstMergedProductsMainPhotoServesAProductKeptWithNone(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        [$m1, $o1] = [$this->aPhoto($merged), $this->aPhoto($other)];

        $merge = $this->merged($kept, [$merged, $other]);
        self::assertSame([$m1 => true, $o1 => false], $this->gallery($kept));

        // A photo taken of the product kept since stays its own, and is its main one once the others have gone back.
        $k1 = $this->aPhoto($kept);
        $this->undone($merge);
        self::assertSame([$k1 => true], $this->gallery($kept));
        self::assertSame([$m1 => true], $this->gallery($merged));
        self::assertSame([$o1 => true], $this->gallery($other));
    }

    /** Two products merged into one with no photo: the first undone, the next one's main photo is the main one there. */
    public function testUndoingTheFirstOfTwoMergesLeavesTheProductKeptTheMainPhotoOfTheSecond(): void
    {
        $this->signedIn();
        [$kept, $first, $second] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        $f1 = $this->aPhoto($first);
        [$s1, $s2] = [$this->aPhoto($second), $this->aPhoto($second)];
        $this->postJson($this->photos($second)."/$s2/main", null);
        self::assertResponseIsSuccessful();
        $merges = [$this->merged($kept, [$first]), $this->merged($kept, [$second])];
        self::assertSame([$f1 => true, $s1 => false, $s2 => false], $this->gallery($kept));

        $this->undone($merges[0]);
        self::assertSame([[$s1 => false, $s2 => true], [$f1 => true]], [$this->gallery($kept), $this->gallery($first)]);
        $this->undone($merges[1]);
        self::assertSame([[], [$s1 => false, $s2 => true]], [$this->gallery($kept), $this->gallery($second)]);
    }

    /** Another photo made the main one since the merge stands in no way of the undo: every gallery has one main photo. */
    public function testAMainPhotoChosenSinceTheMergeDoesNotStopItsUndo(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $k1 = $this->aPhoto($kept);
        [$m1, $m2] = [$this->aPhoto($merged), $this->aPhoto($merged)];
        $merge = $this->merged($kept, [$merged]);
        $this->postJson($this->photos($kept)."/$m2/main", null);
        self::assertResponseIsSuccessful();

        $this->undone($merge);

        self::assertSame([$k1 => true], $this->gallery($kept));
        self::assertSame([$m1 => true, $m2 => false], $this->gallery($merged));
    }

    /**
     * Two products each usually kept somewhere merge into one with one main place in the establishment, the kept
     * product's, the others after it in their own order; undone, each is kept where it was.
     */
    public function testUsualPlacesJoinUnderTheKeptProductsMainOneAndComeApartAgain(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        $this->keptAt($merged, ['R2', 'R3']);
        $this->keptAt($other, ['R4', 'R1', 'R2']);
        $this->keptAt($kept, ['R1']);

        $merge = $this->merged($kept, [$merged, $other]);

        self::assertSame(['R1' => true, 'R2' => false, 'R3' => false, 'R4' => false], $this->placesOf($kept));

        $this->undone($merge);
        self::assertSame(['R1' => true], $this->placesOf($kept));
        self::assertSame(['R2' => true, 'R3' => false], $this->placesOf($merged));
        self::assertSame(['R4' => true, 'R1' => false, 'R2' => false], $this->placesOf($other));
    }

    /**
     * A rank the application gives again, once another merge's places went back or a place was deleted or put back, is
     * nobody's change: the merge's undo gives each place back to its own product and says nothing was kept.
     */
    #[DataProvider('ranksGivenAgain')]
    public function testAPlaceWhoseRankTheApplicationGaveAgainGoesBackWithTheMerge(string $since): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        $this->keptAt($kept, ['R1']);
        $this->keptAt($merged, ['R2']);
        $this->keptAt($other, ['R3', 'R4']);
        $first = $this->merged($kept, [$merged]);
        $second = $this->merged($kept, [$other]);
        self::assertSame(['R1', 'R2', 'R3', 'R4'], array_keys($this->placesOf($kept)));

        if ('a merge undone' === $since) {
            $this->undone($first);
        } else {
            $place = $this->em()->getConnection()->fetchOne("SELECT id::text FROM stock_location WHERE company_id = ? AND code = 'R1'", [$this->companyId()]);
            $this->postJson($this->path('record-removals'), ['subject' => 'stock_location', 'ids' => [$place]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            if ('a place put back' === $since) {
                $this->undone($this->json());
            }
        }
        $this->undone($second);

        self::assertSame([], $this->effects('records.merge_values_kept'));
        self::assertSame(['R3' => true, 'R4' => false], $this->placesOf($other));
        self::assertSame(match ($since) {
            'a merge undone' => ['R1' => true],
            'a place deleted' => ['R2' => true],
            default => ['R1' => true, 'R2' => false],
        }, $this->placesOf($kept));
    }

    /** @return iterable<string, array{string}> */
    public static function ranksGivenAgain(): iterable
    {
        foreach (['a merge undone', 'a place deleted', 'a place put back'] as $since) {
            yield $since => [$since];
        }
    }

    /** Where the product kept has no usual place, the first merged away product's main one is its main one. */
    public function testTheFirstMergedProductsMainPlaceServesAProductKeptWithNone(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        $this->keptAt($other, ['R1']);
        $this->keptAt($merged, ['R2']);

        $merge = $this->merged($kept, [$merged, $other]);
        self::assertSame(['R2' => true, 'R1' => false], $this->placesOf($kept));

        // A place given to the product kept since stays its own, and is its main one once the others have gone back.
        $this->keptAt($kept, ['R2', 'R3', 'R1']);
        $this->undone($merge);
        self::assertSame(['R3' => true], array_filter($this->placesOf($kept)));
        self::assertSame(['R2' => true], array_filter($this->placesOf($merged)));
        self::assertSame(['R1' => true], array_filter($this->placesOf($other)));
    }

    /**
     * A page open since before the merge still writes on the product merged away, whose gallery and settings are the
     * product kept's now: refused as changed since, so it is read again, never left where no screen shows it.
     */
    public function testNothingIsWrittenBesideAProductMergedAway(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $photo = $this->aPhoto($merged);
        $this->merged($kept, [$merged]);

        $this->uploadFile($this->photos($merged), 'photo.jpg', self::jpeg(40, 30));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type'] ?? null);
        $this->sendJson('PUT', $this->path('settings/article.stock_tracking'), ['level' => 'product', 'productId' => $merged, 'value' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, (string) $this->client->getResponse()->getContent());
        $this->sendJson('PUT', $this->path("products/$merged/home-locations/".$this->site()), ['locationIds' => [], 'version' => $this->versionOf('product', $merged)]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, (string) $this->client->getResponse()->getContent());

        self::assertSame([$photo => true], $this->gallery($kept));
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM setting WHERE level_id = ?', [$this->companyId().'/'.$merged]));
    }

    /** The category of a product merged away holds nothing a person can see or file elsewhere: it reads empty and is deleted. */
    public function testACategoryWhoseOnlyProductWasMergedAwayIsEmptyAndDeleted(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->postJson($this->path('product-categories'), ['name' => 'Doublons', 'parentId' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $category = $this->stringAt($this->json(), 'id');
        $this->em()->getConnection()->update('product', ['category_id' => $category, 'substitution_group' => 'Vis 6'], ['id' => $merged]);
        $merge = $this->merged($kept, [$merged]);

        $this->getJson($this->path('product-categories'));
        self::assertSame([[0, true]], \array_map(static fn (array $row): array => [$row['productCount'] ?? null, $row['offersDelete'] ?? null], $this->jsonList()));
        $this->getJson($this->path('product-substitution-groups'));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList(), 'nor is it counted among what may replace another');
        $this->postJson($this->path('record-removals'), ['subject' => 'product_category', 'ids' => [$category]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $removal = $this->json();

        $this->undone($removal);
        $this->undone($merge);
        self::assertSame($category, $this->em()->getConnection()->fetchOne('SELECT category_id::text FROM product WHERE id = ?', [$merged]));
    }

    /** The list counts what a category answers when it is saved: the product kept, not the one merged into it. */
    public function testTheListOfCategoriesCountsAProductKeptOnce(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->postJson($this->path('product-categories'), ['name' => 'Visserie', 'parentId' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $category = $this->stringAt($this->json(), 'id');
        $this->em()->getConnection()->update('product', ['category_id' => $category], ['id' => $kept]);
        $this->em()->getConnection()->update('product', ['category_id' => $category], ['id' => $merged]);
        $this->merged($kept, [$merged]);

        $this->sendJson('PUT', $this->path("product-categories/$category"), ['name' => 'Visserie', 'parentId' => null, 'version' => $this->storedVersion('product_category', $category)]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['productCount'] ?? null);
        $this->getJson($this->path('product-categories'));
        self::assertSame([1], array_column($this->jsonList(), 'productCount'));
    }

    /** Once the product kept is on an invoice issued since, the merge is part of what happened: it is no longer undone. */
    public function testTheMergeIsNotUndoneOnceTheProductKeptWasInvoiced(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->anInvoice($kept, issued: true);

        $this->postJson($this->path('record-removals/'.$merge.'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_transacted', 'uses' => [['table' => 'invoice_line', 'count' => 1]]], $this->json());
        self::assertSame($kept, $this->em()->getConnection()->fetchOne('SELECT merged_into_id::text FROM product WHERE id = ?', [$merged]));
    }

    /**
     * A draft the merge pointed at the product kept, sent or validated since, printed that product: an undo would have it
     * name another than its paper does, so it is refused, as it is once a new one names the product kept.
     */
    #[DataProvider('documentsHandedOver')]
    public function testTheMergeIsNotUndoneOnceADocumentNamingTheProductKeptWasHandedOver(string $document, bool $moved): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $draft = fn (string $product): string => match ($document) {
            'quote' => $this->aQuote($product),
            'delivery_note' => $this->aDeliveryNote($product),
            default => $this->anOrder($product),
        };
        $id = $moved ? $draft($merged) : null;
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $id ??= $draft($kept);
        // issue-shortcut: the undo reads the document's state and when it was written; each hand-over has its own tests
        $this->em()->getConnection()->executeStatement(\sprintf('UPDATE %s SET status = ?, updated_at = ? WHERE id = ?', $document), ['delivery_note' === $document ? 'validated' : 'sent', self::apiNow('+1 minute'), $id]);

        $this->postJson($this->path('record-removals/'.$merge.'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_transacted', 'uses' => [['table' => $document.'_line', 'count' => 1]]], $this->json());
        self::assertSame($kept, $this->productOf($document.'_line', $document.'_id', $id));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function documentsHandedOver(): iterable
    {
        foreach (['quote' => 'quote sent', 'delivery_note' => 'delivery note validated', 'purchase_order' => 'order sent'] as $document => $said) {
            yield "a $said that the merge moved" => [$document, true];
            yield "a new $said" => [$document, false];
        }
    }

    /** A draft written for the product kept since sells nothing yet: the merge is still undone. */
    public function testADraftForTheProductKeptSinceLeavesTheMergeUndone(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->anInvoice($kept);
        $this->aQuote($kept);

        $this->postJson($this->path('record-removals/'.$merge.'/restore'), null);

        self::assertResponseIsSuccessful();
    }

    public function testProductsOfAnotherUnitKindOrTrackingAreNotMerged(): void
    {
        $this->signedIn();
        $kept = $this->products['VIS-6'];
        foreach (['VIS-P' => 'unit_id', 'POSE' => 'kind', 'VIS-L' => 'tracking'] as $reference => $column) {
            $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$this->products[$reference]]]);

            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertSame(['error' => 'merge_mismatch', 'column' => $column], $this->json());
        }
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM product WHERE merged_into_id IS NOT NULL'));
    }

    /**
     * The goods a product merged away holds go to the product kept where they stand, worth what they were worth there:
     * the stock is one product's from then on, and its worth the two products' together. The undo takes them back.
     */
    public function testGoodsOnHandMoveToTheProductKeptAtWhatTheyWereWorth(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        $this->received($kept, '3', '4.000');
        $this->received($merged, '5', '2.000');
        $this->received($other, '2', '2.000');
        $this->receivedEarlier();

        $merge = $this->merged($kept, [$merged, $other]);
        self::assertSame(
            [['kind' => 'stock.merge_carried', 'id' => $kept, 'params' => ['quantity' => '7.000', 'value' => '14.0000']]],
            $this->effects('stock.merge_carried'),
            'whoever merged hears how much stock went to the product kept, and what it was worth',
        );

        self::assertSame(['10.000', '0.000', '0.000'], [$this->onHand($kept), $this->onHand($merged), $this->onHand($other)]);
        // (3 × 4 + 5 × 2 + 2 × 2) / 10
        self::assertSame('2.6000', $this->worthOf($kept));
        self::assertSame(4, $this->em()->getConnection()->fetchOne("SELECT count(*)::int FROM stock_movement WHERE source_type = 'merge'"));

        $this->postJson($this->path('record-removals/'.$this->stringAt($merge, 'id').'/restore'), null);

        self::assertResponseIsSuccessful();
        self::assertSame(['3.000', '5.000', '2.000'], [$this->onHand($kept), $this->onHand($merged), $this->onHand($other)]);
        self::assertSame('4.0000', $this->worthOf($kept));
    }

    /** A shortage is the shelf's as much as goods are: what a product merged away sold beyond its stock is the product kept's to make up. */
    public function testAShortageMovesToTheProductKeptToo(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($kept, '3', '4.000');
        $this->em()->getConnection()->executeStatement("INSERT INTO stock_movement (id, company_id, product_id, location_id, kind, quantity, source_type, reason, at, cost_typed, cost_to_complete) VALUES (?, ?, ?, ?, 'out', -2, 'loss', 'broken', ?, false, false)", [Uuid::v7()->toRfc4122(), $this->companyId(), $merged, $this->site(), self::apiNow('-1 hour')]);

        $this->merged($kept, [$merged]);

        self::assertSame(['1.000', '0.000'], [$this->onHand($kept), $this->onHand($merged)]);
    }

    public function testALotGoesToTheProductKeptUnderItsCodeAndDate(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-L'], $this->products['VIS-L2']];
        $this->received($merged, '4', '1.000', 'L-1', '2027-01-31');
        $this->receivedEarlier();

        $merge = $this->merged($kept, [$merged]);

        self::assertSame(['4.000', '2027-01-31'], $this->lotOf($kept, 'L-1'));
        self::assertSame(['0.000', '2027-01-31'], $this->lotOf($merged, 'L-1'));
        $this->postJson($this->path('record-removals/'.$this->stringAt($merge, 'id').'/restore'), null);
        self::assertResponseIsSuccessful();
        self::assertSame(['0.000', '2027-01-31'], $this->lotOf($kept, 'L-1'));
        self::assertSame(['4.000', '2027-01-31'], $this->lotOf($merged, 'L-1'));
    }

    /** What a person decided on an expired lot holds for the batch, under whichever product people now name. */
    public function testAnExpiredLotReleasedStaysReleasedUnderTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-L'], $this->products['VIS-L2']];
        $this->received($merged, '4', '1.000', 'L-1', '2026-01-31');
        $this->received($kept, '1', '1.000', 'L-2', '2026-01-31');
        $this->received($merged, '2', '1.000', 'L-2', '2026-01-31');
        $this->received($merged, '2', '1.000', 'L-3', '2026-01-31');
        $connection = $this->em()->getConnection();
        foreach (['L-1', 'L-2'] as $code) {
            $lotId = $connection->fetchOne('SELECT id::text FROM stock_lot WHERE product_id = ? AND code = ?', [$merged, $code]);
            self::assertIsString($lotId);
            $this->postJson($this->path('stock-lots/'.$lotId.'/release'), null);
            self::assertResponseIsSuccessful();
        }
        $this->receivedEarlier();

        $this->merged($kept, [$merged]);

        $released = static fn (string $product): array => $connection->fetchAllKeyValue('SELECT code, released_by::text || released_at::text FROM stock_lot WHERE product_id = ? ORDER BY code', [$product]);
        self::assertSame($released($merged), $released($kept), 'by whom and when, as decided');
        self::assertSame(['L-1' => true, 'L-2' => true, 'L-3' => false], \array_map(static fn (mixed $by): bool => null !== $by, $released($kept)));
    }

    /** A serial number is one piece: the product kept holding it already, the two pieces are the shop's to sort out. */
    public function testASerialNumberTheProductKeptAlreadyHoldsRefusesTheMerge(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['PC-S'], $this->products['PC-S2']];
        $this->received($kept, '1', '900.000', 'SN-1');
        $this->received($merged, '1', '900.000', 'SN-1');

        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$merged]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['merge_refused', 'serial_held', 'SN-1'], [$this->json()['error'] ?? null, $this->json()['reason'] ?? null, $this->json()['code'] ?? null]);
        self::assertSame(['1.000', '1.000'], [$this->onHand($kept), $this->onHand($merged)]);
    }

    public function testSerialNumbersOfTheProductMergedAwayGoToTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['PC-S'], $this->products['PC-S2']];
        $this->received($kept, '1', '900.000', 'SN-1');
        $this->received($merged, '1', '900.000', 'SN-2');
        $this->receivedEarlier();

        $this->merged($kept, [$merged]);

        self::assertSame(['1.000', '1.000', '0.000'], [$this->lotOf($kept, 'SN-1')[0], $this->lotOf($kept, 'SN-2')[0], $this->lotOf($merged, 'SN-2')[0]]);
    }

    /** A refusal known before anything is written, the merge's own or the stock's, is told before a proof is asked: nobody proves who they are for a merge refused anyway. */
    public function testARefusalKnownBeforeTheProofIsSaidWithoutAskingIt(): void
    {
        $this->signedIn(prove: false);
        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $this->products['VIS-6'], 'ids' => [$this->products['VIS-P']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['merge_mismatch', 'unit_id'], [$this->json()['error'] ?? null, $this->json()['column'] ?? null], 'the merge\'s own refusal too');

        [$kept, $merged] = [$this->products['PC-S'], $this->products['PC-S2']];
        $this->received($kept, '1', '900.000', 'SN-1');
        $this->received($merged, '1', '900.000', 'SN-1');

        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$merged]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['merge_refused', 'serial_held', 'SN-1'], [$this->json()['error'] ?? null, $this->json()['reason'] ?? null, $this->json()['code'] ?? null]);

        $this->received($this->products['VIS-6B'], '5', '2.000');
        $this->signedIn(prove: false, email: 'stock@twes.local', costs: false);
        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $this->products['VIS-6'], 'ids' => [$this->products['VIS-6B']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['merge_refused', 'costs_unseen'], [$this->json()['error'] ?? null, $this->json()['reason'] ?? null]);

        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $this->products['VIS-6'], 'ids' => [$this->products['VIS-6C']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->json()['error'] ?? null, 'a merge nothing refuses still takes the proof');
    }

    /**
     * Read before the proof and without a lock, a refusal can be missed: two products merged away holding one lot code
     * dated otherwise meet only once the first is carried. The merge's own run, under its locks, still refuses it.
     */
    public function testTwoLotsMergedAwayDatedOtherwiseAreRefusedByTheMergeItself(): void
    {
        $this->aProduct('VIS-L3', 'C62', ProductKind::Goods, ProductTracking::Lot, self::heldNow());
        $this->em()->flush();
        $this->signedIn();
        [$kept, $first, $second] = [$this->products['VIS-L'], $this->products['VIS-L2'], $this->products['VIS-L3']];
        $this->received($first, '1', '1.000', 'L-1', '2027-01-31');
        $this->received($second, '1', '1.000', 'L-1', '2027-03-31');

        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$first, $second]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['merge_refused', 'lot_dated_otherwise', 'L-1'], [$this->json()['error'] ?? null, $this->json()['reason'] ?? null, $this->json()['code'] ?? null]);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM stock_lot WHERE product_id = ?', [$kept]), 'nothing the refused merge opened stays');
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM product WHERE merged_into_id IS NOT NULL'));
    }

    /** One lot has one date: two lots of one code dated differently are two things the shop must sort out first. */
    public function testALotOfTheSameCodeDatedOtherwiseRefusesTheMerge(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-L'], $this->products['VIS-L2']];
        $this->received($kept, '1', '1.000', 'L-1', '2027-01-31');
        $this->received($merged, '1', '1.000', 'L-1', '2027-03-31');

        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$merged]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['merge_refused', 'lot_dated_otherwise', 'L-1'], [$this->json()['error'] ?? null, $this->json()['reason'] ?? null, $this->json()['code'] ?? null]);
        self::assertSame(['1.000', '2027-03-31'], $this->lotOf($merged, 'L-1'));
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT merged_into_id FROM product WHERE id = ?', [$merged]));
    }

    /**
     * Goods whose receipt still waits for its cost are worth nothing known yet: carried, they would reach the product
     * kept at a provisional worth the cost entered later could no longer correct, so the cost comes first.
     */
    public function testGoodsWhoseReceiptAwaitsItsCostRefuseTheMerge(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($merged, '3', '2.000');
        $this->em()->getConnection()->executeStatement('UPDATE stock_movement SET unit_cost = NULL, cost_to_complete = true WHERE product_id = ?', [$merged]);

        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$merged]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['merge_refused', 'cost_pending', 'VIS-6B'], [$this->json()['error'] ?? null, $this->json()['reason'] ?? null, $this->json()['reference'] ?? null]);
        self::assertSame(['3.000', '0.000'], [$this->onHand($merged), $this->onHand($kept)]);
    }

    public function testGoodsOfTheProductKeptWhoseReceiptAwaitsItsCostRefuseTheMerge(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($kept, '3', '2.000');
        $this->received($merged, '2', '2.000');
        $this->em()->getConnection()->executeStatement('UPDATE stock_movement SET unit_cost = NULL, cost_to_complete = true WHERE product_id = ?', [$kept]);

        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$merged]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['merge_refused', 'cost_pending', 'VIS-6'], [$this->json()['error'] ?? null, $this->json()['reason'] ?? null, $this->json()['reference'] ?? null]);
        self::assertSame(['2.000', '3.000'], [$this->onHand($merged), $this->onHand($kept)]);
    }

    /** Carrying goods moves what the product kept is worth: a cost, which only whoever reads costs moves. Nothing to carry, nothing asked. */
    public function testCarryingGoodsTakesSeeingCosts(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        $this->received($merged, '5', '2.000');
        $this->signedIn(email: 'stock@twes.local', costs: false);

        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$merged]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['merge_refused', 'costs_unseen'], [$this->json()['error'] ?? null, $this->json()['reason'] ?? null]);
        self::assertSame('5.000', $this->onHand($merged));

        $this->merged($kept, [$other]);
        self::assertSame([], $this->effects('stock.merge_carried'), 'a product holding nothing carries nothing to say');
    }

    /** What arrives or comes back for a product merged away arrives for the product kept: the alias holds nothing again. */
    public function testGoodsArrivingForTheProductMergedAwayGoToTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $order = $this->anOrder($merged, sent: true);
        $this->merged($kept, [$merged]);

        $line = $this->em()->getConnection()->fetchOne('SELECT id::text FROM purchase_order_line WHERE purchase_order_id = ?', [$order]);
        $this->postJson($this->path("purchase-orders/$order/receipts"), ['receivedOn' => self::dayOf($this->company), 'lines' => [['orderLineId' => $line, 'locationId' => $this->site(), 'quantity' => '4']]]);

        self::assertResponseIsSuccessful();
        self::assertSame(['4.000', '0.000'], [$this->onHand($kept), $this->onHand($merged)]);
        // The order keeps the product it was sent for.
        self::assertSame($merged, $this->productOf('purchase_order_line', 'purchase_order_id', $order));
    }

    /** The goods a delivery handed over come back for the product kept when the note is cancelled after the merge. */
    public function testGoodsComingBackForTheProductMergedAwayGoToTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($merged, '5', '2.000');
        $note = $this->aDeliveryNote($merged);
        $this->postJson($this->path("delivery-notes/$note/validate"), null);
        self::assertResponseIsSuccessful();
        $this->merged($kept, [$merged]);
        self::assertSame(['4.000', '0.000'], [$this->onHand($kept), $this->onHand($merged)]);

        $this->postJson($this->path("delivery-notes/$note/cancel"), null);

        self::assertResponseIsSuccessful();
        self::assertSame(['5.000', '0.000'], [$this->onHand($kept), $this->onHand($merged)]);
    }

    /** A note that handed over both products, cancelled after the merge: the product kept gets the sum, at what it left at. */
    public function testANoteOfBothProductsCancelledAfterTheMergeBringsTheirSumBack(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($kept, '5', '2.000');
        $this->received($merged, '5', '4.000');
        $this->postJson($this->path('delivery-notes'), ['customerId' => $this->customerId, 'establishmentId' => null, 'deliveryDate' => null, 'deliveryAddressLine1' => null, 'deliveryAddressLine2' => null, 'deliveryPostalCode' => null, 'deliveryCity' => null, 'deliveryCountryCode' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $merged, 'quantity' => '1'], ['productId' => $kept, 'quantity' => '3']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $note = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path("delivery-notes/$note/validate"), null);
        self::assertResponseIsSuccessful();
        $this->merged($kept, [$merged]);
        self::assertSame(['6.000', '0.000'], [$this->onHand($kept), $this->onHand($merged)]);

        $this->postJson($this->path("delivery-notes/$note/cancel"), null);

        self::assertResponseIsSuccessful();
        self::assertSame(['10.000', '0.000'], [$this->onHand($kept), $this->onHand($merged)]);
        self::assertSame([['quantity' => '4.000', 'unit_cost' => '2.5000']], $this->em()->getConnection()->fetchAllAssociative("SELECT quantity, unit_cost FROM stock_movement WHERE source_type = 'delivery_note' AND source_id = ? AND kind = 'in'", [$note]), 'one return, at 1 × 4 and 3 × 2 over 4');
        self::assertSame('3.0000', $this->worthOf($kept), 'the stock is worth what it was before the note');
    }

    /**
     * Whatever writes stock, the store refuses a movement of a product merged away, read under the stock's locks: a
     * writer that read the product before the merge cannot put goods back on it once the merge carried them away.
     */
    public function testTheStoreRefusesAMovementOfAProductMergedAway(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->merged($kept, [$merged]);
        // The place is read through a request first, which starts the kernel afresh and would let go of what was read before.
        $site = $this->site();
        $product = $this->em()->find(Product::class, Uuid::fromString($merged));
        $location = $this->em()->find(StockLocation::class, Uuid::fromString($site));
        self::assertNotNull($product);
        self::assertNotNull($location);

        try {
            self::inATransaction(static fn () => static::getContainer()->get(StockMovementRepository::class)->save(StockMovement::receipt($product, $location, '1.000', null, self::heldNow(), unitCost: '2.000')));
            self::fail('A movement of a product merged away is refused.');
        } catch (InvalidStockMovement $refused) {
            self::assertSame('product_merged', $refused->reason);
            // Its text names both, « fusionné dans « VIS-6 » », or the person reads the placeholders.
            self::assertSame(['reference' => 'VIS-6B', 'kept' => 'VIS-6'], $refused->params);
        }
    }

    /**
     * A product kept and later merged into a third takes the products merged into it along: they stand for the third
     * from then on, so goods coming back for any of them reach the one product still standing.
     */
    public function testAProductMergedIntoOneMergedSinceStandsForTheLastOneKept(): void
    {
        $this->signedIn();
        [$first, $second, $last] = [$this->products['VIS-6B'], $this->products['VIS-6'], $this->products['VIS-6C']];
        $this->received($first, '5', '2.000');
        $note = $this->aDeliveryNote($first);
        $this->postJson($this->path("delivery-notes/$note/validate"), null);
        self::assertResponseIsSuccessful();
        $this->merged($second, [$first]);
        $this->merged($last, [$second]);
        self::assertSame($last, $this->em()->getConnection()->fetchOne('SELECT merged_into_id::text FROM product WHERE id = ?', [$first]));
        self::assertSame(['4.000', '0.000', '0.000'], [$this->onHand($last), $this->onHand($second), $this->onHand($first)]);

        $this->postJson($this->path("delivery-notes/$note/cancel"), null);

        self::assertResponseIsSuccessful();
        self::assertSame(['5.000', '0.000', '0.000'], [$this->onHand($last), $this->onHand($second), $this->onHand($first)]);
    }

    /** Merges are undone last first: the earlier one waits while the product it kept is merged into another. */
    #[DataProvider('proofOrNone')]
    public function testAMergeWhoseProductKeptWasMergedSinceIsUndoneOnlyAfterThatOne(bool $proved): void
    {
        $this->signedIn();
        [$first, $second, $last] = [$this->products['VIS-6B'], $this->products['VIS-6'], $this->products['VIS-6C']];
        $this->received($first, '5', '2.000');
        $this->receivedEarlier();
        $earlier = $this->stringAt($this->merged($second, [$first]), 'id');
        $later = $this->stringAt($this->merged($last, [$second]), 'id');
        if (!$proved) {
            $this->withoutProof(self::PASSWORD);
        }

        $this->postJson($this->path("record-removals/$earlier/restore"), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('merge_alias', $this->json()['error'] ?? null);
        $this->stepUp(self::PASSWORD);
        $this->postJson($this->path("record-removals/$later/restore"), null);
        self::assertResponseIsSuccessful();

        $pointing = fn (string $id): mixed => $this->em()->getConnection()->fetchOne('SELECT merged_into_id::text FROM product WHERE id = ?', [$id]);
        self::assertSame([$second, null], [$pointing($first), $pointing($second)]);
        self::assertSame(['5.000', '0.000', '0.000'], [$this->onHand($second), $this->onHand($last), $this->onHand($first)]);
        $this->postJson($this->path("record-removals/$earlier/restore"), null);
        self::assertResponseIsSuccessful();
        self::assertSame(['0.000', '5.000'], [$this->onHand($second), $this->onHand($first)]);
    }

    /** Goods of a lot come back to the lot of that code the merge gave the product kept, never to the other's. */
    public function testGoodsOfALotComingBackForTheProductMergedAwayGoToTheLotOfTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-L'], $this->products['VIS-L2']];
        $this->received($merged, '5', '2.000', 'L-1', '2027-01-31');
        $this->postJson($this->path('delivery-notes'), ['customerId' => $this->customerId, 'establishmentId' => null, 'deliveryDate' => null, 'deliveryAddressLine1' => null, 'deliveryAddressLine2' => null, 'deliveryPostalCode' => null, 'deliveryCity' => null, 'deliveryCountryCode' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $merged, 'quantity' => '2', 'lotCode' => 'L-1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $note = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path("delivery-notes/$note/validate"), null);
        self::assertResponseIsSuccessful();
        self::assertSame(['3.000', '2027-01-31'], $this->lotOf($merged, 'L-1'));
        $this->merged($kept, [$merged]);

        $this->postJson($this->path("delivery-notes/$note/cancel"), null);

        self::assertResponseIsSuccessful();
        self::assertSame(['5.000', '2027-01-31'], $this->lotOf($kept, 'L-1'));
        self::assertSame(['0.000', '2027-01-31'], $this->lotOf($merged, 'L-1'));
    }

    /** A draft made from a document sent before the merge is a new draft: it names the product kept, as every draft does. */
    public function testADraftMadeFromADocumentOfTheProductMergedAwayNamesTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($merged, '5', '2.000');
        $note = $this->aDeliveryNote($merged);
        $this->postJson($this->path("delivery-notes/$note/validate"), null);
        self::assertResponseIsSuccessful();
        $quote = $this->aQuote($merged);
        $this->postJson($this->path("quotes/$quote/send"), null);
        self::assertResponseIsSuccessful();
        $this->merged($kept, [$merged]);

        $this->postJson($this->path('invoices/from-delivery-notes'), ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame($kept, $this->productOf('invoice_line', 'invoice_id', $this->stringAt($this->json(), 'id')));

        $this->postJson($this->path("quotes/$quote/accept"), ['answeredOn' => null]);
        $this->postJson($this->path("quotes/$quote/invoice"), null);
        self::assertResponseIsSuccessful();
        self::assertSame($kept, $this->productOf('invoice_line', 'invoice_id', $this->stringAt($this->json(), 'invoiceId')));
        // The documents themselves keep the product they were made for.
        self::assertSame([$merged, $merged], [$this->productOf('delivery_note_line', 'delivery_note_id', $note), $this->productOf('quote_line', 'quote_id', $quote)]);
    }

    /**
     * The invoice draft names the product kept while its note keeps the one it delivered: the check that a line taken
     * from a note bills what the note delivered refused both the correction and the issue, whatever was sent.
     */
    public function testAnInvoiceOfANoteOfTheProductMergedAwayIsCorrectedAndIssued(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($merged, '5', '2.000');
        $drafts = [];
        foreach (['before', 'after'] as $made) {
            $note = $this->aDeliveryNote($merged);
            $this->postJson($this->path("delivery-notes/$note/validate"), null);
            self::assertResponseIsSuccessful();
            if ('after' === $made) {
                $this->merged($kept, [$merged]);
            }
            $this->postJson($this->path('invoices/from-delivery-notes'), ['deliveryNoteIds' => [$note]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $drafts[$note] = $this->stringAt($this->json(), 'id');
        }
        $stock = $this->onHand($kept);

        foreach ($drafts as $note => $draft) {
            $this->getJson($this->path("invoices/$draft"));
            $read = $this->json();
            $line = $this->arrayAt($read, 'lines')[0];
            self::assertIsArray($line);
            self::assertSame($kept, $line['productId'] ?? null);
            $body = $this->invoiceBody($kept);
            $body['lines'] = [['productId' => $kept, 'quantity' => '1', 'unitPriceNet' => '4.0000', 'sourceDeliveryNoteLineId' => $line['sourceDeliveryNoteLineId'] ?? null]];
            $body['version'] = $read['version'] ?? null;
            $this->sendJson('PUT', $this->path("invoices/$draft"), $body);
            self::assertResponseIsSuccessful();

            // Any other product is still not what the note delivered.
            $body['lines'][0]['productId'] = $this->products['VIS-L'];
            $body['version'] = $this->json()['version'] ?? null;
            $this->sendJson('PUT', $this->path("invoices/$draft"), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertStringContainsString('source_product', (string) $this->client->getResponse()->getContent());

            $this->postJson($this->path("invoices/$draft/issue"), null);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
            self::assertSame('invoiced', $this->em()->getConnection()->fetchOne('SELECT status FROM delivery_note WHERE id = ?', [$note]));
        }
        self::assertSame($stock, $this->onHand($kept), 'the notes moved the goods, the invoices move none');
    }

    /** A copy of an invoice issued before the merge is a new sale: it names the product kept, the original the one it sold. */
    public function testACopyOfAnInvoiceOfTheProductMergedAwayNamesTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $invoice = $this->anInvoice($merged, issued: true);
        $this->merged($kept, [$merged]);

        $this->postJson($this->path("invoices/$invoice/duplicate"), null);

        self::assertResponseIsSuccessful();
        self::assertSame([$kept, $merged], [$this->productOf('invoice_line', 'invoice_id', $this->stringAt($this->json(), 'id')), $this->productOf('invoice_line', 'invoice_id', $invoice)]);
    }

    /** Goods the product kept received since the merge are part of what happened: the merge is no longer undone. */
    public function testTheMergeIsNotUndoneOnceTheProductKeptReceivedGoods(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $merge = $this->merged($kept, [$merged]);
        $this->received($kept, '1', '1.000');

        $this->postJson($this->path('record-removals/'.$this->stringAt($merge, 'id').'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('merge_transacted', $this->json()['error'] ?? null);
    }

    public function testThePreviewSaysWhatMovesAndWhatStays(): void
    {
        $this->signedIn();
        $merged = $this->products['VIS-6B'];
        $this->anInvoice($merged);
        $this->anInvoice($merged, issued: true);
        $this->anOrder($merged);
        $this->aCode($merged, 'SFX-88');

        $this->getJson($this->path('record-merges/preview?subject=product&ids[]='.$merged));

        self::assertResponseIsSuccessful();
        self::assertSame([[
            'id' => $merged,
            'label' => 'VIS-6B VIS-6B',
            'moves' => [['table' => 'invoice_line', 'count' => 1], ['table' => 'product_barcode', 'count' => 1], ['table' => 'purchase_order_line', 'count' => 1]],
            'stays' => [['table' => 'invoice_line', 'count' => 1]],
            'carries' => [],
        ]], $this->json());
    }

    /**
     * What a merge carries beyond its rows is said before it runs, of each product whichever is kept: the goods it holds,
     * how many places hold them and, to whoever reads costs, their worth, the very figures the merge then says it carried.
     */
    public function testThePreviewSaysTheStockEachProductWouldCarry(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->products['VIS-6'], $this->products['VIS-6B'], $this->products['VIS-6C']];
        $this->received($kept, '3', '4.000');
        $this->received($merged, '5', '2.000');
        $this->received($other, '2', '2.500');
        $this->receivedEarlier();

        self::assertSame([
            $kept => [['kind' => 'stock', 'params' => ['quantity' => '3.000', 'places' => 1, 'value' => '12.0000']]],
            $merged => [['kind' => 'stock', 'params' => ['quantity' => '5.000', 'places' => 1, 'value' => '10.0000']]],
            $other => [['kind' => 'stock', 'params' => ['quantity' => '2.000', 'places' => 1, 'value' => '5.0000']]],
        ], $this->carries('product', [$kept, $merged, $other]));

        $this->merged($kept, [$merged, $other]);
        self::assertSame(
            [['kind' => 'stock.merge_carried', 'id' => $kept, 'params' => ['quantity' => '7.000', 'value' => '15.0000']]],
            $this->effects('stock.merge_carried'),
            'the merge carries what its preview said: 5 + 2 units, worth 10 + 5',
        );
    }

    /**
     * Goods held refuse the merge of whoever reads no costs, since they move what the product kept is worth: the preview
     * says so, the goods and their places but never their worth, and a product holding nothing says nothing.
     */
    public function testThePreviewTellsWhoeverReadsNoCostsThatGoodsHeldRefuseTheMerge(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-L'], $this->products['VIS-L2']];
        $this->received($merged, '4', '1.000', 'L-1', '2027-01-31');
        $this->received($merged, '1', '1.000', 'L-2', '2027-02-28');
        $this->signedIn(email: 'stock@twes.local', costs: false);

        self::assertSame([
            $kept => [],
            $merged => [['kind' => 'stock_unseen', 'params' => ['quantity' => '5.000', 'places' => 1]]],
        ], $this->carries('product', [$kept, $merged]), 'two lots on one shelf are one place');
    }

    /** Whoever reads no stock is told goods are carried, never how many nor where. */
    public function testThePreviewNamesNoQuantityToWhoeverReadsNoStock(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($merged, '5', '2.000');
        $this->signedIn(email: 'catalogue@twes.local', stock: false);

        self::assertSame([
            $kept => [],
            $merged => [['kind' => 'stock', 'params' => []]],
        ], $this->carries('product', [$kept, $merged]));
    }

    /** A receipt waiting for its cost refuses the merge whichever product is kept, which the preview says of that product. */
    public function testThePreviewSaysAReceiptAwaitingItsCostRefusesTheMerge(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($kept, '1', '4.000');
        $this->received($merged, '3', '2.000');
        $this->em()->getConnection()->executeStatement('UPDATE stock_movement SET unit_cost = NULL, cost_to_complete = true WHERE product_id = ?', [$merged]);

        self::assertSame([
            $kept => [['kind' => 'stock', 'params' => ['quantity' => '1.000', 'places' => 1, 'value' => '4.0000']]],
            $merged => [['kind' => 'cost_pending', 'params' => []]],
        ], $this->carries('product', [$kept, $merged]));
    }

    /** What still names a product merged away is never written anew: its drafts are refused it, its form is read again. */
    public function testNothingNewNamesAProductMergedAway(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->merged($kept, [$merged]);

        $lines = [['productId' => $merged, 'quantity' => '2']];
        foreach ([
            'invoices' => $this->invoiceBody($merged),
            'quotes' => ['customerId' => $this->customerId, 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => $lines],
            'delivery-notes' => ['customerId' => $this->customerId, 'establishmentId' => null, 'deliveryDate' => null, 'customerReference' => null, 'notesInternal' => null, 'lines' => $lines],
            'purchase-orders' => ['vendorId' => $this->vendorId, 'lines' => [['productId' => $merged, 'quantity' => '10']]],
        ] as $documents => $body) {
            $this->postJson($this->path($documents), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $documents);
            self::assertStringContainsString('The product VIS-6B was merged into VIS-6', $this->stringAt($this->json(), 'detail'), $documents);
        }
        $this->sendJson('PUT', $this->path("products/$merged"), $this->productBody('VIS-6B', $this->storedVersion('product', $merged)));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testListsAndPickersShowTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->merged($kept, [$merged]);

        $this->getJson($this->path('products?search=VIS-6'));
        self::assertResponseIsSuccessful();
        self::assertNotContains($merged, \array_map(fn (array $row): string => $this->stringAt($row, 'id'), $this->jsonList()));
        $this->getJson($this->path("products/$merged"));
        self::assertResponseIsSuccessful();
        self::assertSame(['id' => $kept, 'reference' => 'VIS-6', 'name' => 'VIS-6'], $this->json()['mergedInto'] ?? null);
    }

    public function testWhatTheProductMergedAwaySoldIsReportedUnderTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $invoice = $this->anInvoice($merged, issued: true);
        // The report reads what issuing writes; issuing for real is the invoices' own tests.
        $connection = $this->em()->getConnection();
        $this->pastFiscalGuard('places an issued invoice on the day and figures the product reports read', 'UPDATE invoice SET issue_date = ?, total_net = 12, amount_due = 12 WHERE id = ?', [self::dayOf($this->company), $invoice]);
        $this->pastFiscalGuard('places an issued invoice on the day and figures the product reports read', 'UPDATE invoice_line SET line_net = 12 WHERE invoice_id = ?', [$invoice]);
        $this->merged($kept, [$merged]);

        $today = self::dayOf($this->company);
        $this->getJson($this->path("reports/sales-by-product?from=$today&to=$today"));

        self::assertResponseIsSuccessful();
        $rows = \array_map(static fn (mixed $row): mixed => \is_array($row) ? ($row['cells'] ?? null) : null, $this->arrayAt($this->json(), 'rows'));
        self::assertSame(['VIS-6'], \array_map(static fn (mixed $cells): mixed => \is_array($cells) ? ($cells['product'] ?? null) : null, $rows));
        // The books keep the product the line named.
        self::assertSame($merged, $this->productOf('invoice_line', 'invoice_id', $invoice));
    }

    /**
     * The stock reports read the product kept as one product with the goods merged into it: the goods carried move in
     * no column, as a move between places does, and what the product merged away sold counts as the product kept's
     * sale. The movements list narrowed to the product kept shows what was moved under the product merged away too,
     * each movement naming the product it moved.
     */
    public function testTheStockReportsAndMovementsReadTheProductKeptWithWhatWasMergedIntoIt(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($merged, '5', '2.000');
        $note = $this->aDeliveryNote($merged);
        $this->postJson($this->path("delivery-notes/$note/validate"), null);
        self::assertResponseIsSuccessful();
        // Received and sold a hundred days ago: quiet for longer than the company's ninety days.
        $connection = $this->em()->getConnection();
        $connection->executeStatement("UPDATE stock_movement SET at = at - interval '100 days'");
        $this->merged($kept, [$merged]);
        [$from, $to] = [self::dayOf($this->company, '-1 day'), self::dayOf($this->company, '+1 day')];

        $this->getJson($this->path("reports/stock-movements?from=$from&to=$to"));
        self::assertResponseIsSuccessful();
        self::assertSame([['VIS-6', '4.000', '0.000', '0.000', '4.000']], $this->reportRows(['reference', 'opening', 'received', 'sold', 'closing']));

        $this->getJson($this->path('reports/dead-stock'));
        self::assertResponseIsSuccessful();
        self::assertSame([['VIS-6', '4.000', self::dayOf($this->company, '-100 days')]], $this->reportRows(['reference', 'on_hand', 'last_sold']));

        foreach ([$kept, $merged] as $asked) {
            $this->getJson($this->path("stock-movements?productId[]=$asked"));
            self::assertResponseIsSuccessful();
            self::assertSame(4, $this->jsonPage()['totalItems'], 'the receipt, the sale and the merge’s two halves');

            // The levels stand on the product kept too: its goods, beside the emptied place of the one merged away.
            $this->getJson($this->path("stock-levels?productId[]=$asked"));
            self::assertResponseIsSuccessful();
            self::assertSame([['VIS-6', '4.000'], ['VIS-6B', '0.000']], \array_map(static fn (array $row): array => [$row['productReference'], $row['quantity']], $this->jsonList()));

            // A note validated before the merge keeps the product merged away, and asks the plan where its goods are.
            $this->getJson($this->path("stock-whereabouts?productId[]=$asked"));
            self::assertResponseIsSuccessful();
            self::assertSame([[$asked, '4.000']], \array_map(static fn (array $row): array => [$row['productId'], $row['quantity']], $this->jsonList()));
        }
    }

    public function testWhatIsRunningOutReadsTheProductKeptAtThePaceOfWhatWasMergedIntoIt(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->received($merged, '2', '2.000');
        $note = $this->aDeliveryNote($merged);
        $this->postJson($this->path("delivery-notes/$note/validate"), null);
        self::assertResponseIsSuccessful();
        $this->em()->persist(new Setting(SettingAddress::company($this->em()->find(Company::class, $this->company->getId()) ?? $this->company), 'watch.lead_days', 40, self::heldNow()));
        $this->em()->flush();
        $this->merged($kept, [$merged]);

        $this->getJson($this->path('watch/stock.running_out'));
        self::assertResponseIsSuccessful();
        // One sold in thirty days and one left: thirty days, the carry's leaving half being no sale.
        self::assertSame([[$kept, '1.000', 30]], \array_map(static fn (array $row): array => [$row['subjectId'] ?? null, \is_array($row['params'] ?? null) ? $row['params']['onHand'] ?? null : null, \is_array($row['params'] ?? null) ? $row['params']['days'] ?? null : null], $this->jsonList()));
    }

    /** « Pas vendu » reads the product kept with what was sold under the product merged into it, as the dead stock does. */
    public function testWhatTheProductMergedAwaySoldKeepsTheProductKeptOffTheUnsold(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->soldDaysAgo($merged, 10);
        $this->merged($kept, [$merged]);

        $this->getJson($this->path('watch/invoices.unsold_products'));
        self::assertResponseIsSuccessful();
        self::assertNotContains($kept, array_column($this->jsonList(), 'subjectId'), 'sold ten days ago under the product merged into it');
    }

    public function testTheProductKeptHasGoneUnsoldSinceTheLastSaleOfWhatWasMergedIntoIt(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $this->soldDaysAgo($merged, 100);
        $this->merged($kept, [$merged]);

        $this->getJson($this->path('watch/invoices.unsold_products'));
        self::assertResponseIsSuccessful();
        $days = [];
        foreach ($this->jsonList() as $row) {
            $days[$this->stringAt($row, 'subjectId')] = \is_array($row['params'] ?? null) ? $row['params']['days'] ?? null : null;
        }
        self::assertSame(100, $days[$kept] ?? null, 'unsold since the sale under the product merged into it, not since it was created 120 days ago');
    }

    /** A sale of the product merged away whose goods came back to the product kept, in its lot, was never a sale. */
    public function testASaleComingBackToTheProductKeptIsNoSaleForTheDeadStock(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-L'], $this->products['VIS-L2']];
        $this->received($merged, '5', '2.000', 'L-1', '2027-01-31');
        $this->postJson($this->path('delivery-notes'), ['customerId' => $this->customerId, 'establishmentId' => null, 'deliveryDate' => null, 'deliveryAddressLine1' => null, 'deliveryAddressLine2' => null, 'deliveryPostalCode' => null, 'deliveryCity' => null, 'deliveryCountryCode' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $merged, 'quantity' => '2', 'lotCode' => 'L-1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $note = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path("delivery-notes/$note/validate"), null);
        self::assertResponseIsSuccessful();
        $this->em()->getConnection()->executeStatement("UPDATE stock_movement SET at = at - interval '100 days'");
        $this->merged($kept, [$merged]);
        $this->postJson($this->path("delivery-notes/$note/cancel"), null);
        self::assertResponseIsSuccessful();

        $this->getJson($this->path('reports/dead-stock'));
        self::assertResponseIsSuccessful();
        self::assertSame([['VIS-L', '5.000', null, 100]], $this->reportRows(['reference', 'on_hand', 'last_sold', 'quiet_days']));
    }

    public function testMergingProductsTakesWritingThemAndAProofGivenAgain(): void
    {
        $this->signedIn(prove: false);
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];

        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$merged]]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->json()['error'] ?? null);

        $this->createUser('reader@twes.local', self::PASSWORD, $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, ['company.read', 'product.read'], 'reader');
        $this->login('reader@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => [$merged]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM product WHERE merged_into_id IS NOT NULL'));
    }

    /**
     * A merge moves the drafts it finds, those in the bin included; one naming the product merged away all the same and
     * sent as it stands would ask the vendor for a reference the shop no longer keeps, without its own code for it.
     */
    public function testAnOrderNamingAProductMergedAwayIsNotSentUntilItNamesTheProductKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->products['VIS-6'], $this->products['VIS-6B']];
        $order = $this->anOrder($merged);
        $this->merged($kept, [$merged]);
        $this->em()->getConnection()->executeStatement('UPDATE purchase_order_line SET product_id = ? WHERE purchase_order_id = ?', [$merged, $order]);

        $this->postJson($this->path("purchase-orders/$order/send"), null);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'lines[0].productId', 'reason' => 'product_merged_choose', 'params' => ['reference' => 'VIS-6B', 'kept' => 'VIS-6']]], $this->refusals());
        self::assertSame(['status' => 'draft', 'number' => null], $this->em()->getConnection()->fetchAssociative('SELECT status, number FROM purchase_order WHERE id = ?', [$order]));

        $this->sendJson('PUT', $this->path("purchase-orders/$order"), ['vendorId' => $this->vendorId, 'version' => $this->versionOf('purchase_order', $order), 'lines' => [['productId' => $kept, 'quantity' => '10']]]);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path("purchase-orders/$order/send"), null);
        self::assertResponseIsSuccessful();
    }

    private function aProduct(string $reference, string $unit, ProductKind $kind, ProductTracking $tracking, \DateTimeImmutable $now): void
    {
        $found = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany($unit, $this->company->getId());
        self::assertInstanceOf(Unit::class, $found);
        $product = Product::create($this->company, $reference, new ProductDetails($reference, null, $kind, '0.500'), $found, null, [], $now);
        $product->track($tracking, $now);
        $this->em()->persist($product);
        $this->products[$reference] = $product->getId()->toRfc4122();
    }

    /**
     * @param list<string> $merged
     *
     * @return array<string, mixed>
     */
    private function merged(string $kept, array $merged): array
    {
        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $kept, 'ids' => $merged]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->json();
    }

    /** Every product created 120 days ago, and an invoice of `$product` issued `$days` days ago. */
    private function soldDaysAgo(string $product, int $days): void
    {
        $invoice = $this->anInvoice($product, issued: true);
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE product SET created_at = ? WHERE company_id = ?', [self::apiNow('-120 days'), $this->companyId()]);
        $this->pastFiscalGuard('places an issued invoice on the day and figures the product reports read', 'UPDATE invoice SET issue_date = CAST(? AS date) WHERE id = ?', [self::dayOf($this->company, "-$days days"), $invoice]);
    }

    /** @return array<string, mixed> */
    private function invoiceBody(string $product): array
    {
        return ['customerId' => $this->customerId, 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'documentTaxComponentIds' => null, 'lines' => [['productId' => $product, 'quantity' => '2']]];
    }

    private function anInvoice(string $product, bool $issued = false): string
    {
        $this->postJson($this->path('invoices'), $this->invoiceBody($product));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        if ($issued) {
            // issue-shortcut: the merge reads the state; issuing for real is the invoices' own tests
            $this->em()->getConnection()->executeStatement("UPDATE invoice SET status = 'issued', issued_at = CAST(? AS timestamp) WHERE id = ?", [self::apiNow(), $id]);
        }

        return $id;
    }

    private function aQuote(string $product): string
    {
        $this->postJson($this->path('quotes'), ['customerId' => $this->customerId, 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => [['productId' => $product, 'quantity' => '3']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function aDeliveryNote(string $product, bool $validated = false): string
    {
        $this->postJson($this->path('delivery-notes'), ['customerId' => $this->customerId, 'establishmentId' => null, 'deliveryDate' => null, 'deliveryAddressLine1' => null, 'deliveryAddressLine2' => null, 'deliveryPostalCode' => null, 'deliveryCity' => null, 'deliveryCountryCode' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $product, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        if ($validated) {
            // issue-shortcut: validated without the stock a real validation moves, which this merge test leaves out
            $this->em()->getConnection()->executeStatement("UPDATE delivery_note SET status = 'validated' WHERE id = ?", [$id]);
        }

        return $id;
    }

    private function anOrder(string $product, bool $sent = false): string
    {
        $this->postJson($this->path('purchase-orders'), ['vendorId' => $this->vendorId, 'lines' => [['productId' => $product, 'quantity' => '10']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        if ($sent) {
            $this->postJson($this->path("purchase-orders/$id/send"), null);
            self::assertResponseIsSuccessful();
        }

        return $id;
    }

    /** Goods received at the company's first place, at a cost, in a lot when the product is tracked by lot. */
    private function received(string $product, string $quantity, string $cost, ?string $lot = null, ?string $expiresOn = null): void
    {
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $product, 'locationId' => $this->site(), 'quantity' => $quantity, 'unitCost' => $cost, 'lotCode' => $lot, 'lotExpiresOn' => $expiresOn]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, mixed> what the merge's preview says each record carries beyond its rows, by id
     */
    private function carries(string $subject, array $ids): array
    {
        $this->getJson($this->path('record-merges/preview?subject='.$subject.'&ids[]='.implode('&ids[]=', $ids)));
        self::assertResponseIsSuccessful();
        $carries = [];
        foreach ($this->json() as $record) {
            self::assertIsArray($record);
            self::assertIsString($record['id'] ?? null);
            $carries[$record['id']] = $record['carries'] ?? null;
        }

        return $carries;
    }

    /**
     * The goods arrived a minute before the merge: a movement of the product kept dated in the merge's own second is
     * taken as one after it, which would leave the merge no longer undone.
     */
    private function receivedEarlier(): void
    {
        $this->em()->getConnection()->executeStatement("UPDATE stock_movement SET at = at - interval '1 minute'");
    }

    /**
     * @param list<string> $columns
     *
     * @return list<list<mixed>> the report's rows, each the cells of these columns
     */
    private function reportRows(array $columns): array
    {
        return array_values(\array_map(static function (mixed $row) use ($columns): array {
            $cells = \is_array($row) && \is_array($row['cells'] ?? null) ? $row['cells'] : [];

            return \array_map(static fn (string $column): mixed => $cells[$column] ?? null, $columns);
        }, $this->arrayAt($this->json(), 'rows')));
    }

    private function site(): string
    {
        // The company's first place is made the first time its places are read.
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    private function onHand(string $product): string
    {
        $quantity = $this->em()->getConnection()->fetchOne('SELECT COALESCE(sum(quantity), 0)::numeric(14, 3)::text FROM stock_movement WHERE product_id = ?', [$product]);
        self::assertIsString($quantity);

        return $quantity;
    }

    /** What one unit of the product's stock is worth: its movements' value over its quantity. */
    private function worthOf(string $product): string
    {
        $worth = $this->em()->getConnection()->fetchOne('SELECT round(sum(quantity * unit_cost + COALESCE(revaluation, 0)) / sum(quantity), 4)::text FROM stock_movement WHERE product_id = ?', [$product]);
        self::assertIsString($worth);

        return $worth;
    }

    /** @return array{string, ?string} what the product's lot of this code holds, and its date */
    private function lotOf(string $product, string $code): array
    {
        $lot = $this->em()->getConnection()->fetchAssociative('SELECT (SELECT COALESCE(sum(m.quantity), 0)::numeric(14, 3)::text FROM stock_movement m WHERE m.lot_id = l.id) AS held, l.expires_on::text AS expires_on FROM stock_lot l WHERE l.product_id = ? AND l.code = ?', [$product, $code]);
        self::assertIsArray($lot, "$code is a lot of the product");
        self::assertIsString($lot['held']);
        self::assertTrue(null === $lot['expires_on'] || \is_string($lot['expires_on']));

        return [$lot['held'], $lot['expires_on']];
    }

    /** @param list<string> $codes the places the product is kept at in the company's establishment, the main one first */
    private function keptAt(string $product, array $codes): void
    {
        $connection = $this->em()->getConnection();
        $establishment = $connection->fetchOne('SELECT id::text FROM establishment WHERE company_id = ?', [$this->companyId()]);
        self::assertIsString($establishment);
        $ids = [];
        foreach ($codes as $code) {
            $id = $connection->fetchOne('SELECT id::text FROM stock_location WHERE company_id = ? AND code = ?', [$this->companyId(), $code]);
            if (false === $id) {
                $this->postJson($this->path('stock-locations'), ['establishmentId' => $establishment, 'parentId' => null, 'kind' => 'zone', 'code' => $code, 'name' => $code]);
                self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
                $id = $this->stringAt($this->json(), 'id');
            }
            $ids[] = $id;
        }
        $this->sendJson('PUT', $this->path("products/$product/home-locations/$establishment"), ['locationIds' => $ids, 'version' => $this->versionOf('product', $product)]);
        self::assertResponseIsSuccessful();
    }

    /** @return array<string, bool> the codes of the places the product is kept at, in order, and whether each is the main one */
    private function placesOf(string $product): array
    {
        $this->getJson($this->path("products/$product/home-locations"));
        self::assertResponseIsSuccessful();
        $places = [];
        foreach ($this->jsonList() as $home) {
            $places[$this->stringAt($home, 'locationCode')] = true === ($home['main'] ?? null);
        }

        return $places;
    }

    /**
     * What belongs to a product alone, as stored.
     *
     * @return array{points: list<array<string, mixed>>, vendors: list<array<string, mixed>>, prices: list<array<string, mixed>>, settings: list<array<string, mixed>>, places: list<array<string, mixed>>}
     */
    private function ownOf(string $product): array
    {
        $connection = $this->em()->getConnection();

        return [
            'points' => $connection->fetchAllAssociative('SELECT id::text, quantity::text FROM product_reorder_point WHERE product_id = ? ORDER BY id', [$product]),
            'vendors' => $connection->fetchAllAssociative('SELECT id::text, vendor_id::text FROM product_vendor WHERE product_id = ? ORDER BY id', [$product]),
            'prices' => $connection->fetchAllAssociative('SELECT id::text, unit_price_net::text FROM price_list_item WHERE product_id = ? ORDER BY id', [$product]),
            'settings' => $connection->fetchAllAssociative("SELECT id::text, key, value::text FROM setting WHERE level = 'product' AND level_id = ? ORDER BY id", [$this->companyId().'/'.$product]),
            'places' => $connection->fetchAllAssociative('SELECT id::text, location_id::text, position FROM product_home_location WHERE product_id = ? ORDER BY position', [$product]),
        ];
    }

    private function aPhoto(string $product): string
    {
        $this->uploadFile($this->photos($product), 'photo.jpg', self::jpeg(40, 30));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @return array<string, bool> whether each photo of the gallery is main, in the gallery's order */
    private function gallery(string $product): array
    {
        $this->getJson($this->photos($product));
        self::assertResponseIsSuccessful();
        $main = [];
        foreach ($this->jsonList() as $row) {
            $main[$this->stringAt($row, 'id')] = $this->boolAt($row, 'main');
        }

        return $main;
    }

    private function photos(string $product): string
    {
        return $this->path("products/$product/photos");
    }

    /** @param array<string, mixed> $merge */
    private function undone(array $merge): void
    {
        $this->postJson($this->path('record-removals/'.$this->stringAt($merge, 'id').'/restore'), null);
        self::assertResponseIsSuccessful();
    }

    private function aCode(string $product, string $code): void
    {
        $this->em()->getConnection()->insert('product_barcode', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'product_id' => $product, 'code' => $code, 'match_key' => $code, 'role' => 'unit', 'quantity' => 1, 'created_at' => '2026-10-20 08:00:00']);
    }

    private function supplies(string $product): void
    {
        $this->em()->getConnection()->insert('product_vendor', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'product_id' => $product, 'vendor_id' => $this->vendorId, 'created_at' => '2026-10-20 08:00:00']);
    }

    private function productOf(string $table, string $parent, string $id): ?string
    {
        $product = $this->em()->getConnection()->fetchOne(\sprintf('SELECT product_id::text FROM %s WHERE %s = ?', $table, $parent), [$id]);

        return \is_string($product) ? $product : null;
    }

    private function versionOf(string $table, string $id): int
    {
        $version = $this->em()->getConnection()->fetchOne(\sprintf('SELECT version FROM %s WHERE id = ?', $table), [$id]);
        self::assertIsInt($version);

        return $version;
    }

    /** @return array<string, mixed> */
    private function productBody(string $reference, int $version): array
    {
        return ['reference' => $reference, 'name' => $reference, 'description' => null, 'kind' => 'goods', 'unitPriceNet' => '0.500', 'unitId' => $this->unitIdOf('C62'), 'categoryId' => null, 'defaultTaxComponentIds' => [], 'isActive' => true, 'version' => $version];
    }

    private function unitIdOf(string $code): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id::text FROM unit WHERE code = ? AND company_id = ?', [$code, $this->companyId()]);
        self::assertIsString($id);

        return $id;
    }

    private function signedIn(bool $prove = true, string $email = 'shop@twes.local', bool $costs = true, bool $stock = true): void
    {
        $permissions = ['company.read', 'customer.read', 'invoice.read', 'invoice.write', 'invoice.issue', 'invoice.remove', 'quote.read', 'quote.write', 'quote.remove', 'delivery_note.read', 'delivery_note.write', 'delivery_note.remove', 'delivery_note.validate', 'vendor.read', 'purchase.read', 'purchase.write', 'purchase.remove', 'purchase.receive', ...($stock ? ['stock.read'] : []), 'stock.write', 'stock.remove', 'product.read', 'product.write', 'product.remove', ...($costs ? ['product.cost.read'] : [])];
        $this->createUser($email, self::PASSWORD, $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, $permissions, match (true) {
            !$costs => 'stock keeper', !$stock => 'catalogue keeper', default => 'member',
        });
        $this->login($email, self::PASSWORD);
        self::assertResponseIsSuccessful();
        if ($prove) {
            $this->stepUp(self::PASSWORD);
        }
    }

    private function companyId(): string
    {
        return $this->company->getId()->toRfc4122();
    }

    private function path(string $rest): string
    {
        return '/api/companies/'.$this->companyId().'/'.$rest;
    }
}
