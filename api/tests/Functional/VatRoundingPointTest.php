<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Application\Rounding\VatRoundingPointAllowed;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where VAT is rounded is a company's choice (accountant packet Q16): once per rate on the lines' summed base, as the
 * Tunisian and French presets do, or line by line. Four lines of 0.013 at 19 % tell them apart by two millimes, more
 * than a completing credit note's one-millime remainder absorbs (pricing vector vat-rounding-order-diverges, doubled).
 * A document keeps the point it was issued, sent or validated under, so changing the setting moves only what is
 * drafted after, and a credit note gives back its invoice's VAT exactly. A draft given up keeps the one it was read under.
 */
final class VatRoundingPointTest extends ApiTestCase
{
    private const string KEY = 'document.vat_rounding_point';

    private Company $company;
    private string $customerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();
        $this->customerId = $customer->getId()->toRfc4122();
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], 'owner');
        $this->login('owner@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    public function testTheCompanyStartsFromItsPresetsPointAndMayChooseTheOther(): void
    {
        $this->getJson($this->companyPath().'/settings?chain=parties');
        self::assertResponseIsSuccessful();
        $row = array_values(array_filter($this->jsonList(), static fn (array $row): bool => self::KEY === $row['key']))[0] ?? null;
        self::assertNotNull($row, 'the setting is offered with the parties');
        self::assertSame(['per_rate_group', 'per_rate_group', ['per_rate_group', 'per_line']], [$row['value'], $row['default'], $row['choices']]);

        self::assertSame('0.010', $this->stringAt($this->draftQuote(), 'totalTax'), 'once per rate: 19 % of 0.052');
        $this->companyChooses($this->company, self::KEY, 'per_line');
        self::assertSame('0.008', $this->stringAt($this->draftQuote(), 'totalTax'), 'line by line: four times 0.002');
    }

    /**
     * Made under « line by line », then the company goes back to its preset's point: what was sent, validated or issued
     * keeps the point it was made under, which a document holding none would not, as it reads « once per rate ».
     */
    public function testAnIssuedSentOrValidatedDocumentKeepsThePointItWasMadeUnder(): void
    {
        $this->companyChooses($this->company, self::KEY, 'per_line');
        $quote = $this->stringAt($this->draftQuote(), 'id');
        $this->postJson($this->companyPath().'/quotes/'.$quote.'/send', null);
        self::assertResponseIsSuccessful();
        $note = $this->draftNote();
        $this->postJson($this->companyPath().'/delivery-notes/'.$note.'/validate', null);
        self::assertResponseIsSuccessful();
        $invoice = $this->issuedInvoice();
        $creditNoteDraftedBefore = $this->draftCreditNote($invoice);

        $this->companyChooses($this->company, self::KEY, 'per_rate_group');

        self::assertSame('0.010', $this->stringAt($this->draftQuote(), 'totalTax'), 'what is drafted now follows the new choice');
        self::assertSame(
            ['0.008', '0.008', '0.008'],
            [$this->totalTax('quotes', $quote), $this->totalTax('delivery-notes', $note), $this->totalTax('invoices', $invoice)],
            'what was sent, validated or issued under one point reads as it was made',
        );
        foreach ([$creditNoteDraftedBefore, $this->draftCreditNote($invoice)] as $creditNote) {
            self::assertSame('-0.008', $this->totalTax('invoices', $creditNote), 'a credit note gives back the VAT its invoice charged');
        }
        $this->postJson($this->companyPath().'/invoices/'.$creditNoteDraftedBefore.'/issue', []);
        self::assertResponseIsSuccessful();
        self::assertSame('-0.008', $this->totalTax('invoices', $creditNoteDraftedBefore));
    }

    /** Three lines of two pieces returned by halves: each half rounds three times, three millimes more than was charged. */
    public function testCreditNotesByHalvesGiveBackTheVatRoundedLineByLine(): void
    {
        $this->companyChooses($this->company, self::KEY, 'per_line');
        $line = [...$this->lines()[0], 'quantity' => '2', 'unitPriceNet' => '12.450'];
        $invoice = $this->draftInvoice([$line, $line, $line]);
        $credited = array_column($this->arrayAt($this->json(), 'lines'), 'id');
        $this->postJson($this->companyPath().'/invoices/'.$invoice.'/issue', []);
        self::assertSame(['14.193', '88.893'], [$this->json()['totalTax'], $this->json()['amountDue']]);

        foreach (['-7.098', '-7.095'] as $tax) {
            $creditNote = $this->draftCreditNote($invoice);
            $this->sendJson('PUT', $this->companyPath().'/invoices/'.$creditNote, $this->invoiceBody(\array_map(static fn (mixed $id): array => [...$line, 'quantity' => '1', 'creditedLineId' => $id], $credited)) + ['version' => $this->storedVersion('invoice', $creditNote)]);
            self::assertResponseIsSuccessful();
            $this->postJson($this->companyPath().'/invoices/'.$creditNote.'/issue', []);
            self::assertResponseIsSuccessful('the credit note fits what is left');
            self::assertSame($tax, $this->json()['totalTax']);
        }
        $this->getJson($this->companyPath().'/invoices/'.$invoice);
        self::assertSame(['paid', '0.000'], [$this->json()['status'], $this->json()['amountDue']]);
    }

    /** Cancelling a draft edits nothing on it: it goes on reading what it came to, whatever the company chooses since. */
    public function testADraftGivenUpKeepsWhatItCameTo(): void
    {
        $issuedPerRate = $this->issuedInvoice();
        $this->companyChooses($this->company, self::KEY, 'per_line');
        $drafts = [
            ['quotes', $this->stringAt($this->draftQuote(), 'id'), '0.008'],
            ['delivery-notes', $this->draftNote(), '0.008'],
            ['invoices', $this->draftInvoice(), '0.008'],
            ['invoices', $this->draftCreditNote($issuedPerRate), '-0.010'],
        ];
        foreach ($drafts as [$documents, $id, $vat]) {
            self::assertSame($vat, $this->totalTax($documents, $id), $documents);
            $this->postJson($this->companyPath().'/'.$documents.'/'.$id.'/cancel', null);
            self::assertResponseIsSuccessful();
        }

        $read = fn (): array => \array_map(fn (array $draft): string => $this->totalTax($draft[0], $draft[1]), $drafts);
        self::assertSame(array_column($drafts, 2), $read());
        $this->companyChooses($this->company, self::KEY, 'per_rate_group');
        self::assertSame(array_column($drafts, 2), $read(), 'a choice made since moves only what is still drafted');
    }

    public function testACountryWhoseInvoicesFollowEn16931AllowsOnlyOncePerRate(): void
    {
        $lyon = new Company('Lyon', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($lyon);
        $this->em()->flush();
        $this->createUser('owner@lyon.local', 'password-1234', $lyon, ['*'], 'owner');
        $this->login('owner@lyon.local', 'password-1234');
        self::assertResponseIsSuccessful();

        $this->sendJson('PUT', '/api/companies/'.$lyon->getId()->toRfc4122().'/settings/'.self::KEY, ['level' => 'company', 'value' => 'per_line']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => self::KEY, 'reason' => VatRoundingPointAllowed::NOT_IN_PRESET, 'params' => []]], $this->refusals());
        $this->sendJson('PUT', '/api/companies/'.$lyon->getId()->toRfc4122().'/settings/'.self::KEY, ['level' => 'company', 'value' => 'per_rate_group']);
        self::assertResponseIsSuccessful();
    }

    /** @return array<string, mixed> */
    private function draftQuote(): array
    {
        $this->postJson($this->companyPath().'/quotes', [
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'lines' => $this->lines(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->json();
    }

    private function draftNote(): string
    {
        $this->postJson($this->companyPath().'/delivery-notes', [
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'deliveryDate' => null,
            'deliveryAddressLine1' => null,
            'deliveryAddressLine2' => null,
            'deliveryPostalCode' => null,
            'deliveryCity' => null,
            'deliveryCountryCode' => null,
            'customerReference' => null,
            'remarksPrinted' => null,
            'notesInternal' => null,
            'lines' => $this->lines(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function issuedInvoice(): string
    {
        $id = $this->draftInvoice();
        $this->postJson($this->companyPath().'/invoices/'.$id.'/issue', []);
        self::assertResponseIsSuccessful();

        return $id;
    }

    /** @param list<array<string, mixed>>|null $lines */
    private function draftInvoice(?array $lines = null): string
    {
        $this->postJson($this->companyPath().'/invoices', $this->invoiceBody($lines ?? $this->lines()));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return array<string, mixed>
     */
    private function invoiceBody(array $lines): array
    {
        return [
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'supplyDate' => null,
            'paymentTermsDays' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'documentTaxComponentIds' => [],
            'lines' => $lines,
        ];
    }

    private function draftCreditNote(string $invoice): string
    {
        $this->postJson($this->companyPath().'/invoices/'.$invoice.'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function totalTax(string $documents, string $id): string
    {
        $this->getJson($this->companyPath().'/'.$documents.'/'.$id);
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->json(), 'totalTax');
    }

    /** @return list<array<string, mixed>> four lines of 0.013 at 19 %, where the two points part by two millimes */
    private function lines(): array
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        $vat = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany('TVA19', $this->company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        $line = ['description' => 'Vis', 'quantity' => '1', 'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => '0.013', 'taxComponentIds' => [$vat->getId()->toRfc4122()]];

        return [$line, $line, $line, $line];
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
