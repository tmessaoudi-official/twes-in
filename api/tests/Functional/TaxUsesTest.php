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
use App\ModuleRegistry\Domain\Model\ModuleState;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a change to a tax touches before it is saved (FC#32): the documents still to be issued that carry it, each kind
 * counted by the module that owns it, among the modules switched on and the kinds the reader may read.
 */
final class TaxUsesTest extends ApiTestCase
{
    private Company $company;
    private string $customerId;
    private string $otherCustomerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->customerId = $this->customer($this->company, 'CLI-0001')->getId()->toRfc4122();
        $this->otherCustomerId = $this->customer($this->company, 'CLI-0002')->getId()->toRfc4122();
    }

    /**
     * A rate change reaches every draft note carrying the tax, on a line or on two, of any customer; a validated or
     * cancelled one, a note carrying only other taxes and another company's note are not counted.
     */
    public function testTheDraftNotesCarryingATaxAreCountedBeforeItChanges(): void
    {
        $this->signedIn([...self::FISCAL, 'delivery_note.read', 'delivery_note.write', 'delivery_note.validate']);
        $this->note($this->customerId, [['FODEC', 'TVA19'], ['FODEC', 'TVA19']]);
        $this->note($this->otherCustomerId, [['FODEC']]);
        $this->note($this->customerId, [['TVA19']]);
        $validated = $this->note($this->customerId, [['FODEC']]);
        $this->postJson($this->notes().'/'.$validated.'/validate', null);
        self::assertResponseIsSuccessful();
        $cancelled = $this->note($this->customerId, [['FODEC']]);
        $this->postJson($this->notes().'/'.$cancelled.'/cancel', null);
        self::assertResponseIsSuccessful();

        self::assertSame([['kind' => 'delivery_note.draft', 'count' => 2]], $this->uses($this->taxId('FODEC')));
        self::assertSame([['kind' => 'delivery_note.draft', 'count' => 2]], $this->uses($this->taxId('TVA19')));
        self::assertSame([], $this->uses($this->taxId('TVA7')), 'a tax no draft carries touches nothing');
    }

    /**
     * A draft invoice is reached by a tax on a line or on the document, a draft quote by one on a line; a draft credit
     * note keeps the taxes of the invoice it corrects, and an issued invoice or a sent quote keeps its own.
     */
    public function testDraftInvoicesAndQuotesAreCountedNotACreditNote(): void
    {
        $this->signedIn([...self::FISCAL, 'invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'quote.read', 'quote.write']);
        $this->document('invoices', [['TVA19']], []);
        $this->document('invoices', [['TVA7']], ['TIMBRE']);
        $issued = $this->issuedInvoice([['TVA19']], []);
        $this->postJson($this->companyPath().'/invoices/'.$issued.'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->document('quotes', [['TVA19'], ['TVA19']], null);
        $sent = $this->document('quotes', [['TVA19']], null);
        $this->postJson($this->companyPath().'/quotes/'.$sent.'/send', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        self::assertSame([['kind' => 'invoice.draft', 'count' => 1], ['kind' => 'quote.draft', 'count' => 1]], $this->uses($this->taxId('TVA19')));
        self::assertSame([['kind' => 'invoice.draft', 'count' => 1]], $this->uses($this->taxId('TIMBRE')), 'a document tax reaches its draft');
    }

    /**
     * A recurring invoice drafts its copies with its model's taxes taken anew, on the lines and on the document, until
     * it has drafted its last.
     */
    public function testARecurringInvoiceIsReachedThroughItsModel(): void
    {
        $this->signedIn([...self::FISCAL, 'invoice.read', 'invoice.write', 'invoice.issue']);
        $standard = $this->issuedInvoice([['TVA19']], []);
        $stamped = $this->issuedInvoice([['TVA7']], ['TIMBRE']);
        foreach ([$standard, $stamped, $standard] as $model) {
            $this->postJson($this->companyPath().'/recurring-invoices', ['modelInvoiceId' => $model, 'unit' => 'week', 'every' => 1, 'startsOn' => self::dayOf($this->company), 'endsOn' => null]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }
        // The run that drafts a recurring invoice's last occurrence is RecurringInvoicesTest's; here one is simply past it.
        $this->em()->getConnection()->executeStatement(
            'UPDATE recurring_invoice SET next_on = NULL WHERE id = (SELECT id FROM recurring_invoice WHERE model_invoice_id = :model ORDER BY id DESC LIMIT 1)',
            ['model' => $standard],
        );

        self::assertSame([['kind' => 'recurring_invoice.model', 'count' => 1]], $this->uses($this->taxId('TVA19')));
        self::assertSame([['kind' => 'recurring_invoice.model', 'count' => 1]], $this->uses($this->taxId('TIMBRE')), 'a document tax reaches its copies');
        self::assertSame([], $this->uses($this->taxId('FODEC')));
    }

    /** A model cancelled after its recurring invoice was made is never copied again, so a change to its tax reaches nothing. */
    public function testARecurringInvoiceWhoseModelWasCancelledIsNotReached(): void
    {
        $this->signedIn([...self::FISCAL, 'invoice.read', 'invoice.write', 'invoice.issue']);
        $model = $this->document('invoices', [['TVA19']], []);
        $this->postJson($this->companyPath().'/recurring-invoices', ['modelInvoiceId' => $model, 'unit' => 'week', 'every' => 1, 'startsOn' => self::dayOf($this->company), 'endsOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertContains(['kind' => 'recurring_invoice.model', 'count' => 1], $this->uses($this->taxId('TVA19')), 'counted while it can be copied');

        $this->postJson($this->companyPath().'/invoices/'.$model.'/cancel', null);
        self::assertResponseIsSuccessful();

        self::assertSame([], $this->uses($this->taxId('TVA19')), 'a cancelled model drafts nothing more');
    }

    /** A recurring expense drafts its copies at the rates of their day; a draft expense keeps the rates it was saved with. */
    public function testARecurringExpenseIsReachedThroughItsModel(): void
    {
        $this->signedIn([...self::FISCAL, 'expense.read', 'expense.write']);
        $this->postJson($this->companyPath().'/expense-categories', ['name' => 'Énergie', 'parentId' => null, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $category = $this->stringAt($this->json(), 'id');
        foreach (['TVA19', 'TVA7'] as $code) {
            $this->postJson($this->companyPath().'/expenses', [
                'date' => self::dayOf($this->company, '-20 days'),
                'reference' => 'F-'.$code,
                'description' => 'Électricité du local',
                'vendorId' => null,
                'categoryId' => $category,
                'lines' => [['amountNet' => '100', 'taxComponentIds' => [$this->taxId($code)]]],
                'notes' => null,
            ]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $code);
            $this->postJson($this->companyPath().'/recurring-expenses', ['modelExpenseId' => $this->stringAt($this->json(), 'id'), 'unit' => 'week', 'every' => 1, 'anchor' => null, 'monthDay' => null, 'ordinal' => null, 'weekday' => null, 'startsOn' => self::dayOf($this->company), 'endsOn' => null, 'variableAmount' => false]);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $code);
        }

        self::assertSame([['kind' => 'recurring_expense.model', 'count' => 1]], $this->uses($this->taxId('TVA19')), 'the draft model itself is not counted');
    }

    /**
     * The company's VAT regime becoming « forfaitaire » leaves VAT out, so the drafts carrying VAT are refused at issue
     * until changed; a regime leaving out nothing new reaches nothing, and only who may change the profile asks.
     */
    public function testAVatRegimeReachesTheDraftsCarryingAFamilyItLeavesOut(): void
    {
        $this->createUser('fiscal@twes.local', 'password-1234', $this->company, [...self::FISCAL, 'invoice.read'], 'fiscal');
        $this->signedIn([...self::FISCAL, 'company.settings', 'invoice.read', 'invoice.write']);
        $this->document('invoices', [['TVA19']], []);
        $this->document('invoices', [['FODEC']], ['TIMBRE']);

        self::assertSame([['kind' => 'invoice.draft', 'count' => 1]], $this->usesAt($this->regimePath('forfaitaire')));
        self::assertSame([], $this->usesAt($this->regimePath('standard')), 'the regime in force leaves out nothing new');
        // The profile's own revision is CompanyProfileTest's; here the company has simply taken « forfaitaire » already.
        $this->em()->getConnection()->executeStatement("UPDATE company SET vat_regime = 'forfaitaire' WHERE id = :id", ['id' => $this->company->getId()->toRfc4122()]);
        self::assertSame([], $this->usesAt($this->regimePath('forfaitaire')), 'a family already left out is no change');
        $this->getJson($this->regimePath('nope'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a regime the preset does not offer');

        $this->login('fiscal@twes.local', 'password-1234');
        $this->getJson($this->regimePath('forfaitaire'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'changing the profile is not changing taxes');
    }

    /**
     * A customer becoming VAT-exempt reaches their drafts and recurring invoices carrying VAT, not another customer's,
     * and only who may change customers asks.
     */
    public function testACustomerRegimeReachesTheirOwnDocumentsCarryingAFamilyItLeavesOut(): void
    {
        $this->createUser('fiscal@twes.local', 'password-1234', $this->company, [...self::FISCAL, 'invoice.read', 'customer.read'], 'fiscal');
        $this->signedIn(['customer.read', 'customer.write', 'invoice.read', 'invoice.write', 'invoice.issue', 'delivery_note.read', 'delivery_note.write', 'quote.read', 'quote.write']);
        $this->document('invoices', [['TVA19']], []);
        $this->document('invoices', [['FODEC']], ['TIMBRE']);
        $this->document('invoices', [['TVA19']], [], $this->otherCustomerId);
        $this->note($this->customerId, [['TVA19', 'FODEC']]);
        $this->note($this->otherCustomerId, [['TVA19']]);
        $this->document('quotes', [['TVA19']], null, $this->otherCustomerId);
        $this->postJson($this->companyPath().'/recurring-invoices', ['modelInvoiceId' => $this->issuedInvoice([['TVA19']], []), 'unit' => 'week', 'every' => 1, 'startsOn' => self::dayOf($this->company), 'endsOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->companyPath().'/recurring-invoices', ['modelInvoiceId' => $this->issuedInvoice([['TVA19']], [], $this->otherCustomerId), 'unit' => 'week', 'every' => 1, 'startsOn' => self::dayOf($this->company), 'endsOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        self::assertSame(
            [['kind' => 'delivery_note.draft', 'count' => 1], ['kind' => 'invoice.draft', 'count' => 1], ['kind' => 'recurring_invoice.model', 'count' => 1]],
            $this->usesAt($this->customerRegimePath($this->customerId, 'exempt')),
        );
        self::assertSame([], $this->usesAt($this->customerRegimePath($this->customerId, 'standard')), 'the regime in force leaves out nothing new');
        $this->getJson($this->customerRegimePath($this->customerId, 'nope'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a regime the preset does not offer');

        $this->login('fiscal@twes.local', 'password-1234');
        $this->getJson($this->customerRegimePath($this->customerId, 'exempt'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'changing taxes is not changing customers');
    }

    /**
     * A recurring invoice drafts its copies for the customer kept once its model's was merged into another, so a change
     * to the one kept reaches it and a change to the one merged away no longer does.
     */
    public function testACustomersRegimeReachesTheRecurringInvoicesOfTheOnesMergedIntoThem(): void
    {
        $this->signedIn(['customer.read', 'customer.write', 'invoice.read', 'invoice.write', 'invoice.issue']);
        $this->postJson($this->companyPath().'/recurring-invoices', ['modelInvoiceId' => $this->issuedInvoice([['TVA19']], [], $this->otherCustomerId), 'unit' => 'week', 'every' => 1, 'startsOn' => self::dayOf($this->company), 'endsOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([], $this->usesAt($this->customerRegimePath($this->customerId, 'exempt')), 'another customer\'s, before the merge');

        // The merge itself is CustomerMergeTest's; here one customer simply stands for the other.
        $this->em()->getConnection()->executeStatement('UPDATE customer SET merged_into_id = :kept, is_active = false WHERE id = :merged', ['kept' => $this->customerId, 'merged' => $this->otherCustomerId]);
        $this->em()->clear();

        self::assertSame([['kind' => 'recurring_invoice.model', 'count' => 1]], $this->usesAt($this->customerRegimePath($this->customerId, 'exempt')));
        self::assertNotContains(['kind' => 'recurring_invoice.model', 'count' => 1], $this->usesAt($this->customerRegimePath($this->otherCustomerId, 'exempt')), 'its copies go to the customer kept');
    }

    /**
     * A regime allowing a family the one in force leaves out (a customer no longer exempt, the company leaving
     * « forfaitaire ») reaches what carries none of that family's taxes: those drafts and models are issued as they
     * stand, without it, unless changed. A customer's change counts their own; a recurring expense names no customer and
     * no regime reaches it.
     */
    public function testARegimeAllowingAFamilyCountsWhatCarriesNoneOfIt(): void
    {
        $this->signedIn([...self::FISCAL, 'customer.read', 'customer.write', 'company.settings', 'invoice.read', 'invoice.write', 'invoice.issue', 'delivery_note.read', 'delivery_note.write', 'quote.read', 'quote.write', 'expense.read', 'expense.write']);
        $this->document('invoices', [[]], []);
        $this->document('invoices', [['FODEC']], ['TIMBRE']);
        $this->document('invoices', [['TVA19']], []);
        $this->document('invoices', [[]], [], $this->otherCustomerId);
        // Two bare notes against one carrying VAT, so a member counting what carries the family reads 1, not 2.
        $this->note($this->customerId, [[]]);
        $this->note($this->customerId, [[]]);
        $this->note($this->customerId, [['TVA19']]);
        $this->document('quotes', [[]], null);
        $this->postJson($this->companyPath().'/recurring-invoices', ['modelInvoiceId' => $this->issuedInvoice([[]], []), 'unit' => 'week', 'every' => 1, 'startsOn' => self::dayOf($this->company), 'endsOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->companyPath().'/expense-categories', ['name' => 'Loyer', 'parentId' => null, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $category = $this->stringAt($this->json(), 'id');
        $this->postJson($this->companyPath().'/expenses', [
            'date' => self::dayOf($this->company, '-20 days'),
            'reference' => 'F-1',
            'description' => 'Loyer du local',
            'vendorId' => null,
            'categoryId' => $category,
            'lines' => [['amountNet' => '100', 'taxComponentIds' => []]],
            'notes' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->companyPath().'/recurring-expenses', ['modelExpenseId' => $this->stringAt($this->json(), 'id'), 'unit' => 'week', 'every' => 1, 'anchor' => null, 'monthDay' => null, 'ordinal' => null, 'weekday' => null, 'startsOn' => self::dayOf($this->company), 'endsOn' => null, 'variableAmount' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        // The customer's own revision is CustomersTest's; here the customer has simply been exempt, the company forfaitaire.
        $this->em()->getConnection()->executeStatement(
            "UPDATE customer SET tax_regime_id = (SELECT id FROM customer_tax_regime WHERE fiscal_preset = 'TN' AND code = 'exempt') WHERE id = :id",
            ['id' => $this->customerId],
        );

        self::assertSame(
            [['kind' => 'delivery_note.draft', 'count' => 2], ['kind' => 'invoice.draft', 'count' => 2], ['kind' => 'quote.draft', 'count' => 1], ['kind' => 'recurring_invoice.model', 'count' => 1]],
            $this->usesAt($this->customerRegimePath($this->customerId, 'standard'), 'lacking'),
        );
        self::assertSame([], $this->usesAt($this->customerRegimePath($this->customerId, 'standard')), 'allowing VAT refuses nothing');
        self::assertSame([], $this->usesAt($this->customerRegimePath($this->customerId, 'export'), 'lacking'), 'a regime still leaving VAT out allows nothing new');
        self::assertSame([], $this->usesAt($this->customerRegimePath($this->otherCustomerId, 'standard'), 'lacking'), 'the regime in force');
        self::assertSame([], $this->usesAt($this->taxPath($this->taxId('TVA19')), 'lacking'), 'a tax changes what carries it, never what lacks it');

        $this->em()->getConnection()->executeStatement("UPDATE company SET vat_regime = 'forfaitaire' WHERE id = :id", ['id' => $this->company->getId()->toRfc4122()]);
        self::assertSame(
            [['kind' => 'delivery_note.draft', 'count' => 2], ['kind' => 'invoice.draft', 'count' => 3], ['kind' => 'quote.draft', 'count' => 1], ['kind' => 'recurring_invoice.model', 'count' => 1]],
            $this->usesAt($this->regimePath('standard'), 'lacking'),
            'every customer\'s, the expense model never',
        );
        self::assertSame([], $this->usesAt($this->regimePath('standard')));
    }

    /**
     * Deactivating a tax keeps it off new documents only: a draft already carrying it keeps it, is still counted, and is
     * charged it when issued, which is what the deactivation's dialog says before the switch is saved.
     */
    public function testATaxDeactivatedStaysOnTheDraftsCarryingItAndIsChargedAtIssue(): void
    {
        $this->signedIn([...self::FISCAL, 'invoice.read', 'invoice.write', 'invoice.issue']);
        $draft = $this->document('invoices', [['TVA19']], []);
        $tax = $this->taxId('TVA19');

        $read = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany('TVA19', $this->company->getId());
        self::assertNotNull($read);
        $this->sendJson('PUT', $this->companyPath().'/tax-components/'.$tax, ['version' => $read->getVersion(), 'name' => $read->getName(), 'rate' => $read->getRate(), 'isActive' => false, 'sortOrder' => $read->getSortOrder()]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['isActive']);

        self::assertSame([['kind' => 'invoice.draft', 'count' => 1]], $this->uses($tax), 'a retired tax still counts the drafts carrying it');

        $this->postJson($this->companyPath().'/invoices/'.$draft.'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame(['19.000', '119.000'], [$this->json()['totalTax'], $this->json()['total']], 'issuing charges the retired tax the draft carries');
    }

    /**
     * A document keeps the tax and the unit its lines were written with, so what its form reads names one switched off
     * since, apart from what a line may still be given.
     *
     * @param list<string> $retiredTaxes
     */
    #[DataProvider('documentOptions')]
    public function testWhatADocumentsFormReadsNamesTheTaxesAndUnitsSwitchedOffSince(string $options, string $permission, array $retiredTaxes): void
    {
        $this->signedIn([$permission]);
        $before = $this->optionsRead($options);
        self::assertSame([[], []], [$before['retiredTaxes'], $before['retiredUnits']]);

        $this->em()->getConnection()->executeStatement("UPDATE tax_component SET is_active = false WHERE company_id = :company AND code IN ('TVA19', 'TIMBRE')", ['company' => $this->company->getId()->toRfc4122()]);
        $this->em()->getConnection()->executeStatement("UPDATE unit SET is_active = false WHERE company_id = :company AND code = 'KGM'", ['company' => $this->company->getId()->toRfc4122()]);

        $after = $this->optionsRead($options);
        self::assertSame($retiredTaxes, array_column($this->arrayAt($after, 'retiredTaxes'), 'code'));
        self::assertSame(['KGM'], array_column($this->arrayAt($after, 'retiredUnits'), 'code'));
        foreach (['taxes' => 'retiredTaxes', 'units' => 'retiredUnits'] as $offered => $retired) {
            $since = array_column($this->arrayAt($after, $retired), 'name', 'code');
            self::assertSame([], array_intersect_key(array_column($this->arrayAt($after, $offered), 'name', 'code'), $since), 'never offered to a new line');
            self::assertSame(array_intersect_key(array_column($this->arrayAt($before, $offered), 'name', 'code'), $since), $since, 'named as it was while offered');
        }
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function documentOptions(): iterable
    {
        yield 'an invoice' => ['invoice-options', 'invoice.read', ['TVA19', 'TIMBRE']];
        yield 'a quote' => ['quote-options', 'quote.read', ['TVA19', 'TIMBRE']];
        yield 'a delivery note, charged on its lines alone' => ['delivery-note-options', 'delivery_note.read', ['TVA19']];
    }

    /**
     * Once a regime changed, « À surveiller » keeps the drafts it leaves a tax on until they are corrected: exactly those
     * the issue, the send or the validation refuses as `regime_excludes_tax`, read from the drafts as they stand, not from
     * the change. A credit note gives back what its invoice charged and is never refused so.
     */
    public function testTheDraftsTheirRegimeWouldRefuseAreWatchedUntilCorrected(): void
    {
        $this->signedIn(['company.read', 'invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'quote.read', 'quote.write', 'delivery_note.read', 'delivery_note.write', 'delivery_note.validate']);
        $vat = $this->document('invoices', [['TVA19']], []);
        $levy = $this->document('invoices', [['FODEC']], ['TIMBRE']);
        $quote = $this->document('quotes', [['TVA19']], null);
        $note = $this->note($this->customerId, [['FODEC'], ['TVA19']]);
        $others = $this->document('invoices', [['TVA19']], [], $this->otherCustomerId);
        $issued = $this->issuedInvoice([['TVA19']], []);
        $this->postJson($this->companyPath().'/invoices/'.$issued.'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([], $this->regimeWatch(), 'the standard regime charges every tax');

        $this->em()->getConnection()->executeStatement(
            "UPDATE customer SET tax_regime_id = (SELECT id FROM customer_tax_regime WHERE fiscal_preset = 'TN' AND code = 'exempt') WHERE id = :id",
            ['id' => $this->customerId],
        );
        self::assertSame(['delivery_note.regime_refuses_tax' => 1, 'invoices.regime_refuses_tax' => 1, 'quote.regime_refuses_tax' => 1], $this->regimeWatch());
        self::assertSame([$vat], array_column($this->watchRows('invoices.regime_refuses_tax'), 'subjectId'));
        self::assertSame([$quote], array_column($this->watchRows('quote.regime_refuses_tax'), 'subjectId'));
        self::assertSame([$note], array_column($this->watchRows('delivery_note.regime_refuses_tax'), 'subjectId'));
        $this->document('quotes', [['FODEC']], null);
        self::assertSame([$quote], array_column($this->watchRows('quote.regime_refuses_tax'), 'subjectId'), 'a draft the regime charges in full is not kept');

        foreach ([['invoices/'.$vat.'/issue', 'lines[0].taxComponentIds'], ['quotes/'.$quote.'/send', 'lines[0].taxComponentIds'], ['delivery-notes/'.$note.'/validate', 'lines[1].taxComponentIds']] as [$act, $field]) {
            $this->postJson($this->companyPath().'/'.$act, null);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $act);
            self::assertSame('regime_excludes_tax', $this->refusalOf($field)[0], $act.': what the watch keeps is what the act refuses');
        }
        $this->postJson($this->companyPath().'/invoices/'.$levy.'/issue', null);
        self::assertResponseIsSuccessful('a levy and a stamp the exempt regime charges: not kept, and issued');

        $this->em()->getConnection()->executeStatement("UPDATE company SET vat_regime = 'forfaitaire' WHERE id = :id", ['id' => $this->company->getId()]);
        self::assertSame([$vat, $others], $this->sortedLike([$vat, $others], array_column($this->watchRows('invoices.regime_refuses_tax'), 'subjectId')), 'the company\'s own regime reaches every customer\'s drafts');
    }

    /** @return array<string, int> the summary's regime kinds and their counts */
    private function regimeWatch(): array
    {
        $this->getJson($this->companyPath().'/watch');
        self::assertResponseIsSuccessful();
        $subjects = $this->json()['subjects'] ?? null;
        self::assertIsArray($subjects);
        $counts = [];
        foreach ($subjects as $subject) {
            if (\is_array($subject) && \is_string($subject['kind'] ?? null) && str_ends_with($subject['kind'], '.regime_refuses_tax') && \is_int($subject['count'] ?? null)) {
                $counts[$subject['kind']] = $subject['count'];
            }
        }
        ksort($counts);

        return $counts;
    }

    /** @return list<array<mixed>> */
    private function watchRows(string $kind): array
    {
        $this->getJson($this->companyPath().'/watch/'.$kind);
        self::assertResponseIsSuccessful();

        return array_values(array_filter($this->jsonList(), \is_array(...)));
    }

    /**
     * The ids read, in the order of the ids expected when they hold the same ones: a page's order is its own business.
     *
     * @param list<string> $expected
     * @param list<mixed>  $read
     *
     * @return list<mixed>
     */
    private function sortedLike(array $expected, array $read): array
    {
        $sorted = $read;
        sort($sorted);
        $wanted = $expected;
        sort($wanted);

        return $sorted === $wanted ? $expected : $read;
    }

    /** Another company's notes are its own, a module switched off counts nothing, and a reader who may not read notes is told nothing of them. */
    public function testOnlyTheCompanysNotesAreCountedWhileTheModuleIsOnAndReadable(): void
    {
        $other = $this->createCompany('Other', named: false);
        static::getContainer()->get(ProvisionCompany::class)->handle($other);
        $this->signedIn([...self::FISCAL, 'delivery_note.read', 'delivery_note.write']);
        $this->note($this->customerId, [['FODEC']]);
        self::assertSame([['kind' => 'delivery_note.draft', 'count' => 1]], $this->uses($this->taxId('FODEC')));

        $this->getJson($this->taxPath($this->taxId('FODEC', $other)));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company\'s tax is no one\'s here');

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(ModuleState::of($company, 'delivery_notes', false, self::heldNow()));
        $this->em()->flush();
        self::assertSame([], $this->uses($this->taxId('FODEC')), 'a module switched off counts nothing');
    }

    public function testAReaderWhoMayNotReadNotesIsToldNothingOfThem(): void
    {
        $this->createUser('writer@twes.local', 'password-1234', $this->company, ['delivery_note.read', 'delivery_note.write'], 'writer');
        $this->createUser('fiscal@twes.local', 'password-1234', $this->company, self::FISCAL, 'fiscal');
        $this->login('writer@twes.local', 'password-1234');
        $this->note($this->customerId, [['FODEC']]);
        $this->login('fiscal@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();

        self::assertSame([], $this->uses($this->taxId('FODEC')));
    }

    /** As for every company action, a member whose role may not change taxes is answered as a stranger. */
    public function testOnlyWhoMayChangeATaxAsksWhatItTouches(): void
    {
        $this->signedIn(['fiscal.read', 'delivery_note.read']);
        $this->getJson($this->taxPath($this->taxId('FODEC')));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private const array FISCAL = ['fiscal.read', 'fiscal.write'];

    /** @return list<array{kind: string, count: int}> */
    private function uses(string $taxId): array
    {
        return $this->usesAt($this->taxPath($taxId));
    }

    /** @return list<array{kind: string, count: int}> */
    private function usesAt(string $path, string $list = 'uses'): array
    {
        $this->getJson($path);
        self::assertResponseIsSuccessful();
        $uses = $this->json()[$list] ?? null;
        self::assertIsArray($uses);

        /** @var list<array{kind: string, count: int}> $read */
        $read = $uses;

        return $read;
    }

    /** @param list<list<string>> $lineTaxes each line's tax codes */
    private function note(string $customerId, array $lineTaxes): string
    {
        $lines = \array_map(fn (array $codes): array => [
            'description' => 'Pose',
            'quantity' => '1',
            'unitId' => $this->unitId('C62'),
            'unitPriceNet' => '100',
            'taxComponentIds' => \array_map(fn (string $code): string => $this->taxId($code), $codes),
        ], $lineTaxes);
        $this->postJson($this->notes(), [
            'customerId' => $customerId,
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
            'lines' => $lines,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * A draft of the company's invoices or quotes for the first customer; its id.
     *
     * @param list<list<string>> $lineTaxes     each line's tax codes
     * @param list<string>|null  $documentTaxes an invoice's document taxes; null for a quote, which has none
     * @param string|null        $customerId    the first customer when null
     */
    private function document(string $collection, array $lineTaxes, ?array $documentTaxes, ?string $customerId = null): string
    {
        $body = [
            'customerId' => $customerId ?? $this->customerId,
            'establishmentId' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'lines' => \array_map(fn (array $codes): array => [
                'description' => 'Pose',
                'quantity' => '1',
                'unitId' => $this->unitId('C62'),
                'unitPriceNet' => '100',
                'taxComponentIds' => \array_map(fn (string $code): string => $this->taxId($code), $codes),
            ], $lineTaxes),
        ];
        if (null !== $documentTaxes) {
            $body += ['supplyDate' => null, 'paymentTermsDays' => null, 'documentTaxComponentIds' => \array_map(fn (string $code): string => $this->taxId($code), $documentTaxes)];
        }
        $this->postJson($this->companyPath().'/'.$collection, $body);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $collection);

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * @param list<list<string>> $lineTaxes
     * @param list<string>       $documentTaxes
     */
    private function issuedInvoice(array $lineTaxes, array $documentTaxes, ?string $customerId = null): string
    {
        $id = $this->document('invoices', $lineTaxes, $documentTaxes, $customerId);
        $this->postJson($this->companyPath().'/invoices/'.$id.'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $id;
    }

    private function customer(Company $company, string $number): Customer
    {
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($company, $number, self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return $customer;
    }

    private function unitId(string $code): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($unit);

        return $unit->getId()->toRfc4122();
    }

    private function taxId(string $code, ?Company $company = null): string
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, ($company ?? $this->company)->getId());
        self::assertNotNull($tax, $code);

        return $tax->getId()->toRfc4122();
    }

    /** @return array<string, mixed> */
    private function optionsRead(string $options): array
    {
        $this->getJson($this->companyPath().'/'.$options);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('sales@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function notes(): string
    {
        return $this->companyPath().'/delivery-notes';
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function customerRegimePath(string $customerId, string $code): string
    {
        return $this->companyPath().'/customers/'.$customerId.'/tax-regimes/'.$code.'/uses';
    }

    private function regimePath(string $code): string
    {
        return $this->companyPath().'/vat-regimes/'.$code.'/uses';
    }

    private function taxPath(string $taxId): string
    {
        return $this->companyPath().'/tax-components/'.$taxId.'/uses';
    }
}
