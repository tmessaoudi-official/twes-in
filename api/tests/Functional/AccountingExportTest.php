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
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;

/**
 * The accountant's files (« Export comptable »): for a period, the sales journal (each issued invoice and credit note,
 * one row per tax it carries, a credit note's amounts negative so a column sums to the period), the payments journal,
 * the purchases journal (the expenses entered in the books) and the VAT summary by tax and rate. Drafts are never in
 * them. A period is two days, both required.
 */
final class AccountingExportTest extends ApiTestCase
{
    private Company $company;
    private string $customerId;
    private string $vendorId;
    private string $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->customerId = $this->customer()->getId()->toRfc4122();
        $vendor = Vendor::create($this->company, 'FRN-0001', new VendorProfile('Sotumag', paymentTermsDays: 30), self::heldNow());
        $this->em()->persist($vendor);
        $this->em()->flush();
        $this->vendorId = $vendor->getId()->toRfc4122();
        $this->createUser('owner@twes.local', 'password-1234', $this->company);
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['company.read', 'invoice.read', 'expense.read'], 'reader');
        $this->login('owner@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $this->stepUp('password-1234');
        $this->postJson($this->path().'/expense-categories', ['name' => 'Carburant', 'parentId' => null, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->categoryId = $this->stringAt($this->json(), 'id');
    }

    public function testTheSalesJournalHasARowPerTaxOfEachIssuedDocumentOfThePeriod(): void
    {
        $this->september();

        $rows = $this->rows('sales-journal', '2026-09-01', '2026-09-30');

        self::assertSame(['date', 'number', 'type', 'customer_number', 'customer', 'customer_identifiers', 'tax_code', 'tax_rate', 'base', 'tax', 'document_net', 'document_total', 'currency'], array_keys($rows[0] ?? []));
        self::assertSame([
            ['2026-09-10', 'invoice', 'TVA19', '100.000', '19.000', '119.000'],
            ['2026-09-12', 'invoice', 'TVA19', '200.000', '38.000', '238.000'],
            ['2026-09-20', 'credit_note', 'TVA19', '-200.000', '-38.000', '-238.000'],
        ], \array_map(static fn (array $row): array => [$row['date'], $row['type'], $row['tax_code'], $row['base'], $row['tax'], $row['document_total']], $rows), 'the draft and the October invoice are not in September; a credit note counts against it');
        self::assertSame(['CLI-0001', 'Carthage Conseil', 'TND'], [$rows[0]['customer_number'], $rows[0]['customer'], $rows[0]['currency']]);
        self::assertSame('19', rtrim(rtrim($rows[0]['tax_rate'], '0'), '.'));
        self::assertNotSame('', $rows[0]['number']);
    }

    /** A file asked for a period is named after it, as a report's is, so one month's journal never overwrites another's. */
    public function testEachFileIsNamedAfterItsPeriod(): void
    {
        foreach (['sales-journal', 'purchases-journal', 'payments-journal', 'vat-summary'] as $subject) {
            $this->exportFile($this->path().'/exports/'.$subject.'.xlsx?from=2026-09-01&to=2026-09-30');
            self::assertResponseIsSuccessful();
            self::assertSame('attachment; filename='.$subject.'_2026-09-01_2026-09-30.xlsx', $this->client->getResponse()->headers->get('Content-Disposition'), $subject);
        }

        $this->exportFile($this->path().'/exports/sales-journal.csv?from=2026-09-05&to=2026-09-05');
        self::assertResponseIsSuccessful();
        self::assertSame('attachment; filename=sales-journal_2026-09-05.csv', $this->client->getResponse()->headers->get('Content-Disposition'), 'a period of one day is named by that day');
    }

    public function testThePaymentsAndPurchasesJournalsHoldWhatTheBooksHoldForThePeriod(): void
    {
        $this->september();

        $payments = $this->rows('payments-journal', '2026-09-01', '2026-09-30');
        self::assertSame(['date', 'invoice_number', 'customer_number', 'customer', 'method', 'reference', 'amount', 'currency'], array_keys($payments[0] ?? []));
        self::assertSame([['2026-09-15', 'transfer', '50.000']], \array_map(static fn (array $row): array => [$row['date'], $row['method'], $row['amount']], $payments));

        $purchases = $this->rows('purchases-journal', '2026-09-01', '2026-09-30');
        self::assertSame(['date', 'reference', 'vendor', 'description', 'category', 'tax_code', 'tax_rate', 'base', 'tax', 'net', 'gross', 'withholding', 'status', 'paid_on', 'payment_method', 'currency'], array_keys($purchases[0] ?? []));
        self::assertSame([['2026-09-05', 'Sotumag', 'Carburant', 'TVA19', '100.000', '19.000', '100.000', '119.000', 'recorded']], \array_map(static fn (array $row): array => [$row['date'], $row['vendor'], $row['category'], $row['tax_code'], $row['base'], $row['tax'], $row['net'], $row['gross'], $row['status']], $purchases), 'a draft is not in the books, and October is not September');
    }

    /** Money the customer already had with the company is told apart from money received, and by no internal word. */
    public function testThePaymentsJournalSaysAPaymentMadeOfTheCustomersCredit(): void
    {
        $paid = $this->issued('100', $this->today());
        $this->getJson($this->path().'/invoices/'.$paid);
        $this->postJson($this->path().'/invoices/'.$paid.'/payments', ['date' => $this->today(), 'amount' => $this->stringAt($this->json(), 'amountDue'), 'method' => 'transfer', 'reference' => 'VIR-7']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path().'/invoices/'.$paid.'/overpayments', ['date' => $this->today(), 'amount' => '30']);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->postJson($this->path().'/invoices/'.$this->issued('200', $this->today()).'/apply-credit', []);
        self::assertResponseIsSuccessful();

        $payments = $this->rows('payments-journal', $this->today(), $this->today());

        self::assertSame([['transfer', 'VIR-7'], ['customer_credit', '']], \array_map(static fn (array $row): array => [$row['method'], $row['reference']], $payments));
    }

    /**
     * A supplier's bill at two rates with FODEC and the stamp is one journal row a tax, as a sales document is, and adds
     * to the VAT summary at each rate on its own base: FODEC enters the 19 % base, the stamp enters none.
     */
    public function testABillAtSeveralRatesIsOneJournalRowATaxAndAddsToEachRateOfTheVatSummary(): void
    {
        $this->expense('2026-09-08', true, [['1000', ['TVA19', 'FODEC']], ['200', ['TVA7']]], ['TIMBRE']);

        $purchases = $this->rows('purchases-journal', '2026-09-01', '2026-09-30');
        self::assertSame([
            ['TVA19', '19.000', '1010.000', '191.900', '1200.000', '1416.900'],
            ['FODEC', '1.000', '1000.000', '10.000', '1200.000', '1416.900'],
            ['TVA7', '7.000', '200.000', '14.000', '1200.000', '1416.900'],
            ['TIMBRE', '', '', '1.000', '1200.000', '1416.900'],
        ], \array_map(static fn (array $row): array => [$row['tax_code'], $row['tax_rate'], $row['base'], $row['tax'], $row['net'], $row['gross']], $purchases));

        $summary = $this->rows('vat-summary', '2026-09-01', '2026-09-30');
        self::assertSame([
            ['FODEC', '1000.000', '10.000'],
            ['TVA19', '1010.000', '191.900'],
            ['TVA7', '200.000', '14.000'],
        ], \array_map(static fn (array $row): array => [$row['tax_code'], $row['purchases_base'], $row['purchases_tax']], $summary), 'the stamp is no rate');
    }

    public function testTheVatSummaryAddsTheSalesAndThePurchasesByTaxAndRate(): void
    {
        $this->september();

        $rows = $this->rows('vat-summary', '2026-09-01', '2026-09-30');

        self::assertSame(['tax_code', 'tax_rate', 'sales_base', 'sales_tax', 'purchases_base', 'purchases_tax'], array_keys($rows[0] ?? []));
        self::assertSame([['TVA19', '100.000', '19.000', '100.000', '19.000']], \array_map(static fn (array $row): array => [$row['tax_code'], $row['sales_base'], $row['sales_tax'], $row['purchases_base'], $row['purchases_tax']], $rows));
    }

    /**
     * A company whose accountant posts by account (accounting_export.account_codes) gets each tax's account beside its
     * code: the sales account in the sales journal, the purchases account in the purchases journal, both in the VAT
     * summary; a tax given none is an empty cell. By default the files keep their columns, as the cases above pin.
     */
    public function testAnAccountantPostingByAccountGetsEachTaxsAccountBesideItsCode(): void
    {
        $this->september();
        $this->em()->getConnection()->executeStatement("UPDATE tax_component SET sales_account = '4366', purchases_account = '4366.2' WHERE company_id = ? AND code = 'TVA19'", [$this->company->getId()->toRfc4122()]);
        self::assertSame(['tax_code', 'tax_rate', 'sales_base', 'sales_tax', 'purchases_base', 'purchases_tax'], array_keys($this->rows('vat-summary', '2026-09-01', '2026-09-30')[0] ?? []), 'accounts kept change no file until the company asks');

        $this->companyChooses($this->company, 'accounting_export.account_codes', 'columns');

        $sales = $this->rows('sales-journal', '2026-09-01', '2026-09-30');
        self::assertSame(['date', 'number', 'type', 'customer_number', 'customer', 'customer_identifiers', 'tax_code', 'tax_rate', 'base', 'tax', 'document_net', 'document_total', 'currency', 'account'], array_keys($sales[0] ?? []));
        self::assertSame([['TVA19', '4366'], ['TVA19', '4366'], ['TVA19', '4366']], \array_map(static fn (array $row): array => [$row['tax_code'], $row['account']], $sales));
        $purchases = $this->rows('purchases-journal', '2026-09-01', '2026-09-30');
        self::assertSame([['TVA19', '4366.2']], \array_map(static fn (array $row): array => [$row['tax_code'], $row['account']], $purchases));
        $summary = $this->rows('vat-summary', '2026-09-01', '2026-09-30');
        self::assertSame([['TVA19', '4366', '4366.2']], \array_map(static fn (array $row): array => [$row['tax_code'], $row['sales_account'], $row['purchases_account']], $summary));

        $this->expense('2026-09-09', true, [['100', ['TVA7']]]);
        $untagged = array_values(array_filter($this->rows('purchases-journal', '2026-09-01', '2026-09-30'), static fn (array $row): bool => 'TVA7' === $row['tax_code']));
        self::assertSame([''], array_column($untagged, 'account'), 'a tax given no account is an empty cell');
    }

    public function testAPeriodIsTwoDaysInOrder(): void
    {
        $refused = ['' => 'from', '?from=2026-09-01' => 'to', '?from=2026-09-30&to=2026-09-01' => 'from', '?from=2026-02-30&to=2026-03-01' => 'from'];
        foreach ($refused as $query => $field) {
            $this->exportFile($this->path().'/exports/sales-journal.csv'.$query);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $query);
            // Said as a violation on the filter, so the page tells the person to change the filter rather than to try again.
            self::assertSame([['propertyPath' => $field, 'reason' => 'filter_refused', 'params' => []]], $this->refusals(), $query);
        }
    }

    /** A file covers as many days as the operator lets it, both ends included, and a longer period is said with that number. */
    public function testAFileCoversTheOperatorsDaysAndALongerPeriodIsSaidWithThem(): void
    {
        $longest = static::getContainer()->getParameter('app.accounting_export.longest_days');
        $from = new \DateTimeImmutable('2025-01-01');
        $last = $from->modify(\sprintf('+%d days', $longest - 1))->format('Y-m-d');
        $past = $from->modify(\sprintf('+%d days', $longest))->format('Y-m-d');

        foreach (['sales-journal', 'purchases-journal', 'payments-journal', 'vat-summary'] as $file) {
            $this->exportFile($this->path().'/exports/'.$file.'.csv?from=2025-01-01&to='.$past);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $file);
            self::assertSame([['propertyPath' => 'to', 'reason' => 'period_longest', 'params' => ['days' => $longest]]], $this->refusals(), $file);
        }

        $this->exportFile($this->path().'/exports/sales-journal.csv?from=2025-01-01&to='.$last);
        self::assertResponseIsSuccessful('the longest period the operator lets a file cover');
    }

    /** A period no file covers is said before the proof is asked for: nobody proves who they are only to be told no. */
    public function testAPeriodNoFileCoversIsSaidBeforeTheProofIsAsked(): void
    {
        $longest = static::getContainer()->getParameter('app.accounting_export.longest_days');
        $past = (new \DateTimeImmutable('2025-01-01'))->modify(\sprintf('+%d days', $longest))->format('Y-m-d');
        $this->withoutProof('password-1234');

        $this->postJson($this->path().'/exports/sales-journal.csv?from=2025-01-01&to='.$past, null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'to', 'reason' => 'period_longest', 'params' => ['days' => $longest]]], $this->refusals());

        $this->postJson($this->path().'/exports/sales-journal.csv?from=2025-01-01&to=2025-01-31', null);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'a period a file covers still asks the proof');
        self::assertSame('step_up_required', $this->json()['error'] ?? null);
    }

    /**
     * A file asked before the operator shortened the longest period meets that refusal in the worker, and its fetch says
     * it as the ask itself does: on the same filter, for the same reason, with its days, in the same words.
     */
    public function testALongerPeriodTheWorkerMeetsIsSaidAsTheAskSaysIt(): void
    {
        $longest = static::getContainer()->getParameter('app.accounting_export.longest_days');
        $from = new \DateTimeImmutable('2025-01-01');
        $last = $from->modify(\sprintf('+%d days', $longest - 1))->format('Y-m-d');
        $past = $from->modify(\sprintf('+%d days', $longest))->format('Y-m-d');
        $this->postJson($this->path().'/exports/sales-journal.csv?from=2025-01-01&to='.$past, null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $asked = $this->arrayAt($this->json(), 'violations');

        $this->postJson($this->path().'/exports/sales-journal.csv?from=2025-01-01&to='.$last, null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $id = $this->stringAt($this->json(), 'id');
        $file = $this->stringAt($this->json(), 'file');
        // As if the operator shortened the longest period once it was asked: the job's period now runs past it.
        $this->em()->getConnection()->executeStatement('UPDATE import_job SET options = :options WHERE id = :id', [
            'options' => json_encode(['format' => 'csv', 'query' => ['from' => '2025-01-01', 'to' => $past]], \JSON_THROW_ON_ERROR),
            'id' => $id,
        ]);
        // The worker reads the job afresh, as its own process does, not the one the ask left in memory.
        $this->em()->clear();
        $this->deliverQueued();
        $this->client->request('GET', $file);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($asked, $this->arrayAt($this->json(), 'violations'));
    }

    public function testTheFilesAreTheAccountantsPermission(): void
    {
        $this->login('reader@twes.local', 'password-1234');
        $this->stepUp('password-1234');

        $this->exportFile($this->path().'/exports/sales-journal.csv?from=2026-09-01&to=2026-09-30');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'reading invoices is not exporting the books');
    }

    /** September's documents, payments and expenses, and a few outside it or outside the books. */
    private function september(): void
    {
        $first = $this->issued('100', '2026-09-10');
        $second = $this->issued('200', '2026-09-12');
        $this->issued('300', '2026-10-02');
        $this->draft('400');

        $this->postJson($this->path().'/invoices/'.$first.'/payments', ['date' => $this->today(), 'amount' => '50', 'method' => 'transfer']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->em()->getConnection()->executeStatement("UPDATE payment SET payment_date = '2026-09-15' WHERE invoice_id = :id", ['id' => $first]);

        $this->postJson($this->path().'/invoices/'.$second.'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $credit = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path().'/invoices/'.$credit.'/issue', null);
        self::assertResponseIsSuccessful();
        $this->dated($credit, '2026-09-20');

        $this->expense('2026-09-05', true);
        $this->expense('2026-09-06', false);
        $this->expense('2026-10-01', true);
    }

    /** @return list<array<string, string>> the file's rows by its header */
    private function rows(string $subject, string $from, string $to): array
    {
        $this->exportFile($this->path().'/exports/'.$subject.'.csv?from='.$from.'&to='.$to);
        self::assertResponseIsSuccessful();
        $lines = array_values(array_filter(explode("\n", $this->client->getInternalResponse()->getContent()), static fn (string $line): bool => '' !== trim($line)));
        $header = \array_map(\strval(...), str_getcsv(ltrim($lines[0] ?? '', "\xEF\xBB\xBF"), escape: ''));

        return \array_map(static fn (string $line): array => array_combine($header, \array_map(\strval(...), str_getcsv($line, escape: ''))), \array_slice($lines, 1));
    }

    private function draft(string $net): string
    {
        $this->postJson($this->path().'/invoices', [
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'supplyDate' => null,
            'paymentTermsDays' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'documentTaxComponentIds' => [],
            'lines' => [['description' => 'Prestation', 'quantity' => '1', 'unitId' => $this->unitId(), 'unitPriceNet' => $net, 'taxComponentIds' => [$this->taxId('TVA19')]]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function issued(string $net, string $day): string
    {
        $id = $this->draft($net);
        $this->postJson($this->path().'/invoices/'.$id.'/issue', null);
        self::assertResponseIsSuccessful();
        $this->dated($id, $day);

        return $id;
    }

    /** An issued document moved to a day, as if it had been issued then. */
    private function dated(string $id, string $day): void
    {
        $this->pastFiscalGuard('places an issued invoice on a day of the period the journals read', 'UPDATE invoice SET issue_date = :day WHERE id = :id', ['day' => $day, 'id' => $id]);
    }

    /**
     * @param list<array{string, list<string>}>|null $lines   each line's net and tax codes; one at 100 and TVA19 if none
     * @param list<string>                           $charges the fixed charges' codes
     */
    private function expense(string $date, bool $inTheBooks, ?array $lines = null, array $charges = []): void
    {
        $this->postJson($this->path().'/expenses', [
            'date' => $date,
            'reference' => 'F-'.$date,
            'description' => 'Gasoil',
            'vendorId' => $this->vendorId,
            'categoryId' => $this->categoryId,
            'lines' => \array_map(fn (array $line): array => ['amountNet' => $line[0], 'taxComponentIds' => \array_map($this->taxId(...), $line[1])], $lines ?? [['100', ['TVA19']]]),
            'documentTaxComponentIds' => \array_map($this->taxId(...), $charges),
            'notes' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        if ($inTheBooks) {
            $this->postJson($this->path().'/expenses/'.$this->stringAt($this->json(), 'id').'/record', null);
            self::assertResponseIsSuccessful();
        }
    }

    private function today(): string
    {
        return self::dayOf($this->company);
    }

    private function taxId(string $code): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id FROM tax_component WHERE company_id = ? AND code = ?', [$this->company->getId()->toRfc4122(), $code]);
        self::assertIsString($id, $code);

        return $id;
    }

    private function unitId(): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);

        return $unit->getId()->toRfc4122();
    }

    private function customer(): Customer
    {
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        $customer = Customer::create($company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return $customer;
    }

    private function path(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
