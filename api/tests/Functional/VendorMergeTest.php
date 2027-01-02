<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Purchases\Domain\Repository\PurchaseOrderRepository;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Infrastructure\ApiPlatform\Output\RecordChangedProblem;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Vendors merged into one stay, switched off, pointing at the vendor kept: their drafts, the products bought from them
 * and their own codes move to it, while what is in the books or the stock (a recorded expense, a sent order, a
 * movement) keeps naming them. « Annuler la fusion » puts everything back, until the vendor kept has received goods
 * or had an expense recorded since.
 */
final class VendorMergeTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    private Company $company;

    /** @var array<string, string> product id by reference */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        foreach (['VIS-6', 'BOU-8'] as $reference) {
            $product = Product::create($this->company, $reference, new ProductDetails($reference, null, ProductKind::Goods, '0.500'), $piece, null, [], $now);
            $this->em()->persist($product);
            $this->products[$reference] = $product->getId()->toRfc4122();
        }
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $vendors = [
            'F-001' => new VendorProfile('Sotumag', identifiers: ['matricule_fiscal' => '1234567A/B/M/000']),
            'F-002' => new VendorProfile('Sotumag Sfax', identifiers: ['matricule_fiscal' => '1234567A/B/M/000']),
            'F-003' => new VendorProfile('Sotumag Gabès'),
            'F-004' => new VendorProfile('Visserie du Sud', identifiers: ['matricule_fiscal' => '7654321B/A/M/000']),
        ];
        foreach ($vendors as $number => $profile) {
            $this->em()->persist(Vendor::create($this->company, $number, $profile, $now));
        }
        $this->em()->flush();
    }

    public function testDraftsProductsAndCodesMoveWhileTheBooksAndTheStockKeepTheVendorMergedAway(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003')];
        $this->supplies('VIS-6', $kept);
        $this->supplies('VIS-6', $merged);
        $this->supplies('BOU-8', $merged);
        $this->aSupplierCode('BOU-8', $merged, 'SFX-88');
        $draft = $this->anExpense($merged);
        $recorded = $this->anExpense($merged, record: true);
        $draftOrder = $this->anOrder($merged);
        $sentOrder = $this->anOrder($merged, sent: true);
        $movement = $this->aReceipt($merged);

        $merge = $this->merged($kept, [$merged, $other]);

        self::assertSame(['merge', ['id' => $kept, 'label' => 'F-001 Sotumag']], [$merge['kind'], $merge['kept']]);
        foreach ([$merged, $other] as $id) {
            self::assertSame(['merged_into_id' => $kept, 'is_active' => false], $this->em()->getConnection()->fetchAssociative('SELECT merged_into_id::text AS merged_into_id, is_active FROM vendor WHERE id = ?', [$id]));
        }
        self::assertSame([$kept, $merged], [$this->vendorOf('expense', $draft), $this->vendorOf('expense', $recorded)]);
        self::assertSame([$kept, $merged], [$this->vendorOf('purchase_order', $draftOrder), $this->vendorOf('purchase_order', $sentOrder)]);
        self::assertSame($merged, $this->vendorOf('stock_movement', $movement));
        // Bought from the vendor kept once, though both supplied it.
        self::assertEqualsCanonicalizing([[$this->products['BOU-8'], $kept], [$this->products['VIS-6'], $kept]], $this->supplied());
        self::assertSame($kept, $this->em()->getConnection()->fetchOne("SELECT supplier_id::text FROM product_barcode WHERE code = 'SFX-88'"));
        self::assertEqualsCanonicalizing([$merged, $other], $this->em()->getConnection()->fetchFirstColumn("SELECT entity_id::text FROM audit_log WHERE action = 'vendor.merged'"));
    }

    public function testUndoingTheMergeSwitchesTheVendorsBackOnAndPointsEveryLinkBack(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $this->supplies('VIS-6', $kept);
        $this->supplies('VIS-6', $merged);
        $this->aSupplierCode('BOU-8', $merged, 'SFX-88');
        $draft = $this->anExpense($merged);
        $before = $this->state();

        $merge = $this->merged($kept, [$merged]);
        $this->postJson($this->path('record-removals/'.$this->stringAt($merge, 'id').'/restore'), null);

        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->state());
        self::assertSame($merged, $this->vendorOf('expense', $draft));
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'vendor.merge_undone' AND entity_id = ?", [$merged]));
    }

    /** Once the vendor kept received goods, the merge is part of what happened: it is no longer undone. */
    public function testTheMergeIsNotUndoneOnceTheVendorKeptReceivedGoods(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->aReceipt($kept);

        $this->postJson($this->path('record-removals/'.$merge.'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_transacted', 'uses' => [['table' => 'stock_movement', 'count' => 1]]], $this->json());
        self::assertSame($kept, $this->em()->getConnection()->fetchOne('SELECT merged_into_id::text FROM vendor WHERE id = ?', [$merged]));
    }

    /**
     * A draft the merge moved and that was recorded since is in the books under the vendor kept: an undo would rewrite
     * it, so it is refused. A draft written for the vendor kept since changes nothing.
     */
    public function testTheMergeIsNotUndoneOnceADraftItMovedWasRecorded(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $draft = $this->anExpense($merged);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->anExpense($kept);
        $this->postJson($this->path('expenses/'.$draft.'/record'), null);
        self::assertResponseIsSuccessful();

        $this->postJson($this->path('record-removals/'.$merge.'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_transacted', 'uses' => [['table' => 'expense', 'count' => 1]]], $this->json());
        self::assertSame($kept, $this->vendorOf('expense', $draft));
    }

    /** An order sent since to the vendor kept went to that vendor: an undo would have it name another than its paper does. */
    public function testTheMergeIsNotUndoneOnceAnOrderItMovedWasSent(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $order = $this->anOrder($merged);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->postJson($this->path("purchase-orders/$order/send"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $this->postJson($this->path('record-removals/'.$merge.'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_transacted', 'uses' => [['table' => 'purchase_order', 'count' => 1]]], $this->json());
        self::assertSame($kept, $this->vendorOf('purchase_order', $order));
    }

    /** The default category of a vendor merged away sets nothing up any more: it keeps no category from being deleted. */
    public function testACategoryOnlyAVendorMergedAwayFilesUnderIsDeleted(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $category = $this->aCategory();
        $this->em()->getConnection()->update('vendor', ['default_expense_category_id' => $category], ['id' => $merged]);
        $this->merged($kept, [$merged]);

        $this->postJson($this->path('record-removals'), ['subject' => 'expense_category', 'ids' => [$category]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $this->postJson($this->path('record-removals/'.$this->stringAt($this->json(), 'id').'/restore'), null);
        self::assertResponseIsSuccessful();
        self::assertSame($category, $this->em()->getConnection()->fetchOne('SELECT default_expense_category_id::text FROM vendor WHERE id = ?', [$merged]));
    }

    public function testAVendorStillInDraftsAloneSinceIsUndone(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->anExpense($kept);
        $this->anOrder($kept);

        $this->postJson($this->path('record-removals/'.$merge.'/restore'), null);

        self::assertResponseIsSuccessful();
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT merged_into_id FROM vendor WHERE id = ?', [$merged]));
    }

    /** A vendor merged away is no longer a choice: nothing is merged into it, it is merged no further, nor deleted. */
    public function testAVendorMergedAwayIsNoLongerAChoice(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003')];
        $this->merged($kept, [$merged]);

        foreach ([[$merged, [$other]], [$other, [$merged]], [$merged, [$kept]]] as [$into, $ids]) {
            $this->postJson($this->path('record-merges'), ['subject' => 'vendor', 'keptId' => $into, 'ids' => $ids]);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertSame('merge_alias', $this->json()['error'] ?? null);
        }
        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$merged]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('merge_alias', $this->json()['error'] ?? null);
        self::assertSame([$kept, null], $this->em()->getConnection()->fetchFirstColumn('SELECT merged_into_id::text FROM vendor WHERE id IN (?, ?) ORDER BY number', [$merged, $other]));
    }

    /**
     * Nothing new names a vendor merged away, from a screen read before the merge: an expense, a receipt, a supplier's
     * code; and the vendor itself is no longer revised, as what it was stays as it was merged.
     */
    public function testNothingNewNamesAVendorMergedAway(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $this->merged($kept, [$merged]);
        $tax = $this->em()->getConnection()->fetchOne('SELECT id FROM tax_component WHERE company_id = ? AND code = ?', [$this->companyId(), 'TVA19']);
        self::assertIsString($tax);

        $this->postJson($this->path('expenses'), [
            'date' => '2026-10-20', 'reference' => null, 'description' => 'Visserie', 'vendorId' => $merged,
            'categoryId' => $this->aCategory(), 'lines' => [['amountNet' => '10.000', 'taxComponentIds' => [$tax]]], 'notes' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'vendorId', 'reason' => 'unknown_choice', 'params' => []]], $this->refusals());

        $this->getJson($this->path('stock-locations'));
        $site = $this->stringAt($this->jsonList()[0], 'id');
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->products['VIS-6'], 'locationId' => $site, 'quantity' => '3', 'vendorId' => $merged]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $product = $this->products['BOU-8'];
        $this->sendJson('PUT', $this->path("products/$product/barcodes"), ['version' => $this->storedVersion('product', $product), 'barcodes' => [['role' => 'supplier', 'code' => 'SFX-88', 'quantity' => 1, 'supplierId' => $merged]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('merged into another', (string) $this->client->getResponse()->getContent());

        $this->sendJson('PUT', $this->path("vendors/$merged"), ['number' => 'F-002', 'name' => 'Sotumag Sfax II', 'isActive' => true, 'version' => $this->storedVersion('vendor', $merged)]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        // Changed since the form was opened, as a screen reads it: it reads the vendor again and finds it merged away.
        self::assertSame(RecordChangedProblem::TYPE, $this->json()['type'] ?? null);

        $connection = $this->em()->getConnection();
        self::assertSame([0, 0, 0], \array_map(static fn (string $table): mixed => $connection->fetchOne(\sprintf('SELECT count(*) FROM %s WHERE %s = ?', ...explode(':', $table)), [$merged]), ['expense:vendor_id', 'stock_movement:vendor_id', 'product_barcode:supplier_id']));
        self::assertSame(['Sotumag Sfax', false], [$connection->fetchOne('SELECT name FROM vendor WHERE id = ?', [$merged]), $connection->fetchOne('SELECT is_active FROM vendor WHERE id = ?', [$merged])]);
    }

    public function testADraftNamingAVendorMergedAwayGoesNowhereUntilItNamesTheVendorKept(): void
    {
        // A merge moves the drafts, those in the bin as they come back: one that names the vendor merged away all the
        // same, put back by the release before this one, would name the duplicate on the vendor's order and in the books.
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $drafts = ['purchase_order' => $this->anOrder($merged), 'expense' => $this->anExpense($merged)];
        $this->merged($kept, [$merged]);
        foreach ($drafts as $subject => $id) {
            $this->em()->getConnection()->update($subject, ['vendor_id' => $merged], ['id' => $id]);
        }

        $this->postJson($this->path('purchase-orders/'.$drafts['purchase_order'].'/send'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $detail = $this->stringAt($this->json(), 'detail');
        self::assertStringStartsWith('vendorId:', $detail);
        self::assertStringContainsString('F-001', $detail, 'the refusal names the vendor kept');

        $this->postJson($this->path('expenses/'.$drafts['expense'].'/record'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'vendorId', 'reason' => 'vendor_merged_draft', 'params' => ['number' => 'F-002', 'kept' => 'F-001']]], $this->refusals());

        $connection = $this->em()->getConnection();
        self::assertSame(['draft', null, $merged], [$connection->fetchOne('SELECT status FROM purchase_order WHERE id = ?', [$drafts['purchase_order']]), $connection->fetchOne('SELECT number FROM purchase_order WHERE id = ?', [$drafts['purchase_order']]), $this->vendorOf('purchase_order', $drafts['purchase_order'])]);
        self::assertSame(['draft', $merged], [$connection->fetchOne('SELECT status FROM expense WHERE id = ?', [$drafts['expense']]), $this->vendorOf('expense', $drafts['expense'])]);
    }

    /** What a merge moved and was deleted before the merge was undone comes back under the vendor it was taken from. */
    #[DataProvider('movedAndDeletable')]
    public function testADraftDeletedAfterTheMergeComesBackUnderItsOwnVendorOnceTheMergeIsUndone(string $subject): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $id = 'expense' === $subject ? $this->anExpense($merged) : $this->anOrder($merged);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->postJson($this->path('record-removals'), ['subject' => $subject, 'ids' => [$id]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');

        foreach ([$merge, $removal] as $undone) {
            $this->postJson($this->path("record-removals/$undone/restore"), null);
            self::assertResponseIsSuccessful();
        }

        self::assertSame($merged, $this->vendorOf($subject, $id));
    }

    /** What was deleted before the merge comes back under the vendor kept, and goes back with the merge's undo. */
    #[DataProvider('movedAndDeletable')]
    public function testADraftDeletedBeforeTheMergeComesBackUnderTheVendorKeptAndGoesBackWithTheMergesUndo(string $subject): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $id = 'expense' === $subject ? $this->anExpense($merged) : $this->anOrder($merged);
        $this->postJson($this->path('record-removals'), ['subject' => $subject, 'ids' => [$id]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');

        foreach ([[$removal, $kept], [$merge, $merged]] as [$undone, $named]) {
            $this->postJson($this->path("record-removals/$undone/restore"), null);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
            self::assertSame($named, $this->vendorOf($subject, $id));
        }
    }

    /**
     * A product deleted while two vendors supplied it, merged into one since: it comes back bought from the vendor kept
     * once, and from both again once the merge is undone.
     */
    public function testAProductDeletedBeforeItsTwoVendorsWereMergedComesBackSuppliedOnceByTheOneKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $this->supplies('BOU-8', $kept);
        $this->supplies('BOU-8', $merged);
        $this->aSupplierCode('BOU-8', $merged, 'SFX-88');
        $before = $this->state();
        $this->postJson($this->path('record-removals'), ['subject' => 'product', 'ids' => [$this->products['BOU-8']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');

        $this->postJson($this->path("record-removals/$removal/restore"), null);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([[$this->products['BOU-8'], $kept]], $this->supplied());
        self::assertSame($kept, $this->em()->getConnection()->fetchOne("SELECT supplier_id::text FROM product_barcode WHERE code = 'SFX-88'"));

        $this->postJson($this->path("record-removals/$merge/restore"), null);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame($before, $this->state());
    }

    /**
     * Two vendors merged, and two products both supplied: whichever merge came first and whichever is undone first, the
     * products are bought as if the other alone had been made, then as before either.
     */
    #[DataProvider('crossingMerges')]
    public function testAVendorsAndAProductsMergeCrossingAreEachUndoneAlone(bool $vendorFirst, bool $undoneVendorFirst): void
    {
        $this->signedIn();
        [$vendorKept, $vendorGone] = [$this->vendorId('F-002'), $this->vendorId('F-001')];
        [$productKept, $productGone] = [$this->products['BOU-8'], $this->products['VIS-6']];
        $this->supplies('VIS-6', $vendorGone);
        $this->supplies('VIS-6', $vendorKept);
        $this->supplies('BOU-8', $vendorGone);
        $before = $this->state();
        $merges = [];
        foreach ($vendorFirst ? ['vendor', 'product'] : ['product', 'vendor'] as $subject) {
            $this->postJson($this->path('record-merges'), ['subject' => $subject, 'keptId' => 'vendor' === $subject ? $vendorKept : $productKept, 'ids' => ['vendor' === $subject ? $vendorGone : $productGone]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $merges[$subject] = $this->stringAt($this->json(), 'id');
        }
        self::assertSame([[$productKept, $vendorKept]], $this->supplied());
        [$first, $second] = $undoneVendorFirst ? ['vendor', 'product'] : ['product', 'vendor'];

        $this->postJson($this->path("record-removals/{$merges[$first]}/restore"), null);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertEqualsCanonicalizing(
            $undoneVendorFirst ? [[$productKept, $vendorGone], [$productKept, $vendorKept]] : [[$productGone, $vendorKept], [$productKept, $vendorKept]],
            $this->supplied(),
        );

        $this->postJson($this->path("record-removals/{$merges[$second]}/restore"), null);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame($before, $this->state());
    }

    /** Two vendors of one product merged into a third, one after the other: the first undone, the product is still bought from the one kept. */
    public function testUndoingTheFirstOfTwoMergesLeavesTheProductBoughtFromTheVendorKept(): void
    {
        $this->signedIn();
        [$kept, $first, $second] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003')];
        $this->supplies('BOU-8', $first);
        $this->supplies('BOU-8', $second);
        $before = $this->state();
        $merges = [$this->stringAt($this->merged($kept, [$first]), 'id'), $this->stringAt($this->merged($kept, [$second]), 'id')];

        $this->postJson($this->path("record-removals/{$merges[0]}/restore"), null);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertEqualsCanonicalizing([[$this->products['BOU-8'], $kept], [$this->products['BOU-8'], $first]], $this->supplied());

        $this->postJson($this->path("record-removals/{$merges[1]}/restore"), null);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function crossingMerges(): iterable
    {
        yield 'the vendors first, undone first' => [true, true];
        yield 'the vendors first, undone last' => [true, false];
        yield 'the products first, undone first' => [false, false];
        yield 'the products first, undone last' => [false, true];
    }

    /**
     * Two vendors merged, and two products, whatever each product was bought from: undoing one of the two merges leaves
     * the products bought as the other alone would have made them, and undoing both, as before either.
     */
    #[DataProvider('crossingMerges')]
    public function testUndoingOneOfTwoCrossingMergesLeavesWhatTheOtherAloneMakes(bool $vendorFirst, bool $undoneVendorFirst): void
    {
        $this->signedIn();
        $vendors = ['kept' => $this->vendorId('F-002'), 'gone' => $this->vendorId('F-001')];
        $links = [];
        for ($bought = 1; $bought < 16; ++$bought) {
            foreach ([["K$bought", 'kept'], ["K$bought", 'gone'], ["X$bought", 'kept'], ["X$bought", 'gone']] as $bit => $link) {
                if (1 === ($bought >> $bit & 1)) {
                    $links[] = $link;
                }
            }
        }
        $this->aProductEach(array_merge(...\array_map(static fn (int $bought): array => ["K$bought", "X$bought"], range(1, 15))));
        $vendorsMerged = [['vendor', 'kept', 'gone']];
        $productsMerged = \array_map(static fn (int $bought): array => ['product', "K$bought", "X$bought"], range(1, 15));

        $this->assertEachUndoLeavesTheOthersAlone($vendors, $links, $vendorFirst ? [...$vendorsMerged, ...$productsMerged] : [...$productsMerged, ...$vendorsMerged], match (true) {
            $undoneVendorFirst => $vendorFirst ? range(0, 15) : [15, ...range(0, 14)],
            default => $vendorFirst ? [...range(1, 15), 0] : range(0, 15),
        });
    }

    /**
     * The same of merges made one onto another: what each drops as a twin comes back where the merges still standing put
     * it, and to its own record once they are undone in their turn.
     *
     * @param list<array{string, string}>         $links
     * @param list<array{string, string, string}> $merges
     * @param list<int>                           $undone
     */
    #[DataProvider('chainsOfCrossingMerges')]
    public function testUndoingMergesMadeOneOntoAnotherLeavesWhatTheOthersMake(array $links, array $merges, array $undone): void
    {
        $this->signedIn();
        $this->aProductEach(['A', 'B', 'C']);

        $this->assertEachUndoLeavesTheOthersAlone(['1' => $this->vendorId('F-001'), '2' => $this->vendorId('F-002'), '3' => $this->vendorId('F-003')], $links, $merges, $undone);
    }

    /** @return iterable<string, array{list<array{string, string}>, list<array{string, string, string}>, list<int>}> */
    public static function chainsOfCrossingMerges(): iterable
    {
        yield 'the product given back, its vendor merged twice since' => [
            [['B', '1'], ['A', '3']],
            [['product', 'A', 'B'], ['vendor', '2', '1'], ['vendor', '3', '2']],
            [0, 2, 1],
        ];
        yield 'a vendor given back, its product merged twice since' => [
            [['A', '1'], ['A', '2'], ['B', '1']],
            [['vendor', '2', '1'], ['product', 'B', 'A'], ['product', 'C', 'B']],
            [0, 2, 1],
        ];
        yield 'two twins that would stand at one place, the last dropped first' => [
            [['A', '1'], ['B', '1'], ['C', '2'], ['B', '2']],
            [['vendor', '3', '2'], ['vendor', '3', '1'], ['product', 'A', 'B'], ['product', 'C', 'A']],
            [0, 1, 3, 2],
        ];
        yield 'a twin of a row given back, then a twin of another' => [
            [['A', '3'], ['C', '2'], ['A', '1'], ['B', '1'], ['C', '3']],
            [['product', 'B', 'A'], ['product', 'B', 'C'], ['vendor', '2', '3']],
            [0, 2, 1],
        ];
        yield 'one row moved by each of four merges' => [
            [['A', '1']],
            [['vendor', '2', '1'], ['product', 'B', 'A'], ['vendor', '3', '2'], ['product', 'C', 'B']],
            [2, 0, 3, 1],
        ];
    }

    /**
     * A vendor a person took off the product kept since stays off it, whichever merge is undone; the product merged into
     * it, given back, has what was its own.
     */
    #[DataProvider('eitherMergeFirst')]
    public function testAVendorTakenOffSinceStaysOffTheProductKeptAndGoesBackToTheOther(bool $vendorFirst, bool $boughtFromBoth): void
    {
        $this->signedIn();
        [$vendorKept, $vendorGone] = [$this->vendorId('F-002'), $this->vendorId('F-001')];
        [$productKept, $productGone] = [$this->products['BOU-8'], $this->products['VIS-6']];
        $this->supplies('VIS-6', $vendorGone);
        if ($boughtFromBoth) {
            $this->supplies('BOU-8', $vendorKept);
        }
        $merges = [];
        foreach ($vendorFirst ? ['vendor', 'product'] : ['product', 'vendor'] as $subject) {
            $this->postJson($this->path('record-merges'), ['subject' => $subject, 'keptId' => 'vendor' === $subject ? $vendorKept : $productKept, 'ids' => ['vendor' === $subject ? $vendorGone : $productGone]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $merges[] = $this->stringAt($this->json(), 'id');
        }
        self::assertSame(1, $this->em()->getConnection()->delete('product_vendor', ['product_id' => $productKept, 'vendor_id' => $vendorKept]));

        $supplied = [];
        foreach ($merges as $merge) {
            $this->postJson($this->path("record-removals/$merge/restore"), null);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
            $supplied[] = $this->supplied();
        }

        self::assertSame([$vendorFirst ? [] : [[$productGone, $vendorKept]], [[$productGone, $vendorGone]]], $supplied);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function eitherMergeFirst(): iterable
    {
        yield 'the vendors merged first' => [true, false];
        yield 'the vendors merged first, the product kept bought from the vendor kept' => [true, true];
        yield 'the products merged first' => [false, false];
        yield 'the products merged first, the product kept bought from the vendor kept' => [false, true];
    }

    /** A vendor a person took off the product kept since the merges is not put back on it by the undo of either. */
    public function testAVendorTakenOffTheProductKeptSinceStaysOff(): void
    {
        $this->signedIn();
        [$vendorKept, $vendorGone] = [$this->vendorId('F-002'), $this->vendorId('F-001')];
        $this->supplies('VIS-6', $vendorKept);
        $this->supplies('BOU-8', $vendorGone);
        $this->supplies('BOU-8', $this->vendorId('F-003'));
        $vendors = $this->stringAt($this->merged($vendorKept, [$vendorGone]), 'id');
        $this->postJson($this->path('record-merges'), ['subject' => 'product', 'keptId' => $this->products['BOU-8'], 'ids' => [$this->products['VIS-6']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->em()->getConnection()->delete('product_vendor', ['product_id' => $this->products['BOU-8'], 'vendor_id' => $vendorKept]);

        $this->postJson($this->path("record-removals/$vendors/restore"), null);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([[$this->products['BOU-8'], $this->vendorId('F-003')]], $this->supplied());
    }

    /** @return iterable<string, array{string}> */
    public static function movedAndDeletable(): iterable
    {
        yield 'a draft purchase order' => ['purchase_order'];
        yield 'a draft expense' => ['expense'];
    }

    /**
     * Lists, reports and pickers show the vendor kept wherever the one merged away is named; the books keep the vendor
     * an expense was recorded with, as the accountant's journal and the withholding certificates are the record.
     */
    public function testListsAndReportsShowTheVendorKeptWhileTheBooksKeepTheVendorRecorded(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003')];
        $recorded = $this->anExpense($merged, record: true);
        $elsewhere = $this->anExpense($other, record: true);
        $order = $this->anOrder($merged);
        $this->postJson($this->path("purchase-orders/$order/send"), null);
        self::assertResponseIsSuccessful();
        $this->aReceipt($merged);
        $this->merged($kept, [$merged]);

        $this->getJson($this->path('vendors'));
        self::assertSame(['F-001', 'F-003', 'F-004'], array_column($this->jsonList(), 'number'));
        $this->getJson($this->path('vendors?isActive=false'));
        self::assertSame([], $this->jsonList());
        $this->getJson($this->path("vendors/$merged"));
        self::assertSame(['id' => $kept, 'number' => 'F-001', 'name' => 'Sotumag'], $this->json()['mergedInto'] ?? null);
        $this->getJson($this->path("vendors/$kept"));
        self::assertArrayNotHasKey('mergedInto', $this->json());
        // A picker offers the vendor kept alone: nothing new may name the one merged away.
        foreach (['expense-options/vendors?q=sotumag', 'stock-options/vendors?q=sotumag', 'purchase-order-options/vendors?q=sotumag'] as $picker) {
            $this->getJson($this->path($picker));
            self::assertSame([$kept, $other], array_column($this->jsonList(), 'id'), $picker);
        }

        foreach ([$kept, $merged] as $asked) {
            $this->getJson($this->path('expenses?vendorId='.$asked));
            self::assertSame([[$recorded, $merged, 'Sotumag']], \array_map(static fn (array $row): array => [$row['id'] ?? null, $row['vendorId'] ?? null, $row['vendorName'] ?? null], $this->jsonList()));
        }
        // Sorted by the name shown: « Sotumag » before « Sotumag Gabès », where the name recorded, « Sotumag Sfax », comes after.
        $this->getJson($this->path('expenses?order[vendor]=asc'));
        self::assertSame([$recorded, $elsewhere], array_column($this->jsonList(), 'id'));
        $draft = $this->anOrder($kept);
        foreach ([$kept, $merged] as $asked) {
            $this->getJson($this->path('purchase-orders?vendorId='.$asked));
            self::assertEqualsCanonicalizing([[$order, 'Sotumag'], [$draft, 'Sotumag']], \array_map(static fn (array $row): array => [$row['id'] ?? null, $row['vendorName'] ?? null], $this->jsonList()));
        }
        $this->getJson($this->path('stock-movements'));
        self::assertSame(['Sotumag'], array_values(array_filter(array_column($this->jsonList(), 'vendorName'))));
        // The list's file names each vendor as the list does.
        self::assertSame(['Sotumag', 'Sotumag Gabès'], $this->expenseFileVendors());

        // The day every expense here is written on.
        $today = '2026-10-20';
        $this->getJson($this->path("reports/expenses-by-supplier?from=$today&to=$today"));
        self::assertResponseIsSuccessful();
        $rows = [];
        foreach ($this->arrayAt($this->json(), 'rows') as $row) {
            self::assertIsArray($row);
            $cells = $row['cells'] ?? null;
            self::assertIsArray($cells);
            $rows[] = [$row['key'] ?? null, $cells['supplier'] ?? null, $cells['expenses'] ?? null];
        }
        self::assertSame([[$kept, 'Sotumag', 1], [$other, 'Sotumag Gabès', 1]], $rows);
        $this->getJson($this->path("reports/expenses-by-supplier/documents?from=$today&to=$today&row=$kept"));
        self::assertResponseIsSuccessful();
        self::assertSame([$recorded], array_column($this->arrayAt($this->json(), 'documents'), 'id'));

        $this->exportFile($this->path("exports/purchases-journal.csv?from=$today&to=$today"));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Sotumag Sfax', (string) $this->client->getInternalResponse()->getContent());

        // The one merged away asked for answers with what was written to the one kept, too.
        $since = $this->anExpense($kept);
        $this->getJson($this->path('expenses?vendorId='.$merged));
        self::assertEqualsCanonicalizing([$recorded, $since], array_column($this->jsonList(), 'id'));
    }

    /**
     * A withholding paid to a card written in a hurry, merged since into the complete one: the frozen card can be
     * completed no more, so the month's declaration says what it lacks from the vendor kept rather than stop for good.
     */
    public function testTheMonthsWithholdingsAreDeclaredThoughTheVendorMergedAwayWasIncomplete(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-003')];
        $this->em()->getConnection()->update('vendor', ['email' => 'achats@sotumag.tn', 'phone' => '+21671000000', 'address_line1' => '4, rue de Marseille', 'address_city' => 'Tunis'], ['id' => $kept]);
        $expense = $this->anExpense($merged, record: true);
        $today = self::dayOf($this->company);
        $this->postJson($this->path("expenses/$expense/pay"), ['paymentMethod' => 'transfer', 'paidOn' => $today, 'withholdingRate' => '1', 'withholdingOperationCode' => 'RS7_000001']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->merged($kept, [$merged]);

        $this->exportFile($this->path('exports/tej.xml?month='.substr($today, 0, 7)));

        self::assertResponseIsSuccessful();
        $xml = (string) $this->client->getResponse()->getContent();
        // Declared under the vendor recorded, as the books keep it, with the matricule and the contact of the one kept.
        foreach (['Sotumag Gabès', '4, rue de Marseille', 'achats@sotumag.tn', "<Ref_certif_chez_declarant>$expense</Ref_certif_chez_declarant>"] as $said) {
            self::assertStringContainsString($said, $xml);
        }
        self::assertSame(2, substr_count($xml, '<Identifiant>1234567A</Identifiant>'), 'the company, which has the same matricule in these cases, and the vendor kept');
    }

    /**
     * A company may ask its screens to name the vendor a record was made with, by its own name, rather than the one kept:
     * every list and record shows it and sorts by it, while pickers still offer the vendor kept alone.
     */
    public function testAScreenNamesTheVendorRecordedWhenTheCompanyAsks(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003')];
        $recorded = $this->anExpense($merged, record: true);
        $elsewhere = $this->anExpense($other, record: true);
        $order = $this->anOrder($merged);
        $this->aReceipt($merged);
        $this->merged($kept, [$merged]);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company), 'vendors.merged_names_on_screens', SettingLevel::Company, 'recorded', null);

        $this->getJson($this->path('expenses?vendorId='.$kept));
        self::assertSame([[$recorded, $merged, 'Sotumag Sfax']], \array_map(static fn (array $row): array => [$row['id'] ?? null, $row['vendorId'] ?? null, $row['vendorName'] ?? null], $this->jsonList()));
        $this->getJson($this->path("expenses/$recorded"));
        self::assertSame('Sotumag Sfax', $this->json()['vendorName'] ?? null);
        // Sorted by the name shown: « Sotumag Gabès » before « Sotumag Sfax ».
        $this->getJson($this->path('expenses?order[vendor]=asc'));
        self::assertSame([$elsewhere, $recorded], array_column($this->jsonList(), 'id'));
        $this->getJson($this->path('purchase-orders?vendorId='.$kept));
        self::assertSame([[$order, 'Sotumag Sfax']], \array_map(static fn (array $row): array => [$row['id'] ?? null, $row['vendorName'] ?? null], $this->jsonList()));
        $this->getJson($this->path("purchase-orders/$order"));
        self::assertSame('Sotumag Sfax', $this->json()['vendorName'] ?? null);
        $this->getJson($this->path('stock-movements'));
        self::assertSame(['Sotumag Sfax'], array_values(array_filter(array_column($this->jsonList(), 'vendorName'))));
        self::assertSame(['Sotumag Gabès', 'Sotumag Sfax'], $this->expenseFileVendors());
        foreach (['expense-options/vendors?q=sotumag', 'stock-options/vendors?q=sotumag', 'purchase-order-options/vendors?q=sotumag'] as $picker) {
            $this->getJson($this->path($picker));
            self::assertSame([$kept, $other], array_column($this->jsonList(), 'id'), $picker);
        }
    }

    /**
     * A recurring expense names whom its model was bought from, and « À surveiller » whose bill a draft's amount is to
     * be checked against, as the expenses' own screens do: the vendor kept, or the one recorded when the company asks.
     */
    public function testARecurringExpenseAndADraftToCheckNameTheVendorTheirExpenseShows(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $model = $this->anExpense($merged, record: true);
        $this->postJson($this->path('recurring-expenses'), ['modelExpenseId' => $model, 'unit' => 'week', 'every' => 1, 'anchor' => null, 'monthDay' => null, 'ordinal' => null, 'weekday' => null, 'startsOn' => self::dayOf($this->company), 'endsOn' => null, 'variableAmount' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $recurring = $this->stringAt($this->json(), 'id');
        $draft = $this->anExpense($merged);
        $this->merged($kept, [$merged]);
        // Written by hand: a merge moves the drafts it finds, those in the bin included, and one still naming the vendor
        // merged away is named like the rest.
        $this->em()->getConnection()->executeStatement('UPDATE expense SET amount_to_check = true, vendor_id = ? WHERE id = ?', [$merged, $draft]);
        $named = function () use ($model, $draft, $recurring): array {
            $names = [];
            foreach (["expenses/$model", "expenses/$draft"] as $path) {
                $this->getJson($this->path($path));
                $names[] = $this->json()['vendorName'] ?? null;
            }
            foreach (['recurring-expenses', "recurring-expenses/$recurring"] as $path) {
                $this->getJson($this->path($path));
                self::assertResponseIsSuccessful();
                $names[] = ('recurring-expenses' === $path ? $this->jsonList()[0] ?? [] : $this->json())['payee'] ?? null;
            }
            $this->getJson($this->path('watch/expenses.amount_to_check'));
            self::assertResponseIsSuccessful();
            foreach ($this->jsonList() as $row) {
                $names[] = \is_array($row['params'] ?? null) ? $row['params']['payee'] ?? null : null;
            }

            return $names;
        };

        self::assertSame(array_fill(0, 5, 'Sotumag'), $named());

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company), 'vendors.merged_names_on_screens', SettingLevel::Company, 'recorded', null);

        self::assertSame(array_fill(0, 5, 'Sotumag Sfax'), $named());
    }

    /**
     * The orders list sorts by the vendor name it shows, and « À surveiller »'s late orders name it: the vendor kept for
     * one merged away, a vendor renamed by its name now, or each order's own when the company names the vendor recorded.
     */
    public function testOrdersAreSortedAndWatchedByTheVendorNameTheListShows(): void
    {
        $this->signedIn();
        [$kept, $merged, $renamed] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-004')];
        $sfax = $this->anOrder($merged, sent: true);
        $sud = $this->anOrder($renamed, sent: true);
        // A sent order awaited since yesterday is late; its number and day written here, as sending is not what is tested.
        $this->em()->getConnection()->executeStatement("UPDATE purchase_order SET expected_on = ?, number = 'BC-' || left(id::text, 13) WHERE id IN (?, ?)", [self::dayOf($this->company, '-1 day'), $sfax, $sud]);
        $this->merged($kept, [$merged]);
        // Renamed since: « Visserie du Sud » is now « Atlas Visserie ».
        $this->em()->getConnection()->executeStatement('UPDATE vendor SET name = ? WHERE id = ?', ['Atlas Visserie', $renamed]);

        // Shown: « Sotumag » (kept) and « Atlas Visserie »; saved: « Sotumag Sfax » and « Visserie du Sud ».
        self::assertSame([[$sud, 'Atlas Visserie'], [$sfax, 'Sotumag']], $this->ordersByVendor('asc'));
        self::assertSame([[$sfax, 'Sotumag'], [$sud, 'Atlas Visserie']], $this->ordersByVendor('desc'));
        self::assertSame([$sfax => 'Sotumag', $sud => 'Atlas Visserie'], $this->lateOrderVendors());
        // The vendors the sort names, read as the ids the port is asked for: a text in their place stops the closure.
        $vendors = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), static::getContainer()->get(PurchaseOrderRepository::class)->vendorIds($this->company->getId()));
        self::assertSame(self::sorted([$merged, $renamed]), self::sorted($vendors));

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company), 'vendors.merged_names_on_screens', SettingLevel::Company, 'recorded', null);

        self::assertSame([[$sfax, 'Sotumag Sfax'], [$sud, 'Visserie du Sud']], $this->ordersByVendor('asc'));
        self::assertSame([[$sud, 'Visserie du Sud'], [$sfax, 'Sotumag Sfax']], $this->ordersByVendor('desc'));
        self::assertSame([$sfax => 'Sotumag Sfax', $sud => 'Visserie du Sud'], $this->lateOrderVendors());
    }

    /**
     * The orders list finds an order by the vendor name it shows as well as by the name the order saved: the vendor kept
     * for one merged away, a vendor renamed by its name now; where the company names the vendor recorded, by the saved
     * name alone. Its status chips count what it finds.
     */
    public function testOrdersAreFoundByTheVendorNameTheListShows(): void
    {
        $this->signedIn();
        [$kept, $merged, $other, $renamed] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003'), $this->vendorId('F-004')];
        // Sent, so the order of the vendor merged away still names it: a merge moves a draft to the vendor kept.
        $sfax = $this->anOrder($merged, sent: true);
        $gabes = $this->anOrder($other, sent: true);
        $sud = $this->anOrder($renamed, sent: true);
        $this->merged($kept, [$merged]);
        // Renamed since: the vendor kept is « Quincaillerie Nord », « Visserie du Sud » is « Atlas Visserie », and the vendor
        // merged away is « Comptoir Sfax », a name no screen shows, as its orders show the vendor kept.
        foreach ([$kept => 'Quincaillerie Nord', $renamed => 'Atlas Visserie', $merged => 'Comptoir Sfax'] as $id => $name) {
            $this->em()->getConnection()->executeStatement('UPDATE vendor SET name = ? WHERE id = ?', [$name, $id]);
        }

        self::assertSame([$sud], $this->ordersFound('atlas'));
        self::assertSame([$sfax], $this->ordersFound('quincaillerie'));
        self::assertSame([], $this->ordersFound('comptoir'));
        self::assertSame([$sud], $this->ordersFound('visserie du sud'));
        self::assertSame([$sfax], $this->ordersFound('sotumag sfax'));
        self::assertSame(self::sorted([$sfax, $gabes]), $this->ordersFound('sotumag'));
        self::assertSame(1, $this->ordersCounted('quincaillerie'));

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company), 'vendors.merged_names_on_screens', SettingLevel::Company, 'recorded', null);

        self::assertSame([], $this->ordersFound('atlas'));
        self::assertSame([], $this->ordersFound('quincaillerie'));
        self::assertSame([$sud], $this->ordersFound('visserie du sud'));
        self::assertSame([$sfax], $this->ordersFound('sotumag sfax'));
        self::assertSame(0, $this->ordersCounted('quincaillerie'));
    }

    /** @return list<string> the ids of the orders the list finds for these words, sorted */
    private function ordersFound(string $words): array
    {
        $this->getJson($this->path('purchase-orders?q='.rawurlencode($words)));
        self::assertResponseIsSuccessful();

        return self::sorted(\array_map(fn (array $row): string => $this->stringAt($row, 'id'), $this->jsonList()));
    }

    /** How many orders the list's status chips count for these words, all statuses together. */
    private function ordersCounted(string $words): mixed
    {
        $this->getJson($this->path('purchase-order-status-counts?q='.rawurlencode($words)));
        self::assertResponseIsSuccessful();

        return $this->json()['all'] ?? null;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /** @return list<array{mixed, mixed}> each order's id and the vendor it names, in the list sorted by vendor */
    private function ordersByVendor(string $direction): array
    {
        $this->getJson($this->path("purchase-orders?order[vendor]=$direction"));
        self::assertResponseIsSuccessful();

        return \array_map(static fn (array $row): array => [$row['id'] ?? null, $row['vendorName'] ?? null], $this->jsonList());
    }

    /** @return array<string, mixed> the vendor each late order names, by order */
    private function lateOrderVendors(): array
    {
        $this->getJson($this->path('watch/purchase_order.to_receive'));
        self::assertResponseIsSuccessful();
        $vendors = [];
        foreach ($this->jsonList() as $row) {
            $vendors[$this->stringAt($row, 'subjectId')] = \is_array($row['params'] ?? null) ? $row['params']['vendor'] ?? null : null;
        }
        ksort($vendors);

        return $vendors;
    }

    /** An order sent before the merge is the vendor merged away's: its goods are still received, naming it as the order does. */
    public function testAnOrderSentBeforeTheMergeIsStillReceived(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $order = $this->anOrder($merged);
        $this->postJson($this->path("purchase-orders/$order/send"), null);
        self::assertResponseIsSuccessful();
        $line = $this->em()->getConnection()->fetchOne('SELECT id::text FROM purchase_order_line WHERE purchase_order_id = ?', [$order]);
        self::assertIsString($line);
        $this->merged($kept, [$merged]);
        $this->getJson($this->path('stock-locations'));
        $site = $this->stringAt($this->jsonList()[0], 'id');

        $this->postJson($this->path("purchase-orders/$order/receipts"), ['receivedOn' => self::dayOf($this->company), 'lines' => [['orderLineId' => $line, 'locationId' => $site, 'quantity' => '4']]]);

        self::assertResponseIsSuccessful();
        self::assertSame([$merged], $this->em()->getConnection()->fetchFirstColumn('SELECT vendor_id::text FROM stock_movement WHERE company_id = ?', [$this->companyId()]));
    }

    /**
     * A file written before the merge still names the vendor merged away: a product's supplier is taken as the vendor
     * kept, and said so on the row, while a row of the vendors' own file is refused, as it would rewrite what was merged.
     */
    public function testAFileNamingAVendorMergedAwayTakesTheVendorKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];
        $this->merged($kept, [$merged]);
        $followed = ['number' => 'F-002', 'kept' => 'F-001'];

        $this->importFile($this->path('import-jobs/product-vendors'), 'product-vendors.csv', "product_reference,vendor_number,vendor_code\nVIS-6,F-002,SFX-6\n", ['mode' => 'create', 'dryRun' => '0']);
        $this->assertImportStands();
        self::assertSame([[2], [['line' => 2, 'column' => 'vendor_number', 'code' => 'vendor_followed', 'params' => $followed]]], [$this->json()['created'], $this->json()['notes']]);

        $this->importFile($this->path('import-jobs/products'), 'products.csv', "reference,name,unit_code,unit_price_net,supplier_number,supplier_code\nBOU-8,BOU-8,C62,1,F-002,SFX-8\n", ['mode' => 'upsert', 'dryRun' => '0']);
        $this->assertImportStands();
        self::assertSame([[2], [['line' => 2, 'column' => 'supplier_number', 'code' => 'vendor_followed', 'params' => $followed]]], [$this->json()['updated'], $this->json()['notes']]);

        self::assertEqualsCanonicalizing([[$this->products['BOU-8'], $kept], [$this->products['VIS-6'], $kept]], $this->supplied());
        self::assertSame([$kept, $kept], $this->em()->getConnection()->fetchFirstColumn('SELECT supplier_id::text FROM product_barcode WHERE company_id = ? ORDER BY code', [$this->companyId()]));

        $this->importFile($this->path('import-jobs/vendors'), 'vendors.csv', "number,name\nF-002,Sotumag Sfax II\n", ['mode' => 'upsert', 'dryRun' => '0']);
        $this->assertImportStopped();
        $rejected = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($rejected[0] ?? null);
        self::assertSame([2, 'number', 'vendor_merged', $followed], [$rejected[0]['line'] ?? null, $rejected[0]['column'] ?? null, $rejected[0]['code'] ?? null, $rejected[0]['params'] ?? null]);
        self::assertSame('Sotumag Sfax', $this->em()->getConnection()->fetchOne('SELECT name FROM vendor WHERE id = ?', [$merged]));
    }

    /** Two vendors registered under different numbers are two businesses, whatever their names say. */
    public function testVendorsRegisteredUnderDifferentNumbersAreNotMerged(): void
    {
        $this->signedIn();
        [$kept, $twin, $unregistered, $other] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003'), $this->vendorId('F-004')];

        $this->postJson($this->path('record-merges'), ['subject' => 'vendor', 'keptId' => $kept, 'ids' => [$twin, $other]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_mismatch', 'column' => 'identifiers'], $this->json());
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor WHERE merged_into_id IS NOT NULL'));
        // The same number, or none on one side, is no mismatch.
        $this->merged($kept, [$twin, $unregistered]);
    }

    /** A vendor merged earlier into one that is now merged away follows on to the vendor kept, and back with the undo. */
    public function testAnEarlierAliasFollowsOnToTheVendorKept(): void
    {
        $this->signedIn();
        [$kept, $middle, $first] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003')];
        $this->merged($middle, [$first]);

        $merge = $this->merged($kept, [$middle]);

        self::assertSame($kept, $this->em()->getConnection()->fetchOne('SELECT merged_into_id::text FROM vendor WHERE id = ?', [$first]));
        $this->postJson($this->path('record-removals/'.$this->stringAt($merge, 'id').'/restore'), null);
        self::assertResponseIsSuccessful();
        self::assertSame($middle, $this->em()->getConnection()->fetchOne('SELECT merged_into_id::text FROM vendor WHERE id = ?', [$first]));
    }

    public function testAMergeWhoseVendorKeptWasMergedSinceIsUndoneOnlyAfterThatOne(): void
    {
        $this->signedIn();
        [$kept, $middle, $first] = [$this->vendorId('F-001'), $this->vendorId('F-002'), $this->vendorId('F-003')];
        $earlier = $this->merged($middle, [$first]);
        $later = $this->merged($kept, [$middle]);

        $this->postJson($this->path('record-removals/'.$this->stringAt($earlier, 'id').'/restore'), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_alias'], $this->json());
        $this->postJson($this->path('record-removals/'.$this->stringAt($later, 'id').'/restore'), null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('record-removals/'.$this->stringAt($earlier, 'id').'/restore'), null);
        self::assertResponseIsSuccessful();
        self::assertSame([null, null], \array_map(fn (string $id): mixed => $this->em()->getConnection()->fetchOne('SELECT merged_into_id::text FROM vendor WHERE id = ?', [$id]), [$middle, $first]));
    }

    /** Before anything runs, the screen says what each vendor would hand over and what would stay with it. */
    public function testThePreviewSaysWhatMovesAndWhatStays(): void
    {
        $this->signedIn();
        $merged = $this->vendorId('F-002');
        $this->supplies('VIS-6', $merged);
        $this->aSupplierCode('BOU-8', $merged, 'SFX-88');
        $this->anExpense($merged);
        $this->anExpense($merged, record: true);
        $this->anOrder($merged);
        $this->aReceipt($merged);

        $this->getJson($this->path('record-merges/preview?subject=vendor&ids[]='.$merged));

        self::assertResponseIsSuccessful();
        self::assertSame([[
            'id' => $merged,
            'label' => 'F-002 Sotumag Sfax',
            'moves' => [['table' => 'expense', 'count' => 1], ['table' => 'product_barcode', 'count' => 1], ['table' => 'product_vendor', 'count' => 1], ['table' => 'purchase_order', 'count' => 1]],
            'stays' => [['table' => 'expense', 'count' => 1], ['table' => 'stock_movement', 'count' => 1]],
            'carries' => [],
        ]], $this->json());
    }

    public function testMergingVendorsTakesWritingThemAndAProofGivenAgain(): void
    {
        $this->signedIn(prove: false);
        [$kept, $merged] = [$this->vendorId('F-001'), $this->vendorId('F-002')];

        $this->postJson($this->path('record-merges'), ['subject' => 'vendor', 'keptId' => $kept, 'ids' => [$merged]]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->json()['error'] ?? null);

        $this->createUser('reader@twes.local', self::PASSWORD, $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, ['company.read', 'vendor.read'], 'reader');
        $this->login('reader@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson($this->path('record-merges'), ['subject' => 'vendor', 'keptId' => $kept, 'ids' => [$merged]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->path('record-merges/preview?subject=vendor&ids[]='.$merged));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM vendor WHERE merged_into_id IS NOT NULL'));
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $connection = $this->em()->getConnection();

        return [
            'vendors' => $connection->fetchAllAssociative('SELECT id::text, number, merged_into_id::text, is_active FROM vendor WHERE company_id = ? ORDER BY number', [$this->companyId()]),
            'supplied' => $connection->fetchAllAssociative('SELECT id::text, product_id::text, vendor_id::text, created_at FROM product_vendor WHERE company_id = ? ORDER BY id', [$this->companyId()]),
            'codes' => $connection->fetchAllAssociative('SELECT id::text, supplier_id::text FROM product_barcode WHERE company_id = ? ORDER BY id', [$this->companyId()]),
        ];
    }

    /** @return list<array{0: string, 1: string}> product and vendor of each link, in order */
    private function supplied(): array
    {
        return \array_map(
            static fn (array $row): array => [\is_string($row['product_id']) ? $row['product_id'] : '', \is_string($row['vendor_id']) ? $row['vendor_id'] : ''],
            $this->em()->getConnection()->fetchAllAssociative('SELECT product_id::text AS product_id, vendor_id::text AS vendor_id FROM product_vendor WHERE company_id = ? ORDER BY product_id, vendor_id', [$this->companyId()]),
        );
    }

    /** A merge stays undoable for the company's own window, as a delete does (records.undoable_for). */
    public function testTheMergeKeepsTheCompanysOwnWindow(): void
    {
        $this->signedIn();
        $this->companyChooses($this->company, 'records.undoable_for', 3);
        $merge = $this->merged($this->vendorId('F-001'), [$this->vendorId('F-002')]);

        self::assertSame(10_800, $this->em()->getConnection()->fetchOne('SELECT EXTRACT(EPOCH FROM effective_at - removed_at)::int FROM record_removal WHERE id = ?', [$this->stringAt($merge, 'id')]));
    }

    /**
     * @param list<string> $merged
     *
     * @return array<string, mixed>
     */
    private function merged(string $kept, array $merged): array
    {
        $this->postJson($this->path('record-merges'), ['subject' => 'vendor', 'keptId' => $kept, 'ids' => $merged]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->json();
    }

    /**
     * Makes the merges, then undoes them in the order given: after each, the products are bought as the merges still
     * standing alone would have made them, nothing said changed since, and after the last as they were, row for row.
     *
     * @param array<array-key, string>            $vendors by name
     * @param list<array{string, string}>         $links   a product's reference and a vendor's name each
     * @param list<array{string, string, string}> $merges  the subject, the one kept and the one merged into it
     * @param list<int>                           $undone  the merges' places
     */
    private function assertEachUndoLeavesTheOthersAlone(array $vendors, array $links, array $merges, array $undone): void
    {
        foreach ($links as [$product, $vendor]) {
            $this->supplies($product, $vendors[$vendor]);
        }
        $before = $this->state();
        $ids = [];
        foreach ($merges as [$subject, $kept, $gone]) {
            $of = 'vendor' === $subject ? $vendors : $this->products;
            $this->postJson($this->path('record-merges'), ['subject' => $subject, 'keptId' => $of[$kept], 'ids' => [$of[$gone]]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $ids[] = $this->stringAt($this->json(), 'id');
        }
        foreach ($undone as $place) {
            $this->postJson($this->path("record-removals/$ids[$place]/restore"), null);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
            $said = $this->effects('records.merge_values_kept');
            unset($merges[$place]);
            $bought = [];
            foreach ($links as [$product, $vendor]) {
                foreach ($merges as [$subject, $kept, $gone]) {
                    $product = 'product' === $subject && $product === $gone ? $kept : $product;
                    $vendor = 'vendor' === $subject && $vendor === $gone ? $kept : $vendor;
                }
                $bought["$product/$vendor"] = [$this->products[$product], $vendors[$vendor]];
            }
            self::assertEqualsCanonicalizing(array_values($bought), $this->supplied(), "after undoing the merge $place");
            self::assertSame([], $said, 'nobody changed anything since');
        }
        self::assertSame($before, $this->state());
    }

    /** @param list<string> $references */
    private function aProductEach(array $references): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($company);
        self::assertNotNull($piece);
        foreach ($references as $reference) {
            $product = Product::create($company, $reference, new ProductDetails($reference, null, ProductKind::Goods, '0.500'), $piece, null, [], self::heldNow());
            $this->em()->persist($product);
            $this->products[$reference] = $product->getId()->toRfc4122();
        }
        $this->em()->flush();
    }

    private function supplies(string $reference, string $vendor): void
    {
        $this->em()->getConnection()->insert('product_vendor', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'product_id' => $this->products[$reference], 'vendor_id' => $vendor, 'created_at' => '2026-10-20 08:00:00']);
    }

    private function aSupplierCode(string $reference, string $vendor, string $code): void
    {
        $this->em()->getConnection()->insert('product_barcode', ['id' => Uuid::v7()->toRfc4122(), 'company_id' => $this->companyId(), 'product_id' => $this->products[$reference], 'supplier_id' => $vendor, 'role' => 'supplier', 'code' => $code, 'match_key' => $code, 'quantity' => 1, 'created_at' => '2026-10-20 08:00:00']);
    }

    private function anExpense(string $vendor, bool $record = false): string
    {
        $tax = $this->em()->getConnection()->fetchOne('SELECT id FROM tax_component WHERE company_id = ? AND code = ?', [$this->companyId(), 'TVA19']);
        self::assertIsString($tax);
        $this->postJson($this->path('expenses'), [
            'date' => '2026-10-20', 'reference' => null, 'description' => 'Visserie', 'vendorId' => $vendor,
            'categoryId' => $this->aCategory(), 'lines' => [['amountNet' => '10.000', 'taxComponentIds' => [$tax]]], 'notes' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        if ($record) {
            $this->postJson($this->path('expenses/'.$id.'/record'), null);
            self::assertResponseIsSuccessful();
        }

        return $id;
    }

    private function aCategory(): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id::text FROM expense_category WHERE company_id = ? LIMIT 1', [$this->companyId()]);
        if (\is_string($id)) {
            return $id;
        }
        $this->postJson($this->path('expense-categories'), ['name' => 'Achats', 'parentId' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** A sent order is written as one: sending it prints and numbers it, which is not what is tested here. */
    private function anOrder(string $vendor, bool $sent = false): string
    {
        $this->postJson($this->path('purchase-orders'), ['vendorId' => $vendor, 'lines' => [['productId' => $this->products['VIS-6'], 'quantity' => '10']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        if ($sent) {
            // issue-shortcut: sending prints and numbers the order, which is not what a merge test reads
            $this->em()->getConnection()->update('purchase_order', ['status' => 'sent'], ['id' => $id]);
        }

        return $id;
    }

    private function aReceipt(string $vendor): string
    {
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();
        $site = $this->stringAt($this->jsonList()[0], 'id');
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->products['VIS-6'], 'locationId' => $site, 'quantity' => '3', 'vendorId' => $vendor]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->em()->getConnection()->fetchOne('SELECT id::text FROM stock_movement WHERE vendor_id = ? ORDER BY at DESC, id DESC LIMIT 1', [$vendor]);
        self::assertIsString($id);

        return $id;
    }

    private function vendorOf(string $table, string $id): ?string
    {
        $vendor = $this->em()->getConnection()->fetchOne(\sprintf('SELECT vendor_id::text FROM %s WHERE id = ?', $table), [$id]);

        return \is_string($vendor) ? $vendor : null;
    }

    private function vendorId(string $number): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id::text FROM vendor WHERE number = ? AND company_id = ?', [$number, $this->companyId()]);
        self::assertIsString($id);

        return $id;
    }

    private function signedIn(bool $prove = true): void
    {
        $permissions = ['company.read', 'vendor.read', 'vendor.write', 'vendor.remove', 'expense.read', 'expense.write', 'expense.remove', 'purchase.read', 'purchase.write', 'purchase.remove', 'purchase.receive', 'stock.read', 'stock.write', 'stock.remove', 'product.read', 'product.write', 'product.remove', 'product.cost.read', 'accounting.export'];
        $this->createUser('shop@twes.local', self::PASSWORD, $this->company, $permissions, 'member');
        $this->login('shop@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();
        if ($prove) {
            $this->stepUp(self::PASSWORD);
        }
    }

    private function companyId(): string
    {
        return $this->company->getId()->toRfc4122();
    }

    /** @return list<string> the vendor column of the expenses file, sorted */
    private function expenseFileVendors(): array
    {
        $this->exportFile($this->path('exports/expenses.csv'));
        self::assertResponseIsSuccessful();
        $lines = array_values(array_filter(explode("\n", (string) $this->client->getInternalResponse()->getContent()), static fn (string $line): bool => '' !== trim($line)));
        $header = \array_map(\strval(...), str_getcsv(ltrim($lines[0] ?? '', "\xEF\xBB\xBF"), escape: ''));
        $column = array_search('vendor', $header, true);
        self::assertIsInt($column);
        $vendors = \array_map(static fn (string $line): string => (string) (str_getcsv($line, escape: '')[$column] ?? ''), \array_slice($lines, 1));
        sort($vendors);

        return $vendors;
    }

    private function path(string $rest): string
    {
        return '/api/companies/'.$this->companyId().'/'.$rest;
    }
}
