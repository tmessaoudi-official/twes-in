<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Erasure\Application\EndDueErasures;
use App\Erasure\Application\ErasureCatalogue;
use App\Erasure\Application\UndoErasure;
use App\Erasure\Domain\Exception\ErasureNoLongerPending;
use App\Files\Application\FileStorage;
use App\Files\Application\StoredFileMissing;
use App\Files\Infrastructure\Scheduler\RemoveUnnamedBytesEveryHour;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Recurring\Application\ManageRecurringInvoices;
use App\Records\Application\EndDueRemovals;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Domain\Model\Schedule;
use App\Shared\Domain\ValueObject\ScheduleAnchor;
use App\Shared\Domain\ValueObject\ScheduleUnit;
use App\Shared\Infrastructure\Realtime\LiveChangesAnswer;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Unit\Files\Application\AttachmentsTest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * « Effacer des données »: the owner, having just proved who they are, takes a part of the company's data away for every
 * member at once, and may put it all back for 24 hours; then the copy goes, and the files only it named with it.
 */
final class DataErasureTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';
    /** Every table the two parts of this slice reach, compared row for row before an erasure and after its undo. */
    private const array TABLES = [
        'venue_area', 'venue_spot', 'venue_structure', 'stock_location',
        'invoice', 'invoice_line', 'invoice_line_tax', 'invoice_tax',
        'delivery_note', 'delivery_note_line', 'delivery_note_line_tax',
        'quote', 'quote_line', 'quote_line_tax', 'attachment', 'file',
    ];

    private Company $company;
    private string $establishmentId;
    private string $customerId;
    private string $productId;
    private ?string $otherCompanyId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->establishmentId = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0]->getId()->toRfc4122();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, self::heldNow()));
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Perceuse', null, ProductKind::Goods, '120'), $unit, null, [], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();
        $this->customerId = $customer->getId()->toRfc4122();
        $this->productId = $product->getId()->toRfc4122();
    }

    public function testThePageIsTheOwnersAndOpensOnlyOnAFreshProofOfWhoIsThere(): void
    {
        // A member holding every permission is still not the owner.
        $this->signedIn('admin@twes.local', 'admin');
        $this->getJson($this->path('data-erasure'));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('owner_only', $this->stringAt($this->json(), 'error'));
        $this->stepUp(self::PASSWORD);
        $this->postJson($this->path('data-erasures'), ['parts' => ['stock_map']]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('owner_only', $this->stringAt($this->json(), 'error'));

        $this->signedIn('owner@twes.local', 'owner');
        $this->getJson($this->path('data-erasure'));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));
        $this->postJson($this->path('data-erasures'), ['parts' => ['stock_map']]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));

        // The proof holds a few minutes: erasing past them asks again, though the page was opened in time.
        $this->stepUp(self::PASSWORD);
        $this->getJson($this->path('data-erasure'));
        self::assertResponseIsSuccessful();
        $this->moveClock('+6 minutes');
        try {
            $this->postJson($this->path('data-erasures'), ['parts' => ['stock_map']]);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
            self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));
        } finally {
            $this->clockBack();
        }

        // Somebody of another company meets the same 404 as for any company of others.
        $other = $this->createCompany('Ailleurs');
        $this->createUser('stranger@twes.local', self::PASSWORD, $other);
        $this->login('stranger@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->getJson($this->path('data-erasure'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, $this->rowsOf('SELECT COUNT(*) FROM data_erasure'));
    }

    public function testThePageCountsWhatEachPartWouldTakeAndWhatItKeeps(): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $this->drawAFloor(0);
        $this->documents();

        $this->getJson($this->path('data-erasure'));

        self::assertResponseIsSuccessful();
        self::assertEquals([
            ['part' => 'stock_map', 'counts' => ['floors' => 1, 'places' => 2, 'structures' => 1]],
            // Two of the four drafts stay: one is what a recurring invoice copies, the other an invoice already issued.
            ['part' => 'drafts', 'counts' => ['drafts' => 2, 'quotes' => 1]],
            // Each part as it would go alone: the documents that stay name the customer and the product.
            ['part' => 'products', 'counts' => ['products' => 0, 'archived' => 1, 'price_lists' => 0]],
            ['part' => 'customers', 'counts' => ['customers' => 0, 'archived' => 1, 'price_lists' => 0]],
            ['part' => 'vendors', 'counts' => ['vendors' => 0, 'archived' => 0]],
            ['part' => 'stock_reset', 'counts' => ['products' => 1]],
        ], $this->json()['parts']);
        self::assertNull($this->json()['pending']);
    }

    #[DataProvider('proofOrNone')]
    public function testPartsNoErasureKnowsAreRefused(bool $proved): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        if ($proved) {
            $this->stepUp(self::PASSWORD);
        }

        $this->postJson($this->path('data-erasures'), ['parts' => ['stock_map', 'nothing_of_the_kind']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['unknown_part', ['part' => 'nothing_of_the_kind']], $this->refusalOf('parts'));
        $this->postJson($this->path('data-erasures'), ['parts' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['no_part', []], $this->refusalOf('parts'));

        $this->postJson($this->path('data-erasures'), ['parts' => ['stock_map']]);
        self::assertResponseStatusCodeSame($proved ? Response::HTTP_CREATED : Response::HTTP_FORBIDDEN);
        if (!$proved) {
            self::assertSame('step_up_required', $this->json()['error'] ?? null);
            self::assertSame(0, $this->rowsOf('SELECT COUNT(*) FROM data_erasure'));
        }
    }

    public function testErasingTakesThePartsAwayAtOnceAndUndoPutsBackEveryRowAsItWas(): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        [$rack] = $this->drawAFloor(0);
        [$quoteGone, $quoteKept] = $this->documents();
        // A file taken off is kept for its « Annuler »: it goes with its quote and comes back still taken off.
        $this->uploadFile($this->path("quotes/$quoteGone/attachments"), 'plan.pdf', AttachmentsTest::PDF);
        $this->uploadFile($this->path("quotes/$quoteGone/attachments"), 'ancien.pdf', AttachmentsTest::PDF);
        $this->sendJson('DELETE', $this->path("quotes/$quoteGone/attachments/".$this->stringAt($this->json(), 'id')));
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM attachment WHERE entity_id = '$quoteGone' AND removed_at IS NOT NULL"));
        // Another company's plan and drafts are none of this erasure's business.
        $elsewhere = $this->otherCompanysRows();
        $before = $this->snapshot();
        // A line's section is one of its columns: it must come back with the line, title included.
        self::assertStringContainsString('"section": "Fournitures"', implode("\n", $before['invoice_line']));

        $this->getJson($this->path('data-erasure'));
        // Every part the page offers: the largest erasure there is, whose answer must still name all it changed.
        $offered = $this->json()['parts'];
        self::assertIsArray($offered);
        self::assertSame(ErasureCatalogue::PARTS, array_column($offered, 'part'));
        $this->postJson($this->path('data-erasures'), ['parts' => ['stock_map', 'drafts']], server: ['HTTP_X_TAB' => 'tab-1']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $erasure = $this->json();
        self::assertSame(['stock_map', 'drafts'], $erasure['parts']);
        self::assertEqualsCanonicalizing(['venue_area', 'venue_spot', 'venue_structure', 'stock_location', 'invoice', 'payment', 'delivery_note', 'quote', 'recurring_invoice'], $erasure['kinds'], 'what the screens read again');
        $kinds = $erasure['kinds'];
        self::assertIsArray($kinds);
        self::assertEqualsCanonicalizing([...$kinds, 'data_erasure'], $this->kindsNamed('data.erased'), 'the answer tells this tab every kind, and the erasure itself');
        self::assertSame(['stock_map' => ['floors' => 1, 'places' => 2, 'structures' => 1], 'drafts' => ['drafts' => 2, 'quotes' => 1]], $erasure['counts']);
        $erasureId = $this->stringAt($erasure, 'id');
        self::assertEqualsWithDelta(self::heldNow()->modify('+24 hours'), new \DateTimeImmutable($this->stringAt($erasure, 'effectiveAt')), 5);

        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM venue_area WHERE company_id = '{$this->companyId()}'"));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM venue_structure WHERE company_id = '{$this->companyId()}'"));
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM stock_location WHERE id = '$rack' AND spot_id IS NULL"), 'the place itself stays, undrawn');
        self::assertSame(2, $this->rowsOf("SELECT COUNT(*) FROM invoice WHERE company_id = '{$this->companyId()}'"), 'the issued one and the recurring model');
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM delivery_note WHERE company_id = '{$this->companyId()}'"));
        self::assertSame([$quoteKept], $this->texts("SELECT id::text FROM quote WHERE company_id = '{$this->companyId()}'"), 'the quote an issued invoice names stays');
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM attachment WHERE company_id = '{$this->companyId()}'"));
        self::assertSame($elsewhere, $this->otherCompanysRows());

        // Written to the activity journal as what went, counted, never as the rows themselves.
        $changes = $this->text("SELECT changes::text FROM audit_log WHERE action = 'data.erased'");
        // A jsonb column orders an object's keys its own way: what matters is what each says.
        self::assertEquals(['parts' => ['stock_map', 'drafts'], 'counts' => ['stock_map' => ['floors' => 1, 'places' => 2, 'structures' => 1], 'drafts' => ['drafts' => 2, 'quotes' => 1]]], json_decode($changes, true));

        $this->getJson($this->path('data-erasures/pending'));
        self::assertResponseIsSuccessful();
        self::assertSame([$erasureId, ['stock_map', 'drafts']], [$this->json()['id'], $this->json()['parts']]);
        $this->getJson($this->path('data-erasure'));
        self::assertSame($erasureId, $this->stringAt($this->section($this->json(), 'pending'), 'id'));

        $this->postJson($this->path("data-erasures/$erasureId/undo"), null, server: ['HTTP_X_TAB' => 'tab-1']);

        self::assertResponseIsSuccessful();
        self::assertSame('undone', $this->stringAt($this->json(), 'state'));
        self::assertEqualsCanonicalizing([...$kinds, 'data_erasure'], $this->kindsNamed('data.erasure_undone'), 'and every kind that came back');
        self::assertSame($before, $this->snapshot(), 'every row back as it was, the place drawn again');
        self::assertSame(0, $this->rowsOf('SELECT COUNT(*) FROM data_erasure_row'), 'and the copy gone');
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM audit_log WHERE action = 'data.erasure_undone'"));
        $this->getJson($this->path('data-erasures/pending'));
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->postJson($this->path("data-erasures/$erasureId/undo"), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('erasure_undone', $this->stringAt($this->json(), 'error'), 'undone already, never called final');
    }

    public function testWhatIsMadeAfterThePageOpenedGoesWithTheRestAndComesBackWithIt(): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $this->getJson($this->path('data-erasure'));
        $this->quote();
        $before = $this->snapshot();

        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['drafts' => ['drafts' => 0, 'quotes' => 1]], $this->json()['counts']);
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM quote_line WHERE company_id = '{$this->companyId()}'"));

        $this->postJson($this->path('data-erasures/'.$this->stringAt($this->json(), 'id').'/undo'), null);
        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->snapshot());
    }

    #[DataProvider('proofOrNone')]
    public function testWhileOneErasureMayStillBeUndoneAnotherWaits(bool $proved): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $this->postJson($this->path('data-erasures'), ['parts' => ['stock_map']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $first = $this->stringAt($this->json(), 'id');
        if (!$proved) {
            $this->withoutProof(self::PASSWORD);
        }

        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'erasure_pending', 'id' => $first], $this->json());
        if (!$proved) {
            // The undo asks no proof; once nothing waits, the erasure asks one again.
            $this->postJson($this->path("data-erasures/$first/undo"), null);
            self::assertResponseIsSuccessful();
            $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
            self::assertSame('step_up_required', $this->json()['error'] ?? null);

            return;
        }

        $this->postJson($this->path("data-erasures/$first/undo"), null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testUndoRefusesNamingWhatWasMadeSinceInItsWay(): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $this->drawAFloor(0);
        $this->postJson($this->path('data-erasures'), ['parts' => ['stock_map']]);
        $erasureId = $this->stringAt($this->json(), 'id');
        // A new ground floor takes the level the erased one stood on.
        $this->floor('Nouveau rez-de-chaussée', 0);

        $this->postJson($this->path("data-erasures/$erasureId/undo"), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'erasure_conflict', 'table' => 'venue_area'], $this->json());
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM venue_spot WHERE company_id = '{$this->companyId()}'"), 'nothing came back by halves');
        self::assertSame(['pending', 1], [$this->text("SELECT state FROM data_erasure WHERE id = '$erasureId'"), $this->rowsOf("SELECT COUNT(*) FROM data_erasure_row WHERE erasure_id = '$erasureId' AND table_name = 'venue_area'")]);
    }

    /**
     * A customer or a product only the erased rows named has nothing naming it any more, so it may be deleted: the undo
     * then says which kind of record to put back first, never that something new stands in the way, and works once it is.
     */
    #[DataProvider('namedByAQuote')]
    public function testUndoSaysWhichRecordDeletedSinceToPutBackFirst(string $subject, string $table): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $quote = $this->quote();
        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $erasureId = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('record-removals'), ['subject' => $subject, 'ids' => ['customer' === $subject ? $this->customerId : $this->productId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path("data-erasures/$erasureId/undo"), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'erasure_names_deleted', 'table' => $table, 'names' => $subject], $this->json());
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM quote WHERE id = '$quote'"), 'nothing came back by halves');

        $this->postJson($this->path("record-removals/$removal/restore"), null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path("data-erasures/$erasureId/undo"), null);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM quote WHERE id = '$quote'"));
    }

    /** @return iterable<string, array{string, string}> */
    public static function namedByAQuote(): iterable
    {
        yield 'its customer' => ['customer', 'quote'];
        yield 'the product of a line' => ['product', 'quote_line'];
    }

    /**
     * What a waiting erasure's rows may name stays in the bin as long as that erasure may be undone, however short the
     * company keeps its own deletes: the day promised to the erasure would otherwise end with the delete's hour.
     */
    public function testARecordDeletedWhileAnErasureWaitsIsKeptAsLongAsTheErasure(): void
    {
        $this->companyChooses($this->company, 'records.undoable_for', 1);
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $quote = $this->quote();
        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        $erasureId = $this->stringAt($this->json(), 'id');
        $until = $this->stringAt($this->json(), 'effectiveAt');
        $this->postJson($this->path('record-removals'), ['subject' => 'customer', 'ids' => [$this->customerId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');
        self::assertEquals(new \DateTimeImmutable($until), new \DateTimeImmutable($this->text("SELECT effective_at::text || '+00' FROM record_removal WHERE id = '$removal'")));

        $this->moveClock('+3 hours');
        try {
            static::getContainer()->get(EndDueRemovals::class)->handle();
            $this->stepUp(self::PASSWORD);
            $this->postJson($this->path("record-removals/$removal/restore"), null);
            self::assertResponseIsSuccessful();
            $this->postJson($this->path("data-erasures/$erasureId/undo"), null);
            self::assertResponseIsSuccessful();
        } finally {
            $this->clockBack();
        }
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM quote WHERE id = '$quote'"));

        // No erasure waits any more: the company's own hour is back.
        $this->postJson($this->path('record-removals'), ['subject' => 'product_category', 'ids' => [$this->aCategory()]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('01:00:00', $this->text("SELECT (effective_at - removed_at)::text FROM record_removal WHERE subject = 'product_category'"));
    }

    /**
     * A merge points the drafts at the record kept, and an erasure copies them so: undoing the merge first takes its
     * copies back too, or the erasure's undo would bring the drafts back under the wrong customer or product.
     *
     * @param array<string, string> $naming the tables whose rows name the record, and the column naming it
     */
    #[DataProvider('recordsMerged')]
    public function testUndoingAMergeThenTheErasurePutsTheDraftsBackUnderTheirOwnRecord(string $subject, array $naming): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $own = 'customer' === $subject ? $this->customerId : $this->productId;
        $kept = $this->aTwinOf($subject);
        $this->aDraftOfEach();
        $named = fn (): array => \array_map(fn (string $table, string $column): array => $this->texts("SELECT DISTINCT $column::text FROM $table WHERE company_id = '{$this->companyId()}'"), array_keys($naming), $naming);
        $versions = fn (): array => \array_map(fn (string $table): int => $this->rowsOf("SELECT version FROM $table WHERE company_id = '{$this->companyId()}'"), ['quote', 'invoice', 'delivery_note']);
        self::assertSame([[$own], [$own], [$own]], $named());

        $this->postJson($this->path('record-merges'), ['subject' => $subject, 'keptId' => $kept, 'ids' => [$own]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $merge = $this->stringAt($this->json(), 'id');
        self::assertSame([[$kept], [$kept], [$kept]], $named());
        $merged = $versions();
        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $erasure = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path("record-removals/$merge/restore"), null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path("data-erasures/$erasure/undo"), null);
        self::assertResponseIsSuccessful();

        self::assertSame([[$own], [$own], [$own]], $named());
        self::assertSame(\array_map(static fn (int $version): int => $version + 1, $merged), $versions(), 'each another version, for whoever still has it open as the merge left it');
    }

    /**
     * Erased before the merge, the drafts are in no table it reads: the erasure's undo brings them back under the record
     * kept all the same, says so, and the merge's undo takes them back with whatever else it moved.
     *
     * @param array<string, string> $naming the tables whose rows name the record, and the column naming it
     */
    #[DataProvider('recordsMerged')]
    public function testDraftsErasedBeforeAMergeComeBackUnderTheRecordKeptAndGoBackWithTheMergesUndo(string $subject, array $naming): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $own = 'customer' === $subject ? $this->customerId : $this->productId;
        $kept = $this->aTwinOf($subject);
        $this->aDraftOfEach();
        $named = fn (): array => \array_map(fn (string $table, string $column): array => $this->texts("SELECT DISTINCT $column::text FROM $table WHERE company_id = '{$this->companyId()}'"), array_keys($naming), $naming);
        $versions = fn (): array => \array_map(fn (string $table): int => $this->rowsOf("SELECT version FROM $table WHERE company_id = '{$this->companyId()}'"), ['quote', 'invoice', 'delivery_note']);
        $before = $versions();
        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $erasure = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('record-merges'), ['subject' => $subject, 'keptId' => $kept, 'ids' => [$own]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $merge = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path("data-erasures/$erasure/undo"), null);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([[$kept], [$kept], [$kept]], $named());
        self::assertEqualsCanonicalizing(\array_map(static fn (string $table): array => ['kind' => 'records.followed_merge', 'id' => $erasure, 'params' => ['table' => $table, 'count' => 1]], ['quote', 'invoice', 'delivery_note']), $this->effects('records.followed_merge'));
        self::assertSame(\array_map(static fn (int $version): int => $version + 1, $before), $versions(), 'each another version, for whoever still has it open');

        $this->postJson($this->path("record-removals/$merge/restore"), null);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([[$own], [$own], [$own]], $named());
    }

    private function aDraftOfEach(): void
    {
        $this->quote();
        $this->invoice();
        $this->postJson($this->path('delivery-notes'), ['customerId' => $this->customerId, 'establishmentId' => null, 'deliveryDate' => null, 'deliveryAddressLine1' => null, 'deliveryAddressLine2' => null, 'deliveryPostalCode' => null, 'deliveryCity' => null, 'deliveryCountryCode' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function recordsMerged(): iterable
    {
        yield 'their customer' => ['customer', ['quote' => 'customer_id', 'invoice' => 'customer_id', 'delivery_note' => 'customer_id']];
        yield 'the product of their lines' => ['product', ['quote_line' => 'product_id', 'invoice_line' => 'product_id', 'delivery_note_line' => 'product_id']];
    }

    /** Another record the first one is merged into, alike in all a merge compares. */
    private function aTwinOf(string $subject): string
    {
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        if ('customer' === $subject) {
            $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard') ?? self::fail('no standard regime');
            $twin = Customer::create($company, 'CLI-0002', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        } else {
            $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId()) ?? self::fail('no unit');
            $twin = Product::create($company, 'ART-002', new ProductDetails('Perceuse', null, ProductKind::Goods, '120'), $unit, null, [], self::heldNow());
        }
        $this->em()->persist($twin);
        $this->em()->flush();

        return $twin->getId()->toRfc4122();
    }

    private function aCategory(): string
    {
        $this->postJson($this->path('product-categories'), ['name' => 'Quincaillerie']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * The hourly task removing bytes no file row names never takes an erased draft's attachment while the erasure may be
     * undone: its file row stays until the erasure is final, so the bytes are named, whatever their age.
     */
    public function testAPendingErasuresFilesOutliveTheTaskRemovingBytesNoRowNames(): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $quote = $this->quote();
        $this->uploadFile($this->path("quotes/$quote/attachments"), 'plan.pdf', AttachmentsTest::PDF);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $key = $this->text("SELECT f.storage_key FROM file f JOIN attachment a ON a.file_id = f.id WHERE a.entity_id = '$quote'");
        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        $erasureId = $this->stringAt($this->json(), 'id');

        $this->moveClock('+25 hours');
        try {
            static::getContainer()->get(RemoveUnnamedBytesEveryHour::class)();
        } finally {
            $this->clockBack();
        }
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        $owner = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('owner@twes.local')]) ?? self::fail('the owner vanished');
        static::getContainer()->get(UndoErasure::class)->handle($company, $owner->getId(), Uuid::fromString($erasureId));

        self::assertSame(AttachmentsTest::PDF, static::getContainer()->get(FileStorage::class)->read($key), 'the attachment came back with its bytes');
    }

    public function testAfterTwentyFourHoursNothingComesBackAndTheFilesOnlyTheCopyNamedGo(): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $this->stepUp(self::PASSWORD);
        $quote = $this->quote();
        $this->uploadFile($this->path("quotes/$quote/attachments"), 'plan.pdf', AttachmentsTest::PDF);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $key = $this->text("SELECT f.storage_key FROM file f JOIN attachment a ON a.file_id = f.id WHERE a.entity_id = '$quote'");
        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);
        $erasureId = $this->stringAt($this->json(), 'id');
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM file WHERE storage_key = '$key'"), 'kept while the erasure may be undone');

        // A sign-in does not outlive twelve hours, so the use case is asked directly once the clock has moved.
        $this->moveClock('+24 hours');
        try {
            $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
            $owner = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('owner@twes.local')]) ?? self::fail('the owner vanished');
            try {
                static::getContainer()->get(UndoErasure::class)->handle($company, $owner->getId(), Uuid::fromString($erasureId));
                self::fail('the end is its time, not the purge passing');
            } catch (ErasureNoLongerPending $over) {
                self::assertSame(ErasureNoLongerPending::FINAL, $over->reason);
            }

            static::getContainer()->get(EndDueErasures::class)->handle();
            static::getContainer()->get(EndDueErasures::class)->handle();
        } finally {
            $this->clockBack();
        }

        self::assertSame('final', $this->text("SELECT state FROM data_erasure WHERE id = '$erasureId'"));
        self::assertSame(1, $this->rowsOf("SELECT COUNT(*) FROM audit_log WHERE action = 'data.erasure_final' AND entity_id = '$erasureId'"), 'ended once, on the record');
        self::assertSame(0, $this->rowsOf('SELECT COUNT(*) FROM data_erasure_row'));
        self::assertSame(0, $this->rowsOf("SELECT COUNT(*) FROM file WHERE storage_key = '$key'"));
        try {
            static::getContainer()->get(FileStorage::class)->read($key);
            self::fail('the stored bytes went with their record');
        } catch (StoredFileMissing) {
        }
        $this->getJson($this->path('data-erasures/pending'));
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    /**
     * A floor with a rack and a bin drawn on it, and a wall.
     *
     * @return array{string, string} the rack's and the bin's locations
     */
    private function drawAFloor(int $level): array
    {
        $floor = $this->floor('Rez-de-chaussée', $level);
        $this->getJson($this->path('stock-locations'));
        $site = $this->stringAt($this->jsonList()[0], 'id');
        $places = [];
        foreach (['R1', 'R2'] as $code) {
            $this->postJson($this->path('stock-locations'), ['establishmentId' => $this->establishmentId, 'parentId' => $site, 'kind' => 'rack', 'code' => $code, 'name' => $code]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $places[] = $location = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path("stock-floors/$floor/drawings"), ['locationId' => $location, 'x' => '1', 'y' => '1', 'width' => '1.2', 'depth' => '4', 'rotation' => 0, 'height' => '2']);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }
        $this->postJson($this->path("stock-floors/$floor/structures"), ['kind' => 'wall', 'name' => 'Mur nord', 'x' => '0', 'y' => '0', 'width' => '24', 'depth' => '0.2', 'rotation' => 0, 'height' => '3']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return [$places[0], $places[1]];
    }

    private function floor(string $name, int $level): string
    {
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => $name, 'level' => $level, 'widthMetres' => '24', 'depthMetres' => '15']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** The last draft a schedule made is a draft like the others: a link to it keeps nothing, and is put back with it. */
    public function testTheLastDraftAScheduleMadeGoesWithTheOthersAndIsNamedAgainByTheUndo(): void
    {
        $this->signedIn('owner@twes.local', 'owner');
        $model = $this->invoice();
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        static::getContainer()->get(ManageRecurringInvoices::class)->create($company, Uuid::fromString($model), new Schedule(ScheduleUnit::Month, 1, ScheduleAnchor::LastDay), self::dayAsDate($company, 'first day of next month'), null, null);
        $last = $this->invoice();
        $this->em()->getConnection()->executeStatement('UPDATE recurring_invoice SET last_invoice_id = ? WHERE company_id = ?', [$last, $this->companyId()]);
        $named = fn (): array => $this->texts("SELECT COALESCE(last_invoice_id::text, 'none') FROM recurring_invoice WHERE company_id = '{$this->companyId()}'");
        $this->stepUp(self::PASSWORD);

        $this->postJson($this->path('data-erasures'), ['parts' => ['drafts']]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $erasureId = $this->stringAt($this->json(), 'id');
        self::assertSame([$model], $this->texts("SELECT id::text FROM invoice WHERE company_id = '{$this->companyId()}'"), 'only the model stays');
        self::assertSame(['none'], $named());

        $this->postJson($this->path("data-erasures/$erasureId/undo"), null);
        self::assertResponseIsSuccessful();
        self::assertSame([$last], $named());
    }

    /**
     * Two drafts that go (an invoice and a delivery note), two that stay (a recurring invoice's model, and an invoice
     * marked issued here), a quote that goes and one an issued invoice names.
     *
     * @return array{string, string} the quote that goes and the one that stays
     */
    private function documents(): array
    {
        $this->invoice();
        $this->postJson($this->path('delivery-notes'), ['customerId' => $this->customerId, 'establishmentId' => null, 'deliveryDate' => null, 'deliveryAddressLine1' => null, 'deliveryAddressLine2' => null, 'deliveryPostalCode' => null, 'deliveryCity' => null, 'deliveryCountryCode' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $model = $this->invoice();
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        static::getContainer()->get(ManageRecurringInvoices::class)->create($company, Uuid::fromString($model), new Schedule(ScheduleUnit::Month, 1, ScheduleAnchor::Date, 1), self::dayAsDate($company, 'first day of next month'), null, null);

        $gone = $this->quote();
        $kept = $this->quote();
        // The quote kept is the one an issued invoice came from, made the way a person makes it.
        foreach (['send' => null, 'accept' => ['answeredOn' => null], 'invoice' => null] as $step => $body) {
            $this->postJson($this->path("quotes/$kept/$step"), $body);
            self::assertResponseIsSuccessful($step);
        }
        $this->postJson($this->path('invoices/'.$this->stringAt($this->json(), 'invoiceId').'/issue'), null);
        self::assertResponseIsSuccessful('issue');

        return [$gone, $kept];
    }

    private function invoice(): string
    {
        $this->postJson($this->path('invoices'), ['customerId' => $this->customerId, 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'documentTaxComponentIds' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '2', 'section' => 'Fournitures']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function quote(): string
    {
        $this->postJson($this->path('quotes'), ['customerId' => $this->customerId, 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '3']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @return list<string> another company's floor and quote, as rows */
    private function otherCompanysRows(): array
    {
        if (null === $this->otherCompanyId) {
            $company = $this->createCompany('Voisin');
            static::getContainer()->get(ProvisionCompany::class)->handle($company);
            $this->otherCompanyId = $company->getId()->toRfc4122();
            $establishment = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($company->getId())[0]->getId()->toRfc4122();
            $this->em()->getConnection()->executeStatement("INSERT INTO venue_area (id, company_id, establishment_id, name, level, image_opacity, created_at, updated_at, width_metres, depth_metres) VALUES (?, ?, ?, 'Dépôt voisin', 0, 100, ?, ?, 10, 10)", [Uuid::v7()->toRfc4122(), $this->otherCompanyId, $establishment, self::apiNow(), self::apiNow()]);
        }
        $other = $this->otherCompanyId;

        return $this->texts("SELECT to_jsonb(v)::text FROM venue_area v WHERE company_id = '$other' ORDER BY id");
    }

    /** @return list<string> the kinds the last answer names as changed by `$action`, for the tab that asked */
    private function kindsNamed(string $action): array
    {
        $named = json_decode($this->client->getResponse()->headers->get(LiveChangesAnswer::HEADER) ?? '[]', true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($named);
        $kinds = [];
        foreach ($named as $change) {
            self::assertIsArray($change);
            if ($action === ($change['action'] ?? null)) {
                self::assertIsString($change['kind']);
                $kinds[] = $change['kind'];
            }
        }

        return $kinds;
    }

    /** @return array<string, list<string>> every row of the company in the tables the parts reach, by table */
    private function snapshot(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = $this->texts("SELECT to_jsonb(t)::text FROM $table t WHERE company_id = '{$this->companyId()}' ORDER BY id");
        }

        return $rows;
    }

    private function signedIn(string $email, string $role): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        $this->createUser($email, self::PASSWORD, $company, ['*'], $role);
        $this->login($email, self::PASSWORD);
        self::assertResponseIsSuccessful();
    }

    private function companyId(): string
    {
        return $this->company->getId()->toRfc4122();
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->companyId().'/'.$resource;
    }

    private function rowsOf(string $sql): int
    {
        $value = $this->em()->getConnection()->fetchOne($sql);
        self::assertIsInt($value);

        return $value;
    }

    private function text(string $sql): string
    {
        $value = $this->em()->getConnection()->fetchOne($sql);
        self::assertIsString($value);

        return $value;
    }

    /** @return list<string> */
    private function texts(string $sql): array
    {
        return \array_map(static fn (mixed $value): string => \is_string($value) ? $value : self::fail('a text was expected'), $this->em()->getConnection()->fetchFirstColumn($sql));
    }
}
