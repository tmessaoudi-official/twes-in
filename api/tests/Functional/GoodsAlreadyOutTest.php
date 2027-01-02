<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Inventory\Application\IssuedInvoices;
use App\Module\Invoices\Domain\Event\InvoiceIssued;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261224054000;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Goods an invoice took out and nobody brought back are not taken out again by the invoice made in its place: its lines
 * are drafted « déjà sorties », which the person may take off, and stock ends right whether or not they come back later.
 */
final class GoodsAlreadyOutTest extends ApiTestCase
{
    private const array SELLER = [
        'invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'delivery_note.read', 'delivery_note.write', 'delivery_note.remove', 'delivery_note.validate',
        'quote.read', 'quote.write', 'stock.read', 'stock.write',
    ];
    private const array SENT_BACK = ['productId', 'description', 'quantity', 'unitId', 'unitPriceNet', 'taxComponentIds', 'lotCode', 'discountAmount', 'leftWithLineId', 'alreadyOut'];

    private Company $company;
    private Customer $customer;
    private string $productId;
    private string $unitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        $vat = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany('TVA19', $this->company->getId());
        self::assertNotNull($regime);
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        $now = self::heldNow();
        $this->customer = Customer::create($this->company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], $now);
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Tour CNC', null, ProductKind::Goods, '1250'), $unit, null, [$vat->getId()], $now);
        foreach ([$this->customer, $product, new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now)] as $each) {
            $this->em()->persist($each);
        }
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
        $this->unitId = $unit->getId()->toRfc4122();
        $this->createUser('sales@twes.local', 'password-1234', $this->company, self::SELLER, 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    public function testACopyOfAnInvoiceCreditedWithItsGoodsLeftOutTakesNothingOutAgain(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        self::assertSame('4', $this->onHand());
        $this->credited($first, [['6', false]]);
        self::assertSame('4', $this->onHand(), 'nothing came back');
        // Refusing a sale beyond the stock asks nothing of goods that are out already.
        $this->em()->persist(new Setting(SettingAddress::company($this->company()), 'stock.sale_without_stock', 'refuse', self::heldNow()));
        $this->em()->flush();
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'loss', 'productId' => $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => '4', 'reason' => 'broken', 'note' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame('0', $this->onHand());

        $copy = $this->duplicate($first);
        $line = $this->line($copy);
        self::assertSame([true, '6.000', ['invoiceId' => $first, 'number' => $this->numberOf($first)]], [$line['alreadyOut'], $line['alreadyOutQuantity'], $line['leftWithInvoice']]);
        $this->issued($copy);

        self::assertSame('0', $this->onHand(), 'the goods it bills left with the invoice before it');
        $line = $this->line($copy);
        self::assertSame([true, '6.000'], [$line['alreadyOut'], $line['alreadyOutQuantity']], 'an issued invoice keeps what it said');
        self::assertSame([], $this->json()['deliveries'] ?? null, 'nothing of it is left to deliver');
    }

    /** The question asked of a credit note of such an invoice: the goods came back, or they did not. */
    public function testACreditNoteOfGoodsAlreadyOutBringsThemBackOnceWhenTheyCameBack(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', false]]);
        $second = $this->issued($this->duplicate($first));

        // Credited without its goods, they stay out, and a copy of it finds them so in its turn.
        $this->credited($second, [['6', false]]);
        self::assertSame('4', $this->onHand());
        $third = $this->duplicate($second);
        self::assertSame([true, '6.000'], [$this->line($third)['alreadyOut'], $this->line($third)['alreadyOutQuantity']]);
        $this->issued($third);
        self::assertSame('4', $this->onHand());

        // Credited with its goods, they come back though it took none out itself: they left with the first.
        $credit = $this->credited($third, [['6', true]]);
        self::assertSame('10', $this->onHand());
        self::assertFalse($this->line($this->duplicate($third))['alreadyOut'], 'they are in stock: a new sale takes them out');

        // The first sale's stock move, made late, runs again the return that had found no sale.
        $issued = static::getContainer()->get(IssuedInvoices::class)->creditNotesOf($this->company->getId(), Uuid::fromString($first));
        self::assertContains($credit, \array_map(static fn (InvoiceIssued $each): string => $each->invoiceId->toRfc4122(), $issued));
    }

    public function testGoodsThatCameBackAreTakenOutByTheCopy(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', true]]);
        self::assertSame('10', $this->onHand());

        $copy = $this->duplicate($first);
        self::assertSame([false, null, null], [$this->line($copy)['alreadyOut'], $this->line($copy)['leftWithLineId'], $this->line($copy)['alreadyOutQuantity']]);
        $this->issued($copy);
        self::assertSame('4', $this->onHand());

        // An invoice still standing bills its goods: a copy of it is another sale.
        self::assertFalse($this->line($this->duplicate($copy))['alreadyOut']);
    }

    public function testOnlyWhatIsStillOutIsCountedAndTheRestLeaves(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['2', true], ['4', false]]);
        self::assertSame('6', $this->onHand());

        $copy = $this->duplicate($first);
        self::assertSame([true, '4.000'], [$this->line($copy)['alreadyOut'], $this->line($copy)['alreadyOutQuantity']]);
        $this->issued($copy);
        self::assertSame('4', $this->onHand(), 'the two that came back leave again');
        self::assertSame([['6', '2.000']], \array_map(static fn (array $each): array => ['6', $each['quantity']], $this->listOf($this->json(), 'deliveries')), 'and are what is left to deliver');

        // Everything it bills comes back: what it took out, and what the first had.
        $this->credited($copy, [['6', true]]);
        self::assertSame('10', $this->onHand());
    }

    /** Two copies of one credited invoice bill twice what left once: the second is a sale of its own. */
    public function testTheSamePiecesAreCountedOutOnceOnly(): void
    {
        $this->received('20');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', false]]);
        $one = $this->duplicate($first);
        $two = $this->duplicate($first);
        $this->issued($one);
        self::assertSame('14', $this->onHand());

        self::assertSame([true, '0.000'], [$this->line($two)['alreadyOut'], $this->line($two)['alreadyOutQuantity']], 'its draft says that none of it is out any more');
        $this->issued($two);
        self::assertSame('8', $this->onHand());
        self::assertFalse($this->line($this->duplicate($first))['alreadyOut']);
    }

    /** An invoice still standing bills its own sale: a copy of it is another, though some of its goods are still out. */
    public function testACopyOfAStandingInvoiceIsAnotherSale(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', false]]);
        $second = $this->duplicate($first);
        $this->revised($second, [[...$this->line($second), 'quantity' => '4']]);
        self::assertResponseIsSuccessful();
        $this->issued($second);

        $line = $this->line($this->duplicate($second));
        self::assertSame([false, null], [$line['alreadyOut'], $line['leftWithLineId']]);
        self::assertSame([true, '2.000'], [$this->line($this->duplicate($first))['alreadyOut'], $this->line($this->duplicate($first))['alreadyOutQuantity']], 'the two still out are found by a copy of the one credited');
    }

    public function testTheDraftMayTakeTheMarkOffAndPutItBackButNeverInventIt(): void
    {
        $this->received('20');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', false]]);
        $copy = $this->duplicate($first);
        $line = $this->line($copy);

        $this->revised($copy, [[...$line, 'alreadyOut' => false]]);
        self::assertResponseIsSuccessful();
        self::assertSame([false, '6.000'], [$this->line($copy)['alreadyOut'], $this->line($copy)['alreadyOutQuantity']], 'what may be counted out is still said');
        $this->revised($copy, [[...$line, 'alreadyOut' => true]]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->line($copy)['alreadyOut']);

        // Two lines of the same goods share what is out.
        $this->revised($copy, [[...$line, 'quantity' => '5'], [...$line, 'quantity' => '3']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['6.000', '1.000'], array_column($this->listOf($this->json(), 'lines'), 'alreadyOutQuantity'));

        $other = $this->product('ART-002');
        foreach ([
            'for another product' => [[...$line, 'productId' => $other], 'leftWithLineId', 'left_with_not_drafted'],
            'where the draft never named one' => [[...$line, 'leftWithLineId' => '0192c3a4-0000-7000-8000-000000000000'], 'leftWithLineId', 'left_with_not_drafted'],
            'where nothing says with what they left' => [[...$line, 'leftWithLineId' => null], 'alreadyOut', 'already_out_unknown'],
        ] as $case => [$sent, $field, $reason]) {
            $this->revised($copy, [$sent]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertSame($reason, $this->refusalOf('lines[0].'.$field)[0], $case);
        }

        // Taken off, the goods are another delivery: they leave with it.
        $this->revised($copy, [[...$line, 'alreadyOut' => false]]);
        self::assertResponseIsSuccessful();
        $this->issued($copy);
        self::assertSame('8', $this->onHand());
    }

    public function testAQuoteInvoicedAgainFindsItsGoodsAlreadyOut(): void
    {
        $this->received('10');
        $quote = $this->acceptedQuote();
        $first = $this->invoiced($quote);
        self::assertSame([false, false], array_column($this->lines($first), 'alreadyOut'));
        $this->issued($first);
        self::assertSame('4', $this->onHand());
        $this->postJson($this->path('invoices', $first).'/credit-notes', ['creditNoteReason' => 'Erreur de client']);
        $this->issued($this->stringAt($this->json(), 'id'));

        $again = $this->invoiced($quote);
        self::assertSame([true, false], array_column($this->lines($again), 'alreadyOut'), 'the goods, never the service');
        $this->issued($again);
        self::assertSame('4', $this->onHand());
    }

    /**
     * The invoice drafted again of a quote, or of an invoice credited, and then given up took nothing out: what left with
     * the invoice before it is out still, for the quote's next invoice, a note of it and a copy of the draft alike.
     */
    public function testADraftGivenUpLeavesTheGoodsBeforeItOut(): void
    {
        $this->received('40');
        $ways = [
            'invoiced again' => fn (string $quote): string => $this->invoiced($quote),
            'invoiced again, its goods taken off the draft' => function (string $quote): string {
                $this->revised($again = $this->invoiced($quote), [$this->lines($again)[1]]);
                self::assertResponseIsSuccessful();

                return $again;
            },
            'added to an open draft' => fn (string $quote): string => $this->addedTo($quote, $this->handwritten()),
        ];
        foreach ($ways as $way => $drafted) {
            $quote = $this->acceptedQuote();
            $first = $this->issued($this->invoiced($quote));
            $this->creditedUnreturned($first);
            $out = $this->onHand();
            $this->cancelled($drafted($quote));

            $this->getJson($quote);
            self::assertSame(['6.000', '0.000'], array_column($this->listOf($this->json(), 'lines'), 'alreadyOut'), $way);
            $this->postJson($quote.'/delivery-notes', []);
            self::assertResponseIsSuccessful($way);
            self::assertSame(['Pose'], array_column($this->listOf($this->json(), 'lines'), 'description'), $way);
            $this->postJson($this->path('delivery-notes', $this->stringAt($this->json(), 'id')).'/cancel', null);
            self::assertResponseIsSuccessful($way);

            $next = $this->invoiced($quote);
            self::assertSame([true, false], array_column($this->lines($next), 'alreadyOut'), $way);
            self::assertSame(['invoiceId' => $first, 'number' => $this->numberOf($first)], $this->line($next)['leftWithInvoice'], $way);
            $this->issued($next);
            self::assertSame($out, $this->onHand(), $way);
        }
    }

    /**
     * What the invoice in between no longer sells left with the one before it all the same: the quote's next invoice says
     * so of each of its goods, whichever its last invoice kept, as a note of it does.
     */
    public function testGoodsTakenOffTheInvoiceInBetweenAreStillOut(): void
    {
        $other = $this->product('FR-2');
        $this->received('40');
        $this->received('40', productId: $other);
        $keeping = fn (string $quote, int ...$kept): string => $this->keeping($this->invoiced($quote), ...$kept);
        $ways = [
            'a draft given up, one of the goods kept' => fn (string $quote): string => $this->cancelled($keeping($quote, 0, 2)),
            'an invoice of one of the goods, credited' => function (string $quote) use ($keeping): void {
                $this->creditedUnreturned($this->issued($keeping($quote, 0, 2)));
            },
            'an invoice of the service alone, credited' => function (string $quote) use ($keeping): void {
                $this->creditedUnreturned($this->issued($keeping($quote, 2)));
            },
        ];
        foreach ($ways as $way => $inBetween) {
            $quote = $this->acceptedQuote($other);
            $first = $this->issued($this->invoiced($quote));
            $this->creditedUnreturned($first);
            $out = [$this->onHand(), $this->onHand($other)];
            $inBetween($quote);

            $this->getJson($quote);
            self::assertSame(['6.000', '3.000', '0.000'], array_column($this->listOf($this->json(), 'lines'), 'alreadyOut'), $way);
            $next = $this->invoiced($quote);
            self::assertSame([true, true, false], array_column($this->lines($next), 'alreadyOut'), $way);
            self::assertSame(['invoiceId' => $first, 'number' => $this->numberOf($first)], $this->lines($next)[1]['leftWithInvoice'], $way);
            $this->issued($next);
            self::assertSame($out, [$this->onHand(), $this->onHand($other)], $way);
        }
    }

    /**
     * A quote's goods leave with an invoice drafted from it, or with one it was added to, whatever that one was drafted
     * from: the invoice in between may say nothing of them, and they are said out all the same.
     *
     * @param 'handwritten'|'quote'|'another quote'|'delivery note'|'copy' $origin
     */
    #[TestWith(['quote'])]
    #[TestWith(['handwritten'])]
    #[TestWith(['another quote'])]
    #[TestWith(['delivery note'])]
    #[TestWith(['copy'])]
    public function testAQuotesGoodsAreFoundOutWhateverInvoiceTheyLeftWith(string $origin): void
    {
        $this->received('200');
        $left = function (string $quote) use ($origin): string {
            if ('quote' === $origin) {
                return $this->invoiced($quote);
            }

            return $this->addedTo($quote, match ($origin) {
                'handwritten' => $this->handwritten(),
                'another quote' => $this->invoiced($this->acceptedQuote()),
                'delivery note' => $this->invoiceOfNote($this->deliveredNote()),
                'copy' => $this->duplicate($this->issued($this->draft('6'))),
            });
        };
        $service = fn (string $draft): string => $this->keeping($draft, \count($this->lines($draft)) - 1);
        $ways = [
            'a draft of the service alone, given up' => function (string $quote) use ($service): void {
                $this->cancelled($service($this->invoiced($quote)));
            },
            'added to another draft, its goods taken off, given up' => function (string $quote) use ($service): void {
                $this->cancelled($service($this->addedTo($quote, $this->handwritten())));
            },
            'an invoice of the service alone, credited' => function (string $quote) use ($service): void {
                $this->creditedUnreturned($this->issued($service($this->invoiced($quote))));
            },
            'a copy of it credited, then a draft of the service alone, given up' => function (string $quote, string $first) use ($service): void {
                $this->creditedUnreturned($this->issued($this->duplicate($first)));
                $this->cancelled($service($this->invoiced($quote)));
            },
            'a draft given up, then erased' => function (string $quote): void {
                $this->cancelled($this->invoiced($quote));
                // What erasing the drafts leaves of the link: the quote names no invoice.
                $this->em()->getConnection()->executeStatement('UPDATE quote SET invoice_id = NULL WHERE id = ?', [basename($quote)]);
                $this->em()->clear();
            },
        ];
        foreach ($ways as $way => $inBetween) {
            $quote = $this->acceptedQuote();
            $first = $this->issued($left($quote));
            $this->creditedUnreturned($first);
            $out = $this->onHand();
            $inBetween($quote, $first);

            $this->getJson($quote);
            self::assertSame(['6.000', '0.000'], array_column($this->listOf($this->json(), 'lines'), 'alreadyOut'), $way);
            $next = $this->invoiced($quote);
            self::assertSame([true, false], array_column($this->lines($next), 'alreadyOut'), $way);
            self::assertSame(['invoiceId' => $first, 'number' => $this->numberOf($first)], $this->line($next)['leftWithInvoice'], $way);
            $this->issued($next);
            self::assertSame($out, $this->onHand(), $way);
        }
    }

    /** A quote added to an invoice and invoiced again before quotes kept their invoices is given back the one it lost. */
    public function testAQuoteInvoicedAgainBeforeFindsTheInvoicesItsJournalNames(): void
    {
        $this->received('20');
        $quote = $this->acceptedQuote();
        $first = $this->issued($this->addedTo($quote, $this->handwritten()));
        $this->creditedUnreturned($first);
        $second = $this->cancelled($this->invoiced($quote));
        $third = $this->invoiced($quote);
        $once = $this->acceptedQuote();
        $this->invoiced($once);
        $connection = $this->em()->getConnection();
        $earlier = static fn (): array => $connection->fetchAllKeyValue('SELECT id::text, earlier_invoice_ids::text FROM quote ORDER BY id');
        $kept = $earlier();
        self::assertEqualsCanonicalizing([basename($quote) => json_encode([$first, $second], \JSON_THROW_ON_ERROR), basename($once) => '[]'], \array_map(static fn (mixed $ids): string => str_replace(' ', '', Rows::text($ids)), $kept));
        self::assertSame($third, $connection->fetchOne('SELECT invoice_id::text FROM quote WHERE id = ?', [basename($quote)]));
        $connection->executeStatement("UPDATE quote SET earlier_invoice_ids = '[]'");

        // Doctrine loads migrations from their directory, not the autoloader.
        require_once \dirname(__DIR__, 2).'/migrations/Version20261224054000.php';
        $migration = new Version20261224054000($connection, new NullLogger());
        $migration->up(new Schema());
        // The column is there already.
        foreach (\array_slice($migration->getSql(), 1) as $query) {
            $connection->executeStatement($query->getStatement());
        }

        self::assertSame($kept, $earlier());
    }

    /** Drafts given up one after the other handed nothing over: the goods leave with the invoice that is issued at last. */
    public function testDraftsGivenUpHandNothingOver(): void
    {
        $this->received('10');
        $quote = $this->acceptedQuote();
        foreach ([$this->invoiced(...), fn (string $quote): string => $this->addedTo($quote, $this->handwritten()), $this->invoiced(...)] as $drafted) {
            $this->cancelled($drafted($quote));
        }

        $this->getJson($quote);
        self::assertSame(['0.000', '0.000'], array_column($this->listOf($this->json(), 'lines'), 'alreadyOut'));
        $next = $this->invoiced($quote);
        self::assertSame([false, false], array_column($this->lines($next), 'alreadyOut'));
        $this->issued($next);
        self::assertSame('4', $this->onHand());
    }

    /** What a note of the quote handed over is the note's, whatever became of its invoice: nothing is left to hand over. */
    public function testAQuotesGoodsHandedOverByANoteAreTheNotesOnceItsInvoiceIsCredited(): void
    {
        $this->received('10');
        $quote = $this->acceptedQuote();
        $this->postJson($quote.'/delivery-notes', []);
        self::assertResponseIsSuccessful();
        $note = $this->validated($this->stringAt($this->json(), 'id'));
        $this->creditedUnreturned($this->issued($this->invoiceOfNote($note)));

        $this->getJson($quote.'/left');
        self::assertSame(['0.000', '0.000'], array_column($this->listOf($this->json(), 'lines'), 'left'));
        $this->postJson($quote.'/invoice', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->issued($this->invoiceOfNote($note));
        self::assertSame('4', $this->onHand());
    }

    public function testACopyOfADraftGivenUpFindsTheGoodsBeforeItOut(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        $this->creditedUnreturned($first);
        $givenUp = $this->cancelled($this->duplicate($first));

        $copy = $this->duplicate($givenUp);
        self::assertTrue($this->line($copy)['alreadyOut']);
        $this->issued($copy);
        self::assertSame('4', $this->onHand());
        self::assertFalse($this->line($this->duplicate($givenUp))['alreadyOut'], 'the copy issued bills them: another is another sale');
    }

    /** A draft invoice of a delivery note given up leaves the note to bill: its copy bills it, and takes nothing out. */
    public function testACopyOfTheDraftOfANoteGivenUpBillsThatNote(): void
    {
        $this->received('10');
        $note = $this->deliveredNote();
        $givenUp = $this->cancelled($this->invoiceOfNote($note));

        $copy = $this->duplicate($givenUp);
        self::assertSame($this->line($givenUp)['sourceDeliveryNoteLineId'], $this->line($copy)['sourceDeliveryNoteLineId']);
        $this->issued($copy);
        self::assertSame('4', $this->onHand());
        $this->getJson($this->path('delivery-notes', $note));
        self::assertSame('invoiced', $this->json()['status']);
    }

    /** Goods a delivery note handed over stay out as those an invoice took out itself do: the copy bills them from their note. */
    public function testGoodsADeliveryNoteHandedOverAreFoundOutToo(): void
    {
        $this->received('10');
        $first = $this->issued($this->invoiceOfNote($this->deliveredNote()));
        $this->credited($first, [['6', false]]);
        self::assertSame('4', $this->onHand());

        $copy = $this->duplicate($first);
        self::assertSame($this->line($first)['sourceDeliveryNoteLineId'], $this->line($copy)['sourceDeliveryNoteLineId']);
        $this->issued($copy);
        self::assertSame('4', $this->onHand());
        $this->credited($copy, [['6', true]]);
        self::assertSame('10', $this->onHand());
    }

    /** A quote whose invoice was credited is open again, but a note of it hands over only what is not out already. */
    public function testAQuoteWhoseGoodsWentWithACreditedInvoiceHandsThemOverNoSecondTime(): void
    {
        $this->received('20');
        $quote = $this->acceptedQuote();
        $first = $this->issued($this->invoiced($quote));
        $this->creditedUnreturned($first);
        self::assertSame('14', $this->onHand());

        $this->getJson($quote);
        self::assertSame(['6.000', '0.000'], array_column($this->listOf($this->json(), 'lines'), 'alreadyOut'));
        $this->postJson($quote.'/delivery-notes', []);
        self::assertResponseIsSuccessful();
        self::assertSame([['Pose', '1.000']], \array_map(static fn (array $line): array => [$line['description'], $line['quantity']], $this->listOf($this->json(), 'lines')), 'the service is left, the goods are not');
        $this->validated($this->stringAt($this->json(), 'id'));
        self::assertSame('14', $this->onHand());

        // Its goods alone: nothing is left, and it is said why.
        $this->getJson($quote.'/left');
        self::assertSame([['6.000', '0.000'], ['0.000', '0.000']], \array_map(static fn (array $line): array => [$line['alreadyOut'], $line['left']], $this->listOf($this->json(), 'lines')));
        $this->postJson($quote.'/delivery-notes', []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('quote_goods_already_out', $this->refusalOf('')[0]);

        // The paper of what left is drawn from the invoice it left with, and moves nothing.
        $this->postJson($this->path('invoices', $first).'/deliveries', []);
        self::assertResponseIsSuccessful();
        $this->validated($this->stringAt($this->json(), 'id'));
        self::assertSame('14', $this->onHand());
    }

    /** What came back is in stock again: a note of the quote takes that out, and no more. */
    public function testANoteOfAQuoteTakesOutOnlyWhatCameBackSinceItsInvoiceWasCredited(): void
    {
        $this->received('20');
        $quote = $this->acceptedQuote();
        $first = $this->issued($this->invoiced($quote));
        $this->postJson($this->path('invoices', $first).'/credit-notes', ['creditNoteReason' => 'Erreur']);
        $credit = $this->stringAt($this->json(), 'id');
        $lines = $this->lines($credit);
        $this->sendJson('PUT', $this->path('invoices', $credit), ['version' => $this->storedVersion('invoice', $credit), ...$this->invoice([
            [...self::kept($lines[0]), 'quantity' => '2', 'returned' => true],
            [...self::kept($lines[0]), 'quantity' => '4', 'returned' => false],
            self::kept($lines[1]),
        ])]);
        self::assertResponseIsSuccessful();
        $this->issued($credit);
        self::assertSame('16', $this->onHand());

        $this->postJson($quote.'/delivery-notes', []);
        self::assertResponseIsSuccessful();
        self::assertSame(['2.000', '1.000'], array_column($this->listOf($this->json(), 'lines'), 'quantity'));
        $this->validated($this->stringAt($this->json(), 'id'));
        self::assertSame('14', $this->onHand());
    }

    /** The copy made in place of a quote's credited invoice bills its goods: a note of the quote does not hand them over again. */
    public function testANoteOfAQuoteCountsWhatACopyOfItsInvoiceBillsAsGone(): void
    {
        $this->received('20');
        $quote = $this->acceptedQuote();
        $first = $this->issued($this->invoiced($quote));
        $this->creditedUnreturned($first);
        $this->postJson($quote.'/delivery-notes', []);
        self::assertResponseIsSuccessful();

        $this->issued($this->duplicate($first));
        self::assertSame('14', $this->onHand());
        $this->getJson($quote);
        self::assertSame('6.000', $this->listOf($this->json(), 'lines')[0]['alreadyOut']);
    }

    /** A copy of the credited invoice of a delivery note bills that note again, so nobody is offered to bill it twice. */
    public function testACopyOfTheCreditedInvoiceOfANoteBillsThatNoteAgain(): void
    {
        $this->received('10');
        $note = $this->deliveredNote();
        $first = $this->issued($this->invoiceOfNote($note));
        $this->creditedUnreturned($first);

        $copy = $this->duplicate($first);
        self::assertSame($this->line($first)['sourceDeliveryNoteLineId'], $this->line($copy)['sourceDeliveryNoteLineId']);
        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('notes_on_draft_invoice', $this->refusalOf('')[0]);
        $this->issued($copy);
        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$note]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->getJson($this->path('delivery-notes', $note));
        self::assertSame('invoiced', $this->json()['status']);
        self::assertSame('4', $this->onHand());
    }

    /** In the other order, the note invoiced again leaves the copy nothing of it: the copy is another sale, whose goods leave. */
    public function testACopyMadeOnceTheNoteIsInvoicedAgainIsAnotherSale(): void
    {
        $this->received('20');
        $note = $this->deliveredNote();
        $first = $this->issued($this->invoiceOfNote($note));
        $this->creditedUnreturned($first);
        $this->issued($this->invoiceOfNote($note));
        self::assertSame('14', $this->onHand());

        $copy = $this->duplicate($first);
        self::assertSame([null, false], [$this->line($copy)['sourceDeliveryNoteLineId'], $this->line($copy)['alreadyOut']]);
        $this->issued($copy);
        self::assertSame('8', $this->onHand());
    }

    /** What came back of a note's goods is billed apart from what the note still leaves, its discount shared between them. */
    public function testACopyBillsApartWhatCameBackOfANote(): void
    {
        $this->received('10');
        $first = $this->invoiceOfNote($this->deliveredNote());
        $this->sendJson('PUT', $this->path('invoices', $first), ['version' => $this->storedVersion('invoice', $first), ...$this->invoice([[...self::kept($this->line($first)), 'discountAmount' => '100']])]);
        self::assertResponseIsSuccessful();
        $this->issued($first);
        $this->credited($first, [['2', true], ['4', false]]);
        self::assertSame('6', $this->onHand());

        $lines = $this->lines($copy = $this->duplicate($first));
        $source = $this->line($first)['sourceDeliveryNoteLineId'];
        self::assertSame([['4.000', $source, '66.667'], ['2.000', null, '33.333']], \array_map(static fn (array $line): array => [$line['quantity'], $line['sourceDeliveryNoteLineId'], $line['discountAmount']], $lines));
        $this->issued($copy);
        self::assertSame('4', $this->onHand(), 'the two that came back leave again');
    }

    /** A note of the pieces that leave with an invoice takes their share of its discount, not that of those out before. */
    public function testANoteOfWhatIsNotOutYetTakesItsShareOfTheDiscountInAmount(): void
    {
        $this->received('40');
        foreach (['on its line' => ['20', null], 'on the whole' => [null, '20']] as $where => [$onLine, $onWhole]) {
            $first = $this->issued($this->draft('4'));
            $this->credited($first, [['4', false]]);
            $copy = $this->duplicate($first);
            $line = [...self::kept($this->line($copy)), 'quantity' => '10', 'unitPriceNet' => '10', 'discountAmount' => $onLine];
            $this->sendJson('PUT', $this->path('invoices', $copy), [...$this->invoice([$line]), 'version' => $this->storedVersion('invoice', $copy), 'discountAmount' => $onWhole]);
            self::assertResponseIsSuccessful($where);
            $this->issued($copy);

            $this->postJson($this->path('invoices', $copy).'/deliveries', []);
            self::assertResponseIsSuccessful($where);
            $note = $this->json();
            $read = $this->listOf($note, 'lines')[0];
            self::assertSame(['6.000', '12.000', '48.000'], [$read['quantity'], $read['discountAmount'], $note['subtotalNet']], '6 of the 10 pieces, so 12 of the 20 taken off, '.$where);
        }
    }

    /**
     * Goods credited with an invoice that found them out were not sold: a cost entered late books none of it to sales,
     * whether that invoice took some of them out itself or none.
     */
    #[TestWith(['10'])]
    #[TestWith(['4'])]
    public function testALateCostBooksNothingToSalesForGoodsAlreadyOutThatCameBack(string $before): void
    {
        $this->createUser('stock@twes.local', 'password-1234', $this->company(), [...self::SELLER, 'product.cost.read'], 'stock');
        $this->login('stock@twes.local', 'password-1234');
        $this->em()->getConnection()->executeStatement('UPDATE product SET cost_price = 5 WHERE id = ?', [$this->productId]);
        $this->received('10');
        $receipt = $this->stringAt($this->json(), 'id');
        // Received by someone who could not read costs.
        $this->em()->getConnection()->executeStatement('UPDATE stock_movement SET cost_to_complete = true WHERE id = ?', [$receipt]);
        $first = $this->issued($this->draft($before));
        $this->credited($first, [[$before, false]]);
        $again = $this->duplicate($first);
        $this->revised($again, [[...$this->line($again), 'quantity' => '10']]);
        self::assertResponseIsSuccessful();
        $this->credited($this->issued($again), [['10', true]]);
        self::assertSame('10', $this->onHand());

        $this->postJson($this->path('stock-movements', $receipt).'/cost', ['unitCost' => '8']);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->em()->getConnection()->fetchFirstColumn("SELECT revaluation FROM stock_movement WHERE source_type = 'cost_correction'"));
        self::assertSame('80.0000', $this->em()->getConnection()->fetchOne('SELECT round(sum(quantity * unit_cost + COALESCE(revaluation, 0)), 4)::text FROM stock_movement WHERE product_id = ?', [$this->productId]));
    }

    /** A piece already out is not asked its number again, and the one that left is the one that comes back. */
    public function testASerialAlreadyOutIsNotAskedAgainAndComesBackUnderItsNumber(): void
    {
        $product = $this->em()->find(Product::class, $this->productId);
        self::assertNotNull($product);
        $product->track(ProductTracking::Serial, self::heldNow());
        $this->em()->flush();
        $this->received('1', 'SN-1');
        $first = $this->issued($this->draft('1', 'SN-1'));
        self::assertSame('0', $this->onHand());
        $this->credited($first, [['1', false]]);

        $copy = $this->duplicate($first);
        self::assertSame([true, null], [$this->line($copy)['alreadyOut'], $this->line($copy)['lotCode']]);
        $this->issued($copy);
        self::assertSame('0', $this->onHand());
        $this->credited($copy, [['1', true]]);
        self::assertSame(['SN-1' => '1'], $this->em()->getConnection()->fetchAllKeyValue('SELECT l.code, SUM(m.quantity)::numeric(14, 0)::text FROM stock_movement m JOIN stock_lot l ON l.id = m.lot_id WHERE m.product_id = ? GROUP BY l.code', [$this->productId]));
    }

    private function company(): Company
    {
        return $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('The company is stored.');
    }

    private function product(string $reference): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $product = Product::create($this->company(), $reference, new ProductDetails('Fraiseuse', null, ProductKind::Goods, '900'), $unit, null, [], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();

        return $product->getId()->toRfc4122();
    }

    private function received(string $quantity, ?string $lot = null, ?string $productId = null): void
    {
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $productId ?? $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => $quantity, ...(null === $lot ? [] : ['lotCode' => $lot])]);
        self::assertResponseIsSuccessful();
    }

    private function draft(string $quantity, ?string $lot = null): string
    {
        $this->postJson($this->path('invoices'), $this->invoice([['productId' => $this->productId, 'quantity' => $quantity, 'lotCode' => $lot]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @param list<array<string, mixed>> $lines */
    private function revised(string $id, array $lines): void
    {
        $this->sendJson('PUT', $this->path('invoices', $id), ['version' => $this->storedVersion('invoice', $id), ...$this->invoice(\array_map(static fn (array $line): array => array_intersect_key($line, array_flip(self::SENT_BACK)), $lines))]);
    }

    /** An open draft of a service, drafted from nothing. */
    private function handwritten(): string
    {
        $this->postJson($this->path('invoices'), $this->invoice([['description' => 'Port', 'quantity' => '1', 'unitId' => $this->unitId, 'unitPriceNet' => '10', 'taxComponentIds' => []]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** The draft, the quote's lines added after its own. */
    private function addedTo(string $quote, string $draft): string
    {
        $this->postJson($quote.'/invoices/'.$draft, null);
        self::assertResponseIsSuccessful();

        return $draft;
    }

    /** The draft, only these of its lines kept. */
    private function keeping(string $id, int ...$kept): string
    {
        $lines = $this->lines($id);
        $this->revised($id, \array_map(static fn (int $index): array => $lines[$index], array_values($kept)));
        self::assertResponseIsSuccessful();

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return array<string, mixed>
     */
    private function invoice(array $lines): array
    {
        return ['customerId' => $this->customer->getId()->toRfc4122(), 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'documentTaxComponentIds' => [], 'lines' => $lines];
    }

    private function issued(string $id): string
    {
        $this->postJson($this->path('invoices', $id).'/issue', null);
        self::assertResponseIsSuccessful();

        return $id;
    }

    private function cancelled(string $id): string
    {
        $this->postJson($this->path('invoices', $id).'/cancel', null);
        self::assertResponseIsSuccessful();

        return $id;
    }

    private function duplicate(string $id): string
    {
        $this->postJson($this->path('invoices', $id).'/duplicate', null);
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->json(), 'id');
    }

    /** One issued credit note of the whole invoice, none of whose goods came back. */
    private function creditedUnreturned(string $invoiceId): void
    {
        $this->postJson($this->path('invoices', $invoiceId).'/credit-notes', ['creditNoteReason' => 'Erreur de client']);
        self::assertResponseIsSuccessful();
        $this->issued($this->stringAt($this->json(), 'id'));
    }

    /** A validated delivery note of six pieces. */
    private function deliveredNote(): string
    {
        $this->postJson($this->path('delivery-notes'), ['customerId' => $this->customer->getId()->toRfc4122(), 'establishmentId' => null, 'deliveryDate' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '6']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->validated($this->stringAt($this->json(), 'id'));
    }

    private function validated(string $noteId): string
    {
        $this->postJson($this->path('delivery-notes', $noteId).'/validate', null);
        self::assertResponseIsSuccessful();

        return $noteId;
    }

    private function invoiceOfNote(string $noteId): string
    {
        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$noteId]]);
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return array<string, mixed> what of a line read is sent back
     */
    private static function kept(array $line): array
    {
        return array_intersect_key($line, array_flip([...self::SENT_BACK, 'sourceDeliveryNoteLineId', 'creditedLineId']));
    }

    /** The path of an accepted quote of six pieces, three of another product if one is named, and a service. */
    private function acceptedQuote(?string $otherProductId = null): string
    {
        $this->postJson($this->path('quotes'), ['customerId' => $this->customer->getId()->toRfc4122(), 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => [
            ['productId' => $this->productId, 'quantity' => '6'],
            ...(null === $otherProductId ? [] : [['productId' => $otherProductId, 'quantity' => '3']]),
            ['description' => 'Pose', 'quantity' => '1', 'unitId' => $this->unitId, 'unitPriceNet' => '40', 'taxComponentIds' => []],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $quote = $this->path('quotes', $this->stringAt($this->json(), 'id'));
        $this->postJson($quote.'/send', null);
        $this->postJson($quote.'/accept', ['answeredOn' => null]);
        self::assertResponseIsSuccessful();

        return $quote;
    }

    private function invoiced(string $quote): string
    {
        $this->postJson($quote.'/invoice', null);
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->json(), 'invoiceId');
    }

    /**
     * One issued credit note for each part of the invoice's line, saying whether it came back; the last one's id.
     *
     * @param non-empty-list<array{string, bool}> $parts
     */
    private function credited(string $invoiceId, array $parts): string
    {
        $line = $this->line($invoiceId);
        foreach ($parts as [$quantity, $returned]) {
            $this->postJson($this->path('invoices', $invoiceId).'/credit-notes', ['creditNoteReason' => 'Erreur']);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $id = $this->stringAt($this->json(), 'id');
            $this->sendJson('PUT', $this->path('invoices', $id), ['version' => $this->storedVersion('invoice', $id), ...$this->invoice([['productId' => $this->productId, 'quantity' => $quantity, 'returned' => $returned, 'creditedLineId' => $line['id']]])]);
            self::assertResponseIsSuccessful();
            $this->issued($id);
        }

        return $id;
    }

    /** @return array<string, mixed> its first line */
    private function line(string $invoiceId): array
    {
        return $this->lines($invoiceId)[0];
    }

    /** @return list<array<string, mixed>> */
    private function lines(string $invoiceId): array
    {
        $this->getJson($this->path('invoices', $invoiceId));
        self::assertResponseIsSuccessful();

        return $this->listOf($this->json(), 'lines');
    }

    private function numberOf(string $invoiceId): mixed
    {
        return $this->em()->getConnection()->fetchOne('SELECT number FROM invoice WHERE id = ?', [$invoiceId]);
    }

    private function onHand(?string $productId = null): string
    {
        $sum = $this->em()->getConnection()->fetchOne('SELECT COALESCE(SUM(quantity), 0)::numeric(14, 0)::text FROM stock_movement WHERE product_id = ?', [$productId ?? $this->productId]);
        self::assertIsString($sum);

        return $sum;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array<string, mixed>>
     */
    private function listOf(array $body, string $key): array
    {
        $list = [];
        foreach ($this->arrayAt($body, $key) as $item) {
            self::assertIsArray($item);
            $row = [];
            foreach ($item as $name => $value) {
                $row[(string) $name] = $value;
            }
            $list[] = $row;
        }

        return $list;
    }

    private function path(string $resource, ?string $id = null): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource.(null === $id ? '' : '/'.$id);
    }
}
