<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataHealth\Application\DataFinding;
use App\DataHealth\Application\RunDataChecks;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Contact;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\ContactDetails;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Invoices\Infrastructure\DataHealth\InvoiceDataChecks;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Records\Application\EndDueRemovals;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Infrastructure\ApiPlatform\Output\RecordChangedProblem;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Customers merged into one stay, switched off, pointing at the customer kept: their drafts, contacts, own price lists
 * and settings move to it, while what was sent or issued and the credit they hold keep naming them, as the documents
 * printed them. « Annuler la fusion » puts everything back, until the customer kept has traded since. A customer
 * nothing names is deleted with its contacts and settings.
 */
final class CustomerMergeTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    private Company $company;

    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regimes = static::getContainer()->get(CustomerTaxRegimeRepository::class);
        $standard = $regimes->ofPresetAndCode('TN', 'standard');
        $exempt = $regimes->ofPresetAndCode('TN', 'exempt');
        self::assertNotNull($standard);
        self::assertNotNull($exempt);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        $product = Product::create($this->company, 'VIS-6', new ProductDetails('Vis 6', null, ProductKind::Goods, '0.500'), $piece, null, [], $now);
        $this->em()->persist($product);
        $this->productId = $product->getId()->toRfc4122();
        $matricule = ['matricule_fiscal' => '1234567A/B/M/000'];
        $customers = [
            'C-001' => [new CustomerProfile(CustomerKind::Company, 'Carthage Conseil', identifiers: $matricule, billingAddress: new PostalAddress('12, rue du Lac', null, '1053', 'Tunis', 'TN')), $standard],
            'C-002' => [new CustomerProfile(CustomerKind::Company, 'Carthage Conseil Sfax', identifiers: $matricule), $standard],
            'C-003' => [new CustomerProfile(CustomerKind::Company, 'Carthage'), $standard],
            'C-004' => [new CustomerProfile(CustomerKind::Company, 'Visserie du Sud', identifiers: ['matricule_fiscal' => '7654321B/A/M/000']), $standard],
            'C-005' => [new CustomerProfile(CustomerKind::Individual, 'Sonia Ben Ali'), $standard],
            'C-006' => [new CustomerProfile(CustomerKind::Company, 'Carthage Export'), $exempt],
        ];
        foreach ($customers as $number => [$profile, $regime]) {
            $this->em()->persist(Customer::create($this->company, $number, $profile, null, $regime, [], $now));
        }
        $this->em()->flush();
    }

    /**
     * A document sent before the merge keeps the id of the customer merged away, which is what a screen asks the lists
     * with: they answer as for the customer kept, whose drafts the document may be added to.
     */
    public function testAListAskedForTheCustomerMergedAwayAnswersAsForTheOneKept(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $beside = $this->customerId('C-004');
        $documents = [
            'quotes' => [$this->aQuote($kept), $this->aQuote($merged, sent: true)],
            'delivery-notes' => [$this->aDeliveryNote($kept), $this->aDeliveryNote($merged, validated: true)],
            'invoices' => [$this->anInvoice($kept), $this->anInvoice($merged, issued: true), $this->anInvoice($other, issued: true)],
        ];
        $this->aQuote($beside);
        $this->aDeliveryNote($beside);
        $this->anInvoice($beside);
        $this->merged($kept, [$merged, $other]);

        foreach ($documents as $list => $ids) {
            foreach (['kept' => $kept, 'merged away' => $merged] as $which => $asked) {
                self::assertEqualsCanonicalizing($ids, array_column($this->getJsonList($this->path($list.'?customerId[]='.$asked)), 'id'), "$list, asked for the customer $which");
            }
        }
        self::assertSame([$documents['invoices'][0]], array_column($this->getJsonList($this->path('invoices?status[]=draft&customerId[]='.$merged)), 'id'), 'the draft an accepted quote or a validated note of the customer merged away may be added to');
    }

    /** What a list's selection is checked with names its customer as the list does: the one kept, not a name no list shows. */
    public function testTheCheckOfASelectionNamesTheCustomerKeptAsTheListDoes(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $issued = $this->anInvoice($merged, issued: true);
        $this->merged($kept, [$merged]);

        $this->getJson($this->path('invoices'));
        $listed = array_column($this->jsonList(), 'customerName', 'id');
        $this->postJson($this->path('invoices/bulk-check'), ['action' => 'export', 'ids' => [$issued]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Carthage Conseil', 'Carthage Conseil'], [$listed[$issued] ?? null, array_column($this->arrayAt($this->json(), 'rows'), 'customerName', 'id')[$issued] ?? null]);
    }

    public function testDraftsContactsPriceListsAndSettingsMoveWhileWhatWasSentAndTheCreditKeepTheCustomerMergedAway(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $draftInvoice = $this->anInvoice($merged);
        $issued = $this->anInvoice($merged, issued: true);
        $draftQuote = $this->aQuote($merged);
        $sentQuote = $this->aQuote($merged, sent: true);
        $draftNote = $this->aDeliveryNote($merged);
        $validated = $this->aDeliveryNote($merged, validated: true);
        $keptPrimary = $this->aContact($kept, 'Amel', primary: true);
        $mergedPrimary = $this->aContact($merged, 'Karim', primary: true);
        $priceList = $this->aPriceList($merged);
        $credit = $this->aCreditEntry($merged);
        $this->aSetting($kept, 'credit.limit', '500');
        $this->aSetting($merged, 'credit.limit', '900');
        $this->aSetting($merged, 'document.payment_terms_days', 45);

        $merge = $this->merged($kept, [$merged, $other]);

        self::assertSame(['merge', ['id' => $kept, 'label' => 'C-001 Carthage Conseil']], [$merge['kind'], $merge['kept']]);
        $connection = $this->em()->getConnection();
        foreach ([$merged, $other] as $id) {
            self::assertSame(['merged_into_id' => $kept, 'is_active' => false], $connection->fetchAssociative('SELECT merged_into_id::text AS merged_into_id, is_active FROM customer WHERE id = ?', [$id]));
        }
        self::assertSame([$kept, $merged], [$this->customerOf('invoice', $draftInvoice), $this->customerOf('invoice', $issued)]);
        self::assertSame([$kept, $merged], [$this->customerOf('quote', $draftQuote), $this->customerOf('quote', $sentQuote)]);
        self::assertSame([$kept, $merged], [$this->customerOf('delivery_note', $draftNote), $this->customerOf('delivery_note', $validated)]);
        self::assertSame([$kept, $kept], [$this->customerOf('contact', $keptPrimary), $this->customerOf('contact', $mergedPrimary)]);
        // The customer kept has one first contact: the one that came with the merge is one of its contacts.
        self::assertSame([true, false], [$connection->fetchOne('SELECT is_primary FROM contact WHERE id = ?', [$keptPrimary]), $connection->fetchOne('SELECT is_primary FROM contact WHERE id = ?', [$mergedPrimary])]);
        self::assertSame($kept, $this->customerOf('price_list', $priceList));
        self::assertSame($merged, $this->customerOf('customer_credit_entry', $credit));
        // The customer kept keeps its own credit limit, and takes the payment terms it had none of.
        self::assertSame([['credit.limit', '500'], ['document.payment_terms_days', '45']], $this->settingsOf($kept));
        self::assertSame([], $this->settingsOf($merged));
        self::assertEqualsCanonicalizing([$merged, $other], $connection->fetchFirstColumn("SELECT entity_id::text FROM audit_log WHERE action = 'customer.merged'"));
    }

    /**
     * Where the company chose so, customers that each have a main contact are not merged, rather than the kept one's
     * winning: nothing moves until the person leaves one main contact among them, after which the merge goes through.
     */
    public function testWhereTheCompanyChoseSoCustomersThatEachHaveAMainContactAreNotMerged(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $keptPrimary = $this->aContact($kept, 'Amel', primary: true);
        $mergedPrimary = $this->aContact($merged, 'Karim', primary: true);
        $this->aCompanySetting('customer.merge_main_contact', 'refuse_while_both_have_one');

        $this->postJson($this->path('record-merges'), ['subject' => 'customer', 'keptId' => $kept, 'ids' => [$merged, $other]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_refused', 'reason' => 'main_contacts'], $this->json());
        $connection = $this->em()->getConnection();
        self::assertSame([null, null], [$connection->fetchOne('SELECT merged_into_id FROM customer WHERE id = ?', [$merged]), $connection->fetchOne('SELECT merged_into_id FROM customer WHERE id = ?', [$other])]);
        self::assertSame([$kept, $merged], [$this->customerOf('contact', $keptPrimary), $this->customerOf('contact', $mergedPrimary)]);
        self::assertSame([true, true], [$connection->fetchOne('SELECT is_primary FROM contact WHERE id = ?', [$keptPrimary]), $connection->fetchOne('SELECT is_primary FROM contact WHERE id = ?', [$mergedPrimary])]);

        $connection->executeStatement('UPDATE contact SET is_primary = false WHERE id = ?', [$mergedPrimary]);
        $this->merged($kept, [$merged, $other]);

        self::assertSame([$kept, $kept], [$this->customerOf('contact', $keptPrimary), $this->customerOf('contact', $mergedPrimary)]);
        self::assertSame([true, false], [$connection->fetchOne('SELECT is_primary FROM contact WHERE id = ?', [$keptPrimary]), $connection->fetchOne('SELECT is_primary FROM contact WHERE id = ?', [$mergedPrimary])]);
    }

    /**
     * Whether the company refuses the merge over its main contacts does not depend on the customer kept: the preview
     * says it of each customer holding one, and the merge says it before asking a proof it would refuse anyway.
     */
    public function testARefusalOverMainContactsIsSaidBeforeTheMergeAndBeforeItsProof(): void
    {
        $this->signedIn(prove: false);
        [$kept, $merged, $other] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $this->aContact($kept, 'Amel', primary: true);
        $this->aContact($merged, 'Karim', primary: true);

        $this->getJson($this->path('record-merges/preview?subject=customer&ids[]='.$kept.'&ids[]='.$merged.'&ids[]='.$other));
        self::assertResponseIsSuccessful();
        self::assertSame([[], [], []], \array_map(static fn (mixed $record): mixed => \is_array($record) ? ($record['carries'] ?? null) : null, $this->json()), 'the main contact of the customer kept stays: nothing refuses it');

        $this->aCompanySetting('customer.merge_main_contact', 'refuse_while_both_have_one');
        $this->getJson($this->path('record-merges/preview?subject=customer&ids[]='.$kept.'&ids[]='.$merged.'&ids[]='.$other));
        self::assertResponseIsSuccessful();
        $refused = [['kind' => 'main_contacts', 'params' => []]];
        self::assertSame([$refused, $refused, []], \array_map(static fn (mixed $record): mixed => \is_array($record) ? ($record['carries'] ?? null) : null, $this->json()));

        $this->postJson($this->path('record-merges'), ['subject' => 'customer', 'keptId' => $other, 'ids' => [$kept, $merged]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_refused', 'reason' => 'main_contacts'], $this->json());
    }

    /** The one main contact among the customers merged stays main under either choice, whichever customer brought it. */
    public function testOneMainContactAmongTheCustomersIsMergedUnderEitherChoice(): void
    {
        $this->signedIn();
        foreach (['kept_main_wins' => ['C-001', 'C-002'], 'refuse_while_both_have_one' => ['C-004', 'C-003']] as $choice => [$keptNumber, $mergedNumber]) {
            [$kept, $merged] = [$this->customerId($keptNumber), $this->customerId($mergedNumber)];
            $mergedPrimary = $this->aContact($merged, 'Karim '.$choice, primary: true);
            $this->aCompanySetting('customer.merge_main_contact', $choice);

            $this->merged($kept, [$merged]);

            self::assertSame($kept, $this->customerOf('contact', $mergedPrimary), $choice);
            self::assertTrue($this->em()->getConnection()->fetchOne('SELECT is_primary FROM contact WHERE id = ?', [$mergedPrimary]), $choice);
        }
    }

    public function testADraftNamingACustomerMergedAwayTakesNoNumberUntilItNamesTheCustomerKept(): void
    {
        // A merge moves the drafts, those in the bin as they come back: one that names the customer merged away all the
        // same, put back by the release before this one, would print the duplicate the merge retired.
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $drafts = ['invoice' => $this->anInvoice($merged), 'quote' => $this->aQuote($merged), 'delivery_note' => $this->aDeliveryNote($merged)];
        $this->merged($kept, [$merged]);
        foreach ($drafts as $subject => $id) {
            $this->em()->getConnection()->executeStatement(\sprintf('UPDATE %s SET customer_id = ? WHERE id = ?', $subject), [$merged, $id]);
        }

        $steps = ['invoice' => 'invoices/%s/issue', 'quote' => 'quotes/%s/send', 'delivery_note' => 'delivery-notes/%s/validate'];
        foreach ($steps as $subject => $step) {
            $this->postJson($this->path(\sprintf($step, $drafts[$subject])), null);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $subject);
            $detail = $this->stringAt($this->json(), 'detail');
            self::assertStringStartsWith('customerId:', $detail, $subject);
            self::assertStringContainsString('C-001', $detail, $subject.': the refusal names the customer kept');
            self::assertSame(['draft', $merged], [
                $this->em()->getConnection()->fetchOne(\sprintf('SELECT status FROM %s WHERE id = ?', $subject), [$drafts[$subject]]),
                $this->customerOf($subject, $drafts[$subject]),
            ], $subject.': refused before the series, the draft as it was');
        }
    }

    public function testUndoingTheMergeSwitchesTheCustomersBackOnAndPointsEveryLinkBack(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $this->aContact($kept, 'Amel', primary: true);
        $this->aContact($merged, 'Karim', primary: true);
        $this->aContact($merged, 'Nour', primary: false);
        $this->aPriceList($merged);
        $this->aSetting($kept, 'credit.limit', '500');
        $this->aSetting($merged, 'credit.limit', '900');
        $draft = $this->anInvoice($merged);
        $before = $this->state();

        $merge = $this->merged($kept, [$merged]);
        $this->postJson($this->path('record-removals/'.$this->stringAt($merge, 'id').'/restore'), null);

        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->state());
        self::assertSame($merged, $this->customerOf('invoice', $draft));
        self::assertSame(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'customer.merge_undone' AND entity_id = ?", [$merged]));
    }

    /**
     * A value the merge gave the customer kept and that was changed there since is that customer's own: the undo leaves it,
     * says so, and gives the customer merged away the value it had. One taken off there since goes back the same way.
     */
    public function testAValueChangedOnTheCustomerKeptSinceStaysWithItAndTheOtherFindsItsOwnAgain(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $this->aSetting($merged, 'credit.limit', '900');
        $this->aSetting($merged, 'document.payment_terms_days', 45);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->sendJson('PUT', $this->path('settings/credit.limit'), ['level' => 'customer', 'customerId' => $kept, 'value' => '5000']);
        self::assertResponseIsSuccessful();
        $this->sendJson('DELETE', $this->path('settings/document.payment_terms_days?level=customer&customerId='.$kept));
        self::assertResponseIsSuccessful();
        self::assertSame([['credit.limit', '5000']], $this->settingsOf($kept));

        $this->postJson($this->path("record-removals/$merge/restore"), null);

        self::assertResponseIsSuccessful();
        self::assertSame([['credit.limit', '5000']], $this->settingsOf($kept));
        self::assertSame([['credit.limit', '900'], ['document.payment_terms_days', '45']], $this->settingsOf($merged));
        self::assertSame([['kind' => 'records.merge_values_kept', 'id' => $merge, 'params' => ['table' => 'setting', 'count' => 2]]], $this->effects('records.merge_values_kept'));
    }

    /** A value merged twice over goes back to the customer it came from, though it was changed under the last one kept. */
    public function testAValueChangedAfterASecondMergeStillGoesBackToTheFirstCustomer(): void
    {
        $this->signedIn();
        [$first, $second, $third] = [$this->customerId('C-002'), $this->customerId('C-001'), $this->customerId('C-003')];
        $this->aSetting($first, 'credit.limit', '900');
        $earlier = $this->stringAt($this->merged($second, [$first]), 'id');
        $later = $this->stringAt($this->merged($third, [$second]), 'id');
        $this->sendJson('PUT', $this->path('settings/credit.limit'), ['level' => 'customer', 'customerId' => $third, 'value' => '5000']);
        self::assertResponseIsSuccessful();

        foreach ([$later, $earlier] as $merge) {
            $this->postJson($this->path("record-removals/$merge/restore"), null);
            self::assertResponseIsSuccessful();
        }

        self::assertSame([[['credit.limit', '900']], [], [['credit.limit', '5000']]], [$this->settingsOf($first), $this->settingsOf($second), $this->settingsOf($third)]);
        self::assertSame([], $this->effects('records.merge_values_kept'), 'nothing of the first merge was changed');
    }

    /** Two customers merged into the same one, each with a limit: the first undone, the customer kept has the second's. */
    public function testUndoingTheFirstOfTwoMergesLeavesTheCustomerKeptTheValueOfTheSecond(): void
    {
        $this->signedIn();
        [$kept, $first, $second] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $this->aSetting($first, 'credit.limit', '900');
        $this->aSetting($second, 'credit.limit', '700');
        $merges = [$this->stringAt($this->merged($kept, [$first]), 'id'), $this->stringAt($this->merged($kept, [$second]), 'id')];

        $settings = [];
        foreach ($merges as $merge) {
            $this->postJson($this->path("record-removals/$merge/restore"), null);
            self::assertResponseIsSuccessful();
            $settings[] = \array_map($this->settingsOf(...), [$kept, $first, $second]);
        }

        self::assertSame([
            [[['credit.limit', '700']], [['credit.limit', '900']], []],
            [[], [['credit.limit', '900']], [['credit.limit', '700']]],
        ], $settings);
    }

    /** Once the customer kept was invoiced since, the merge is part of what happened: it is no longer undone. */
    #[DataProvider('proofOrNone')]
    public function testTheMergeIsNotUndoneOnceTheCustomerKeptWasInvoicedSince(bool $proved): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->anInvoice($kept, issued: true);
        if (!$proved) {
            $this->withoutProof(self::PASSWORD);
        }

        $this->postJson($this->path("record-removals/$merge/restore"), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_transacted', 'uses' => [['table' => 'invoice', 'count' => 1]]], $this->json());
        self::assertSame($kept, $this->em()->getConnection()->fetchOne('SELECT merged_into_id::text FROM customer WHERE id = ?', [$merged]));
    }

    /** A draft the merge moved and that was sent since prints the customer kept: the merge is no longer undone. */
    public function testTheMergeIsNotUndoneOnceADraftItMovedWasSent(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $quote = $this->aQuote($merged);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        // issue-shortcut: sent a moment after the merge, stamped on the API's second, which a send through the API cannot place
        $this->em()->getConnection()->executeStatement("UPDATE quote SET status = 'sent', updated_at = CAST(? AS timestamp) WHERE id = ?", [self::apiNow(), $quote]);

        $this->postJson($this->path("record-removals/$merge/restore"), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_transacted', 'uses' => [['table' => 'quote', 'count' => 1]]], $this->json());
    }

    /** Credit the customer kept was given or used since is money moved under the merge: it is no longer undone. */
    public function testTheMergeIsNotUndoneOnceTheCustomerKeptsCreditMovedSince(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $this->aCreditEntry($kept, later: true);

        $this->postJson($this->path("record-removals/$merge/restore"), null);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['error' => 'merge_transacted', 'uses' => [['table' => 'customer_credit_entry', 'count' => 1]]], $this->json());
    }

    /**
     * The credit a customer merged away holds stays its entries and is the customer kept's to spend, one balance over
     * both: the nightly check reads that balance, so credit moved between the two is no balance below zero, while what
     * both together do not hold still is, named by the customer kept.
     */
    public function testTheCreditCheckReadsOneBalanceOverTheCustomerKeptAndTheCustomersMergedIntoIt(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $this->aCreditEntry($merged);
        $this->merged($kept, [$merged]);
        $refunded = function (string $customer, string $amount): void {
            $this->em()->getConnection()->executeStatement(
                "INSERT INTO customer_credit_entry (id, company_id, customer_id, entry_date, kind, amount, created_at) VALUES (?, ?, ?, ?, 'refunded', ?, ?)",
                [Uuid::v7()->toRfc4122(), $this->companyId(), $customer, self::dayOf($this->company), $amount, self::apiNow()],
            );
        };

        $refunded($kept, '-25.000');
        self::assertSame([], $this->creditFindings(), 'the merged-away credit spent by the customer kept');
        $this->aCreditEntry($kept);
        $refunded($merged, '-25.000');
        self::assertSame([], $this->creditFindings(), 'the customer kept\'s credit spent on the customer merged away');

        $refunded($merged, '-1.000');
        self::assertSame(["customer $kept: its balance is below zero"], $this->creditFindings());
    }

    /**
     * Two customers registered under different numbers, taxed under different regimes, or one a company and the other a
     * person, are not one customer, whatever their names say.
     */
    public function testCustomersOfDifferentNumbersRegimesOrKindsAreNotMerged(): void
    {
        $this->signedIn();
        $kept = $this->customerId('C-001');

        foreach (['C-004' => 'identifiers', 'C-006' => 'tax_regime_id', 'C-005' => 'kind'] as $number => $column) {
            $this->postJson($this->path('record-merges'), ['subject' => 'customer', 'keptId' => $kept, 'ids' => [$this->customerId($number)]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertSame(['error' => 'merge_mismatch', 'column' => $column], $this->json(), $number);
        }
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM customer WHERE merged_into_id IS NOT NULL'));
        // The same number, or none on one side, is no mismatch.
        $this->merged($kept, [$this->customerId('C-002'), $this->customerId('C-003')]);
    }

    /** A customer nothing names goes with its contacts and its settings, and comes back with them. */
    public function testACustomerNothingNamesIsDeletedWithItsContactsAndSettings(): void
    {
        $this->signedIn();
        $customer = $this->customerId('C-003');
        $contact = $this->aContact($customer, 'Karim', primary: true);
        $this->aSetting($customer, 'credit.limit', '900');
        $before = $this->state();

        $this->postJson($this->path('record-removals'), ['subject' => 'customer', 'ids' => [$customer]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $connection = $this->em()->getConnection();
        self::assertSame([0, 0], [$connection->fetchOne('SELECT count(*) FROM customer WHERE id = ?', [$customer]), $connection->fetchOne('SELECT count(*) FROM contact WHERE id = ?', [$contact])]);
        self::assertSame([], $this->settingsOf($customer));
        $this->postJson($this->path('record-removals/'.$this->stringAt($this->json(), 'id').'/restore'), null);
        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->state());
    }

    /** A customer a document, a price list or a credit names is kept: deleting it would leave them naming nothing. */
    public function testACustomerSomethingNamesIsNotDeleted(): void
    {
        $this->signedIn();
        [$invoiced, $listed, $credited] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $this->anInvoice($invoiced);
        $this->aPriceList($listed);
        $this->aCreditEntry($credited);

        foreach ([$invoiced => 'invoice', $listed => 'price_list', $credited => 'customer_credit_entry'] as $id => $table) {
            $this->postJson($this->path('record-removals'), ['subject' => 'customer', 'ids' => [$id]]);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertSame('record_used', $this->json()['error'] ?? null, $table);
            self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM customer WHERE id = ?', [$id]));
        }
    }

    /**
     * A customer merged away leaves the list, says which customer it stands for, and is no longer revised, from a screen
     * or a file, as what it was stays as it was merged.
     */
    public function testACustomerMergedAwayIsListedNoMoreAndNotRevised(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $this->merged($kept, [$merged]);

        $this->getJson($this->path('customers'));
        self::assertSame(['C-001', 'C-003', 'C-004', 'C-005', 'C-006'], array_column($this->jsonList(), 'number'));
        $this->getJson($this->path('customers?isActive=false'));
        self::assertSame([], $this->jsonList());
        $this->getJson($this->path("customers/$merged"));
        self::assertSame(['id' => $kept, 'number' => 'C-001', 'name' => 'Carthage Conseil'], $this->json()['mergedInto'] ?? null);
        $this->getJson($this->path("customers/$kept"));
        self::assertNull($this->json()['mergedInto'] ?? null);

        $this->sendJson('PUT', $this->path("customers/$merged"), ['number' => 'C-002', 'kind' => 'company', 'name' => 'Carthage Conseil Sfax II', 'isActive' => true, 'version' => $this->storedVersion('customer', $merged)]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(RecordChangedProblem::TYPE, $this->json()['type'] ?? null);

        $this->importFile($this->path('import-jobs/customers'), 'customers.csv', "number,name,kind\nC-002,Carthage Conseil Sfax II,company\n", ['mode' => 'upsert', 'dryRun' => '0']);
        $this->assertImportStopped();
        $rejected = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($rejected[0] ?? null);
        self::assertSame([2, 'number', 'customer_merged', ['number' => 'C-002', 'kept' => 'C-001']], [$rejected[0]['line'] ?? null, $rejected[0]['column'] ?? null, $rejected[0]['code'] ?? null, $rejected[0]['params'] ?? null]);
        self::assertSame(['Carthage Conseil Sfax', false], [$this->em()->getConnection()->fetchOne('SELECT name FROM customer WHERE id = ?', [$merged]), $this->em()->getConnection()->fetchOne('SELECT is_active FROM customer WHERE id = ?', [$merged])]);
    }

    /**
     * What was issued to a customer merged away is read under the customer kept, in every customer report and in
     * « À surveiller », while the invoice itself keeps naming the customer it was issued to.
     */
    public function testTheReportsAndTheWatchReadTheCustomerKeptWithWhatWasMergedIntoIt(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $issued = [$this->anIssuedLateInvoice($kept), $this->anIssuedLateInvoice($merged), $this->anIssuedLateInvoice($other)];
        $this->merged($kept, [$merged]);
        $today = self::dayOf($this->company);

        $expected = [[$kept, 'Carthage Conseil', 2], [$other, 'Carthage', 1]];
        foreach (['sales-by-customer' => 'documents', 'aged-balance' => 'invoices', 'credit-notes-and-discounts' => 'discounted_invoices', 'withholding-suffered' => 'documents'] as $report => $count) {
            // The aged balance reads today and takes no period.
            $period = 'aged-balance' === $report ? '' : "from=$today&to=$today";
            $this->getJson($this->path("reports/$report?$period"));
            self::assertResponseIsSuccessful();
            $rows = [];
            foreach ($this->arrayAt($this->json(), 'rows') as $row) {
                self::assertIsArray($row);
                $cells = \is_array($row['cells'] ?? null) ? $row['cells'] : [];
                $rows[] = [$row['key'] ?? null, $cells['customer'] ?? null, $cells[$count] ?? null];
            }
            usort($rows, static fn (array $a, array $b): int => $b[2] <=> $a[2]);
            self::assertSame($expected, $rows, "$report reads the customer kept");

            $this->getJson($this->path("reports/$report/documents?$period&row=$kept"));
            self::assertResponseIsSuccessful();
            $documents = array_column($this->arrayAt($this->json(), 'documents'), 'id');
            sort($documents);
            $both = [$issued[0], $issued[1]];
            sort($both);
            self::assertSame($both, $documents, "$report opens what was issued to both");
        }

        $this->getJson($this->path('watch/invoices.late_customer'));
        self::assertResponseIsSuccessful();
        $late = \array_map(static fn (array $row): array => [$row['subjectId'] ?? null, \is_array($row['params'] ?? null) ? [$row['params']['customer'] ?? null, $row['params']['invoices'] ?? null] : null], $this->jsonList());
        // Due the same day, the two customers late read by name.
        self::assertSame([[$other, ['Carthage', 1]], [$kept, ['Carthage Conseil', 2]]], $late);
        $this->getJson($this->path('watch'));
        self::assertResponseIsSuccessful();
        $counts = array_column($this->arrayAt($this->json(), 'subjects'), 'count', 'kind');
        self::assertSame(2, $counts['invoices.late_customer'] ?? null, 'two customers late, not three');
        self::assertSame($merged, $this->em()->getConnection()->fetchOne('SELECT customer_id::text FROM invoice WHERE id = ?', [$issued[1]]), 'the invoice keeps the customer it was issued to');

        // A cheque handed for an invoice of the customer merged away falls due as the customer kept's.
        $this->em()->getConnection()->executeStatement(
            "INSERT INTO payment_instrument (id, invoice_id, company_id, kind, amount, due_on, bank, number, status, created_at, updated_at)
             VALUES (?, ?, ?, 'check', '1.000', ?, '', 'CHQ-1', 'held', ?, ?)",
            [Uuid::v7()->toRfc4122(), $issued[1], $this->companyId(), self::dayOf($this->company), self::apiNow(), self::apiNow()],
        );
        $this->getJson($this->path('watch/invoices.instruments_due'));
        self::assertResponseIsSuccessful();
        self::assertSame([[$issued[1], 'Carthage Conseil']], \array_map(static fn (array $row): array => [$row['subjectId'] ?? null, \is_array($row['params'] ?? null) ? $row['params']['customer'] ?? null : null], $this->jsonList()));

        // What was paid beyond an invoice of the customer merged away is taken from the customer kept.
        $this->em()->getConnection()->executeStatement('UPDATE customer_credit_entry SET invoice_id = ? WHERE id = ?', [$issued[1], $this->aCreditEntry($merged)]);
        $this->getJson($this->path("reports/takings/documents?from=$today&to=$today&row=d0"));
        self::assertResponseIsSuccessful();
        self::assertSame([[$issued[1], 'Carthage Conseil']], \array_map(static fn (mixed $document): array => \is_array($document) ? [$document['id'] ?? null, $document['party'] ?? null] : [], $this->arrayAt($this->json(), 'documents')));
    }

    /** @return iterable<string, array{string, string, string}> a list, its status chips, and the act that gives one of its drafts its number */
    public static function documentLists(): iterable
    {
        yield 'invoices' => ['invoices', 'invoice-status-counts', 'issue'];
        yield 'quotes' => ['quotes', 'quote-status-counts', 'send'];
        yield 'delivery notes' => ['delivery-notes', 'delivery-note-status-counts', 'validate'];
    }

    /**
     * Each documents list finds a document by the customer name it shows as well as by the one the document kept when it
     * was issued, sent or validated: the customer kept for one merged away, a customer renamed by its name now, and a
     * draft, which keeps no name yet, by its customer's. Its status chips count what it finds.
     */
    #[DataProvider('documentLists')]
    public function testDocumentsAreFoundByTheCustomerNameTheListShows(string $list, string $counts, string $act): void
    {
        $this->signedIn();
        [$kept, $merged, $renamed] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-004')];
        // Issued for real, so each document keeps its customer's name as it was that day.
        foreach (['C-002', 'C-004'] as $number) {
            $customer = $this->em()->find(Customer::class, Uuid::fromString($this->customerId($number)));
            self::assertNotNull($customer);
            $profile = $customer->getProfile();
            $customer->revise($number, new CustomerProfile($profile->kind, $profile->name, identifiers: $profile->identifiers, billingAddress: new PostalAddress('12, rue du Lac', null, '1053', 'Tunis', 'TN')), null, $customer->getTaxRegime(), [], true, self::heldNow());
        }
        $this->em()->flush();
        $drafted = fn (string $customer): string => match ($list) {
            'invoices' => $this->anInvoice($customer),
            'quotes' => $this->aQuote($customer),
            default => $this->aDeliveryNote($customer),
        };
        $issued = function (string $customer) use ($drafted, $list, $act): string {
            $id = $drafted($customer);
            $this->postJson($this->path("$list/$id/$act"), null);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

            return $id;
        };
        $draft = $drafted($renamed);
        self::assertSame([$draft], $this->documentsFound($list, 'visserie'));
        self::assertSame(1, $this->documentsCounted($counts, 'visserie'));

        // Issued, so the document of the customer merged away still names it: a merge moves a draft to the customer kept.
        [$sfax, $sud] = [$issued($merged), $issued($renamed)];
        $this->merged($kept, [$merged]);
        // The customer merged away is now « Comptoir Sfax », a name no screen shows, as its documents show the one kept.
        foreach ([$kept => 'Quincaillerie Nord', $renamed => 'Atlas Boulonnerie', $merged => 'Comptoir Sfax'] as $id => $name) {
            $this->em()->getConnection()->executeStatement('UPDATE customer SET name = ? WHERE id = ?', [$name, $id]);
        }

        $both = [$draft, $sud];
        sort($both);
        self::assertSame($both, $this->documentsFound($list, 'atlas'));
        self::assertSame([$sfax], $this->documentsFound($list, 'quincaillerie'));
        self::assertSame([], $this->documentsFound($list, 'comptoir'));
        self::assertSame([$sud], $this->documentsFound($list, 'visserie du sud'), 'by the name it was issued to as well');
        self::assertSame([$sfax], $this->documentsFound($list, 'carthage conseil sfax'), 'by the name it was issued to as well');
        self::assertSame([1, 2, 0], [$this->documentsCounted($counts, 'quincaillerie'), $this->documentsCounted($counts, 'atlas'), $this->documentsCounted($counts, 'comptoir')]);
    }

    /** @return list<string> the ids of the documents a list finds for these words, sorted */
    private function documentsFound(string $list, string $words): array
    {
        $this->getJson($this->path($list.'?q='.rawurlencode($words)));
        self::assertResponseIsSuccessful();
        $ids = \array_map(fn (array $row): string => $this->stringAt($row, 'id'), $this->jsonList());
        sort($ids);

        return $ids;
    }

    /** How many documents a list's status chips count for these words, all statuses together. */
    private function documentsCounted(string $counts, string $words): mixed
    {
        $this->getJson($this->path($counts.'?q='.rawurlencode($words)));
        self::assertResponseIsSuccessful();

        return $this->json()['all'] ?? null;
    }

    /**
     * The lists narrowed to the customer kept show what stays with the customer merged away too, named and sorted as the
     * customer kept, while each document still names the customer it was made out to.
     */
    public function testTheListsNarrowedToTheCustomerKeptShowWhatStayedWithTheOneMergedAway(): void
    {
        $this->signedIn();
        [$kept, $merged, $other] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        // A name sorting before every other, so a list sorted by the name recorded would put it first.
        $this->em()->getConnection()->executeStatement("UPDATE customer SET name = 'Abidi' WHERE id = ?", [$merged]);
        $invoices = [$this->anIssuedLateInvoice($kept), $this->anIssuedLateInvoice($merged), $this->anIssuedLateInvoice($other)];
        $quote = $this->aQuote($merged, sent: true);
        $note = $this->aDeliveryNote($merged, validated: true);
        [$otherQuote, $otherNote] = [$this->aQuote($other, sent: true), $this->aDeliveryNote($other, validated: true)];
        $this->em()->getConnection()->executeStatement(
            "INSERT INTO payment_instrument (id, invoice_id, company_id, kind, amount, due_on, bank, number, status, created_at, updated_at)
             VALUES (?, ?, ?, 'check', '1.000', ?, '', 'CHQ-1', 'held', ?, ?)",
            [Uuid::v7()->toRfc4122(), $invoices[1], $this->companyId(), self::dayOf($this->company), self::apiNow(), self::apiNow()],
        );
        $this->merged($kept, [$merged]);

        $this->getJson($this->path('invoices?customerId='.$kept.'&order[number]=asc'));
        $rows = \array_map(static fn (array $row): array => [$row['id'] ?? null, $row['customerId'] ?? null, $row['customerName'] ?? null], $this->jsonList());
        $expected = [[$invoices[0], $kept, 'Carthage Conseil'], [$invoices[1], $merged, 'Carthage Conseil']];
        usort($rows, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        usort($expected, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        self::assertSame($expected, $rows, 'invoices');
        $this->getJson($this->path('quotes?customerId='.$kept));
        self::assertSame([[$quote, $merged, 'Carthage Conseil']], \array_map(static fn (array $row): array => [$row['id'] ?? null, $row['customerId'] ?? null, $row['customerName'] ?? null], $this->jsonList()), 'quotes');
        $this->getJson($this->path('delivery-notes?customerId='.$kept));
        self::assertSame([[$note, $merged, 'Carthage Conseil']], \array_map(static fn (array $row): array => [$row['id'] ?? null, $row['customerId'] ?? null, $row['customerName'] ?? null], $this->jsonList()), 'delivery notes');
        $this->getJson($this->path('instruments?customerId='.$kept));
        self::assertSame(['Carthage Conseil'], array_column($this->jsonList(), 'customerName'), 'instruments');

        // Sorted by the name shown: « Carthage » before « Carthage Conseil », where « Abidi », the name recorded, would come first.
        foreach (['invoices' => $invoices[2], 'quotes' => $otherQuote, 'delivery-notes' => $otherNote] as $list => $first) {
            $this->getJson($this->path("$list?order[customer]=asc"));
            self::assertSame($first, array_column($this->jsonList(), 'id')[0] ?? null, $list);
        }

        // The customer's account counts what is overdue on the invoices of the customer merged into it.
        $this->getJson($this->path("customers/$kept/account"));
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['overdueCount'] ?? null);
    }

    /**
     * The customer kept answers for what the customer merged into it owes and holds: its account, its credit balance and
     * its statement take in both, asked by either id, so a merge never splits what one customer owes in two.
     */
    public function testTheAccountOfTheCustomerKeptTakesInWhatWasMergedIntoIt(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        // Each invoice comes to 12 less the 1 the customer withholds; each customer holds 25 paid beyond an invoice, and a
        // credit note gave back 5 of what was paid on the invoice of the customer merged away.
        $this->anIssuedLateInvoice($kept);
        $owedByMerged = $this->anIssuedLateInvoice($merged);
        $this->aCreditEntry($kept);
        $this->aCreditEntry($merged);
        $this->em()->getConnection()->executeStatement("UPDATE customer_credit_entry SET kind = 'credited', amount = '5.000', invoice_id = ? WHERE id = ?", [$owedByMerged, $this->aCreditEntry($merged)]);
        $note = $this->aDeliveryNote($merged, validated: true);
        $this->merged($kept, [$merged]);
        $this->aSetting($kept, 'credit.limit', '20');

        // A delivery to the customer merged away weighs what the customer kept owes, 27 less the 55 it holds, against
        // the limit of the customer kept.
        $this->getJson($this->path("delivery-notes/$note/credit"));
        self::assertResponseIsSuccessful();
        self::assertSame(['20.000', '-28.000'], [$this->json()['limit'] ?? null, $this->json()['owed'] ?? null], 'the delivery\'s credit check');

        foreach ([$kept, $merged] as $asked) {
            $this->getJson($this->path("customers/$asked/credit-balance"));
            self::assertResponseIsSuccessful();
            self::assertSame('55.000', $this->json()['balance'] ?? null, 'the credit balance');
            $this->getJson($this->path("customers/$asked/account"));
            self::assertResponseIsSuccessful();
            $account = $this->json();
            self::assertSame(['27.000', '55.000', 2], [$account['balance'] ?? null, $account['onAccount'] ?? null, $account['overdueCount'] ?? null], 'the account');
            $this->getJson($this->path("customers/$asked/statement"));
            self::assertResponseIsSuccessful();
            $statement = $this->json();
            self::assertSame(['Carthage Conseil', '27.000'], [$statement['customerName'] ?? null, $statement['closingBalance'] ?? null], 'the statement');
        }
    }

    /** Credit held by the customer kept pays an invoice made out to the customer merged into it, and the reverse. */
    public function testTheCreditOfTheCustomerKeptPaysWhatTheOneMergedAwayOwes(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $owedByMerged = $this->anIssuedLateInvoice($merged);
        $owedByKept = $this->anIssuedLateInvoice($kept);
        $this->aCreditEntry($kept);
        $this->aCreditEntry($merged);
        $this->merged($kept, [$merged]);

        $this->postJson($this->path("invoices/$owedByMerged/apply-credit"), ['amount' => '11']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->postJson($this->path("invoices/$owedByKept/apply-credit"), ['amount' => '11']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->getJson($this->path("customers/$kept/credit-balance"));
        self::assertSame('28.000', $this->json()['balance'] ?? null, '50 held, 22 applied');
    }

    /**
     * What stayed with the customer merged away, a validated delivery note or a quote it accepted, is invoiced to the
     * customer kept, beside what is the kept customer's own, and a copy of one of its invoices is drafted for the customer
     * kept: a new document is never made out to a customer switched off.
     */
    public function testWhatStayedWithTheCustomerMergedAwayIsInvoicedToTheCustomerKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $noteOfMerged = $this->aDeliveryNote($merged, validated: true);
        $noteOfKept = $this->aDeliveryNote($kept, validated: true);
        $laterNoteOfMerged = $this->aDeliveryNote($merged, validated: true);
        $quote = $this->aQuote($merged, sent: true);
        $quoteAdded = $this->aQuote($merged, sent: true);
        $quoteWithDeposit = $this->aQuote($merged, sent: true);
        $issued = $this->anInvoice($merged, issued: true);
        $this->merged($kept, [$merged]);
        $this->aSetting($kept, 'document.language', 'en');
        // issue-shortcut: three quotes accepted with numbers in one step, the merge reading only their state
        $this->em()->getConnection()->executeStatement("UPDATE quote SET status = 'accepted', number = 'DEV-' || right(id::text, 12) WHERE id IN (?, ?, ?)", [$quote, $quoteAdded, $quoteWithDeposit]);

        $this->postJson($this->path('invoices/from-delivery-notes/check'), ['deliveryNoteIds' => [$noteOfMerged, $noteOfKept]]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(
            [['included', null, 'Carthage Conseil'], ['included', null, 'Carthage Conseil']],
            \array_map(static fn (mixed $row): array => \is_array($row) ? [$row['outcome'] ?? null, $row['reason'] ?? null, $row['customerName'] ?? null] : [], $this->arrayAt($this->json(), 'rows')),
            'the preview',
        );
        $this->postJson($this->path('invoices/from-delivery-notes'), ['deliveryNoteIds' => [$noteOfMerged, $noteOfKept]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $draft = $this->stringAt($this->json(), 'id');
        self::assertSame($kept, $this->customerOf('invoice', $draft), 'the invoice drafted from the notes');

        $this->postJson($this->path('invoices/from-delivery-notes/check'), ['deliveryNoteIds' => [$laterNoteOfMerged], 'invoiceId' => $draft]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([['included', null]], \array_map(static fn (mixed $row): array => \is_array($row) ? [$row['outcome'] ?? null, $row['reason'] ?? null] : [], $this->arrayAt($this->json(), 'rows')), 'the preview of adding to the draft');
        $this->postJson($this->path("invoices/$draft/delivery-notes"), ['deliveryNoteIds' => [$laterNoteOfMerged]]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $this->postJson($this->path("quotes/$quote/invoice"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame($kept, $this->customerOf('invoice', $this->stringAt($this->json(), 'invoiceId')), 'the invoice of the quote');
        $this->postJson($this->path("quotes/$quoteAdded/invoices/$draft"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        // A deposit is worded in the documents' language of the customer kept, which the merge handed its settings to.
        $this->postJson($this->path("quotes/$quoteWithDeposit/deposit-invoices"), ['depositPercentage' => '10', 'depositAmount' => null]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(
            [[$kept, '10% deposit on quote DEV-'.substr($quoteWithDeposit, -12)]],
            $this->em()->getConnection()->fetchAllNumeric('SELECT i.customer_id::text, l.description FROM invoice i JOIN invoice_line l ON l.invoice_id = i.id WHERE i.quote_id = ? AND i.deposit', [$quoteWithDeposit]),
            'the deposit invoice',
        );
        // Issued, it is given back on the invoice of the whole quote, in the same language.
        $deposit = $this->em()->getConnection()->fetchOne('SELECT id::text FROM invoice WHERE quote_id = ? AND deposit', [$quoteWithDeposit]);
        self::assertIsString($deposit);
        $this->postJson($this->path("invoices/$deposit/issue"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $issuedDeposit = $this->json();
        $this->postJson($this->path("quotes/$quoteWithDeposit/invoice"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertContains(
            \sprintf('Deposit already invoiced: invoice %s of %s', $this->stringAt($issuedDeposit, 'number'), new \DateTimeImmutable($this->stringAt($issuedDeposit, 'issueDate'))->format('d/m/Y')),
            $this->em()->getConnection()->fetchFirstColumn('SELECT description FROM invoice_line WHERE invoice_id = ?', [$this->stringAt($this->json(), 'invoiceId')]),
            'the deposit given back',
        );

        $this->postJson($this->path("invoices/$issued/duplicate"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame($kept, $this->customerOf('invoice', $this->stringAt($this->json(), 'id')), 'the copy');
        self::assertSame($merged, $this->customerOf('invoice', $issued), 'the invoice copied stays with the customer merged away');
    }

    /**
     * A deposit issued before the merge stays on the customer it printed, and is still given back to the customer kept:
     * on the invoice of its quote, on an open draft of the customer kept, and on a final draft the merge itself moved.
     */
    public function testADepositIssuedToTheCustomerMergedAwayIsGivenBackToTheCustomerKept(): void
    {
        $this->signedIn();
        [$kept, $merged, $stranger] = [$this->customerId('C-002'), $this->customerId('C-001'), $this->customerId('C-003')];
        $quotes = [$this->aQuote($merged, sent: true), $this->aQuote($merged, sent: true), $this->aQuote($merged, sent: true)];
        // issue-shortcut: three quotes accepted with numbers in one step, the merge reading only their state
        $this->em()->getConnection()->executeStatement("UPDATE quote SET status = 'accepted', number = 'DEV-' || right(id::text, 12) WHERE id IN (?, ?, ?)", $quotes);
        $deposits = [];
        foreach ($quotes as $quote) {
            $this->postJson($this->path("quotes/$quote/deposit-invoices"), ['depositPercentage' => '10', 'depositAmount' => null]);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
            $deposit = $this->em()->getConnection()->fetchOne('SELECT id::text FROM invoice WHERE quote_id = ? AND deposit', [$quote]);
            self::assertIsString($deposit);
            $this->postJson($this->path("invoices/$deposit/issue"), null);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
            $deposits[] = $deposit;
        }
        [$whole, $added, $drafted] = $quotes;
        $this->postJson($this->path("quotes/$drafted/invoice"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $final = $this->stringAt($this->json(), 'invoiceId');
        $this->merged($kept, [$merged]);
        self::assertSame([$merged, $kept], [$this->customerOf('invoice', $deposits[2]), $this->customerOf('invoice', $final)], 'the deposit stays, its final draft moves');

        $this->postJson($this->path("quotes/$whole/invoice"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $invoice = $this->stringAt($this->json(), 'invoiceId');
        self::assertSame([$kept, 1], [$this->customerOf('invoice', $invoice), $this->givingBack($invoice, $deposits[0])]);
        $draft = $this->anInvoice($kept);
        $this->postJson($this->path("quotes/$added/invoices/$draft"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(1, $this->givingBack($draft, $deposits[1]));

        $this->getJson($this->path("invoices/$final"));
        $read = $this->json();
        $lines = \array_map(static fn (mixed $line): array => \is_array($line) ? array_intersect_key($line, array_flip(['productId', 'description', 'quantity', 'unitId', 'unitPriceNet', 'discountRate', 'taxComponentIds', 'deductsInvoiceId'])) : [], $this->arrayAt($read, 'lines'));
        $body = ['version' => $read['version'], 'customerId' => $kept, 'establishmentId' => $read['establishmentId'], 'notesPrinted' => 'Merci', 'documentTaxComponentIds' => $read['documentTaxComponentIds'], 'lines' => $lines];
        $this->sendJson('PUT', $this->path("invoices/$final"), $body);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(1, $this->givingBack($final, $deposits[2]));

        // Another customer's deposit is refused as it was.
        $this->sendJson('PUT', $this->path("invoices/$final"), ['version' => $this->json()['version'], 'customerId' => $stranger] + $body);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('deposit_other_customer', $this->refusalOf('lines[1].deductsInvoiceId')[0]);
    }

    /** How many lines of the invoice give the deposit back. */
    private function givingBack(string $invoice, string $deposit): int
    {
        $lines = $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM invoice_line WHERE invoice_id = ? AND deducts_invoice_id = ?', [$invoice, $deposit]);
        self::assertIsInt($lines);

        return $lines;
    }

    /**
     * What is asked by the address of the customer merged away, its settings, contacts and prices, is the customer kept's,
     * which the merge handed them to; a new record naming it is refused, as a picker never offers it.
     */
    public function testWhatIsAskedThroughTheCustomerMergedAwayIsTheCustomerKepts(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $this->postJson($this->path('price-lists'), ['name' => 'Sfax', 'customerId' => $merged, 'items' => [['productId' => $this->productId, 'minQuantity' => '1', 'unitPriceNet' => '0.4']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $movedContact = $this->aContact($merged, 'Trabelsi', true);
        $model = $this->anInvoice($merged, issued: true);
        $this->merged($kept, [$merged]);
        $this->aSetting($kept, 'document.payment_terms_days', 45);

        $this->getJson($this->path("products/{$this->productId}/price?customerId=$merged"));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(['0.4000', 'Sfax'], [$this->json()['unitPriceNet'] ?? null, $this->json()['priceListName'] ?? null], 'the price list moved to the customer kept');

        $terms = fn (string $customer): mixed => array_column($this->getJsonList($this->path("settings?chain=parties&customerId=$customer")), null, 'key')['document.payment_terms_days']['value'] ?? null;
        self::assertSame(45, $terms($merged), 'the settings read are the customer kept\'s');
        $this->sendJson('PUT', $this->path('settings/document.payment_terms_days'), ['level' => 'customer', 'customerId' => $merged, 'value' => 60]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(60, $terms($kept), 'and written there');

        self::assertSame([$movedContact], array_column($this->getJsonList($this->path("customers/$merged/contacts")), 'id'), 'the contacts are the customer kept\'s');
        $this->postJson($this->path("customers/$merged/contacts"), ['firstName' => 'Leila', 'isPrimary' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $added = $this->stringAt($this->json(), 'id');
        self::assertSame($kept, $this->customerOf('contact', $added), 'a contact added is the customer kept\'s');
        $this->sendJson('PUT', $this->path("customers/$merged/contacts/$added"), ['firstName' => 'Leila', 'isPrimary' => true, 'version' => $this->storedVersion('contact', $added)]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $primary = fn (): array => $this->em()->getConnection()->fetchFirstColumn('SELECT id::text FROM contact WHERE customer_id = ? AND is_primary', [$kept]);
        self::assertSame([$added], $primary(), 'the contact made the main one takes over from the customer kept\'s');
        $this->postJson($this->path('record-removals'), ['subject' => 'contact', 'ids' => [$added]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        self::assertSame([$movedContact], $primary(), 'and hands it back when removed');

        $this->postJson($this->path('price-lists'), ['name' => 'Sfax 2', 'customerId' => $merged, 'items' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('customerId: The customer C-002 was merged into C-001', $this->stringAt($this->json(), 'detail'));
        $line = [['productId' => $this->productId, 'quantity' => '1']];
        foreach (['invoices' => ['supplyDate' => null, 'paymentTermsDays' => null, 'discountAmount' => null, 'documentTaxComponentIds' => null], 'quotes' => ['discountAmount' => null], 'delivery-notes' => ['deliveryDate' => null]] as $documents => $more) {
            $this->postJson($this->path($documents), ['customerId' => $merged, 'establishmentId' => null, 'customerReference' => null, 'notesInternal' => null, 'lines' => $line, ...$more]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $documents);
            self::assertStringContainsString('The customer C-002 was merged into C-001', $this->stringAt($this->json(), 'detail'), $documents);
        }

        $this->postJson($this->path('recurring-invoices'), ['modelInvoiceId' => $model, 'unit' => 'month', 'every' => 1, 'anchor' => 'date', 'monthDay' => 1, 'startsOn' => self::dayOf($this->company, 'first day of next month'), 'endsOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        self::assertSame('Carthage Conseil', $this->json()['customerName'] ?? null, 'a recurring invoice of its model is drafted for the customer kept');
    }

    /**
     * What was sent to the customer merged away still names it, while its contacts went to the customer kept: whoever
     * received it is picked among those, and named by one of them.
     */
    public function testWhoReceivedWhatStayedWithTheCustomerMergedAwayIsPickedAmongTheContactsItHandedOver(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $contact = $this->aContact($merged, 'Trabelsi', true);
        $quote = $this->aQuote($merged);
        $this->postJson($this->path("quotes/$quote/send"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->merged($kept, [$merged]);
        self::assertSame([$merged, $kept], [$this->customerOf('quote', $quote), $this->customerOf('contact', $contact)]);

        foreach (['quote-options', 'delivery-note-options', 'invoice-options'] as $options) {
            $this->getJson($this->path("$options/customers/$merged/receivers"));
            self::assertResponseIsSuccessful($options);
            self::assertStringContainsString($contact, (string) $this->client->getResponse()->getContent(), "$options offers the contact moved to the customer kept");
        }
        $this->postJson($this->path("quotes/$quote/accept"), ['receivedBy' => ['contactId' => $contact]]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(['name' => 'Trabelsi', 'contactId' => $contact], $this->json()['receivedBy'] ?? null);
    }

    /**
     * The group of a customer merged away holds nobody a person can see or move: it reads empty and is deleted, and once
     * both are undone the customer is in it again.
     */
    public function testAGroupWhoseOnlyCustomerWasMergedAwayIsEmptyAndDeleted(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $this->postJson($this->path('customer-groups'), ['name' => 'Revendeurs', 'description' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $group = $this->stringAt($this->json(), 'id');
        $this->em()->getConnection()->update('customer', ['customer_group_id' => $group], ['id' => $merged]);
        $groupOf = fn (): mixed => $this->em()->getConnection()->fetchOne('SELECT customer_group_id::text FROM customer WHERE id = ?', [$merged]);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');

        self::assertSame([0], array_column($this->getJsonList($this->path('customer-groups')), 'customerCount'));
        $removal = $this->deleted('customer_group', $group);
        self::assertNull($groupOf());

        $this->restored($merge);
        self::assertNull($groupOf(), 'its group is still deleted');
        $this->restored($removal);
        self::assertSame($group, $groupOf());
    }

    /** @return list<array<string, mixed>> */
    private function getJsonList(string $path): array
    {
        $this->getJson($path);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return $this->jsonList();
    }

    /**
     * A credit note names its invoice's customer, and an issued invoice stays with the customer merged away: a credit
     * note still a draft at the merge stays there with it, so that issued it corrects its invoice for the customer that
     * invoice printed, as one drafted after the merge does.
     */
    public function testACreditNoteDraftStaysWithTheCustomerOfTheInvoiceItCorrects(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $draftInvoice = $this->anInvoice($merged);
        $issued = $this->anInvoice($merged, issued: true);
        $this->postJson($this->path("invoices/$issued/credit-notes"), ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $creditNote = $this->stringAt($this->json(), 'id');

        $preview = $this->getJsonList($this->path('record-merges/preview?subject=customer&ids[]='.$merged));
        self::assertSame([['table' => 'invoice', 'count' => 1]], $preview[0]['moves'] ?? null, 'the draft invoice alone moves');
        self::assertSame([['table' => 'invoice', 'count' => 2]], $preview[0]['stays'] ?? null, 'the issued invoice and its credit note stay');

        $this->merged($kept, [$merged]);

        self::assertSame([$kept, $merged, $merged], [$this->customerOf('invoice', $draftInvoice), $this->customerOf('invoice', $issued), $this->customerOf('invoice', $creditNote)]);
    }

    /** Before anything runs, the screen says what each customer would hand over and what would stay with it. */
    public function testThePreviewSaysWhatMovesAndWhatStays(): void
    {
        $this->signedIn();
        $merged = $this->customerId('C-002');
        $this->anInvoice($merged);
        $this->anInvoice($merged, issued: true);
        $this->aContact($merged, 'Karim', primary: true);
        $this->aPriceList($merged);
        $this->aCreditEntry($merged);

        $this->getJson($this->path('record-merges/preview?subject=customer&ids[]='.$merged));

        self::assertResponseIsSuccessful();
        self::assertSame([[
            'id' => $merged,
            'label' => 'C-002 Carthage Conseil Sfax',
            'moves' => [['table' => 'contact', 'count' => 1], ['table' => 'invoice', 'count' => 1], ['table' => 'price_list', 'count' => 1]],
            'stays' => [['table' => 'customer_credit_entry', 'count' => 1], ['table' => 'invoice', 'count' => 1]],
            'carries' => [],
        ]], $this->json());
    }

    public function testMergingCustomersTakesWritingThemAndAProofGivenAgain(): void
    {
        $this->signedIn(prove: false);
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];

        $this->postJson($this->path('record-merges'), ['subject' => 'customer', 'keptId' => $kept, 'ids' => [$merged]]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->json()['error'] ?? null);

        $this->createUser('reader@twes.local', self::PASSWORD, $this->em()->find(Company::class, $this->company->getId()) ?? $this->company, ['company.read', 'customer.read'], 'reader');
        $this->login('reader@twes.local', self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson($this->path('record-merges'), ['subject' => 'customer', 'keptId' => $kept, 'ids' => [$merged]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM customer WHERE merged_into_id IS NOT NULL'));
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $connection = $this->em()->getConnection();

        return [
            'customers' => $connection->fetchAllAssociative('SELECT id::text, number, merged_into_id::text, is_active FROM customer WHERE company_id = ? ORDER BY number', [$this->companyId()]),
            'contacts' => $connection->fetchAllAssociative('SELECT id::text, customer_id::text, is_primary, last_name FROM contact WHERE company_id = ? ORDER BY id', [$this->companyId()]),
            'price_lists' => $connection->fetchAllAssociative('SELECT id::text, customer_id::text FROM price_list WHERE company_id = ? ORDER BY id', [$this->companyId()]),
            'settings' => $connection->fetchAllAssociative("SELECT level_id, key, value::text FROM setting WHERE company_id = ? AND level = 'customer' ORDER BY level_id, key", [$this->companyId()]),
        ];
    }

    /** @return list<array{0: string, 1: string}> key and value of each setting kept at the customer's level */
    private function settingsOf(string $customer): array
    {
        return \array_map(
            static fn (array $row): array => [\is_string($row['key']) ? $row['key'] : '', trim(\is_string($row['value']) ? $row['value'] : '', '"')],
            $this->em()->getConnection()->fetchAllAssociative("SELECT key, value::text AS value FROM setting WHERE level = 'customer' AND level_id = ? ORDER BY key", [$this->companyId().'/'.$customer]),
        );
    }

    /**
     * What was deleted before the merge comes back under the customer kept, as the merge moved the rest, and says so;
     * undoing the merge takes it back with the others, each time another version for whoever has it open.
     */
    #[DataProvider('movedAndDeletable')]
    public function testWhatWasDeletedBeforeTheMergeComesBackUnderTheCustomerKeptAndGoesBackWithTheMergesUndo(string $subject): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $id = $this->ofCustomer($subject, $merged);
        $version = $this->storedVersion($subject, $id);
        $removal = $this->deleted($subject, $id);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');

        $this->restored($removal);

        self::assertSame([['kind' => 'records.followed_merge', 'id' => $removal, 'params' => ['table' => $subject, 'count' => 1]]], $this->effects('records.followed_merge'));
        self::assertSame([$kept, $version + 1], [$this->customerOf($subject, $id), $this->storedVersion($subject, $id)]);

        $this->restored($merge);

        self::assertSame([$merged, $version + 2], [$this->customerOf($subject, $id), $this->storedVersion($subject, $id)]);
    }

    /** Merged twice on, it follows both, and each undo takes it one customer back. */
    public function testWhatWasDeletedBeforeTwoMergesFollowsBothAndComesBackOneAtATime(): void
    {
        $this->signedIn();
        [$last, $between, $first] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $draft = $this->anInvoice($first);
        $removal = $this->deleted('invoice', $draft);
        $merges = [$this->stringAt($this->merged($between, [$first]), 'id'), $this->stringAt($this->merged($last, [$between]), 'id')];

        $this->restored($removal);
        self::assertSame($last, $this->customerOf('invoice', $draft));

        $this->restored($merges[1]);
        self::assertSame($between, $this->customerOf('invoice', $draft));
        $this->restored($merges[0]);
        self::assertSame($first, $this->customerOf('invoice', $draft));
    }

    /** Once the first of two merges is final, the second's undo still takes the draft back to the customer between. */
    public function testWhatWasDeletedBeforeAMergeSinceFinalFollowsItAndTheNextOneStillComesUndone(): void
    {
        $this->signedIn();
        [$last, $between, $first] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $draft = $this->anInvoice($first);
        $removal = $this->deleted('invoice', $draft);
        $final = $this->stringAt($this->merged($between, [$first]), 'id');
        $this->em()->getConnection()->executeStatement("UPDATE record_removal SET effective_at = effective_at - interval '25 hours' WHERE id = ?", [$final]);
        self::assertSame(1, static::getContainer()->get(EndDueRemovals::class)->handle());
        $merge = $this->stringAt($this->merged($last, [$between]), 'id');

        $this->restored($removal);
        self::assertSame($last, $this->customerOf('invoice', $draft));

        $this->restored($merge);
        self::assertSame($between, $this->customerOf('invoice', $draft));
    }

    /** A draft credit note corrects its invoice, which stays with the customer it was issued to: so does the note. */
    public function testADraftCreditNoteDeletedBeforeTheMergeStaysWithTheCustomerOfItsInvoice(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $invoice = $this->anInvoice($merged, issued: true);
        $this->postJson($this->path("invoices/$invoice/credit-notes"), ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $note = $this->stringAt($this->json(), 'id');
        $removal = $this->deleted('invoice', $note);
        $this->merged($kept, [$merged]);

        $this->restored($removal);

        self::assertSame([$merged, []], [$this->customerOf('invoice', $note), $this->effects('records.followed_merge')]);
    }

    /** The main contact of the customer merged away joins the customer kept beside its main one, which keeps the role. */
    public function testAMainContactDeletedBeforeTheMergeComesBackBesideTheMainOneOfTheCustomerKept(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $this->aContact($kept, 'Amel', primary: true);
        $karim = $this->aContact($merged, 'Karim', primary: true);
        $removal = $this->deleted('contact', $karim);
        $this->merged($kept, [$merged]);

        $this->restored($removal);

        self::assertSame([$kept, ['Amel']], [$this->customerOf('contact', $karim), $this->mainContactsOf($kept)]);
        self::assertSame([['kind' => 'customers.main_contact_kept', 'id' => $removal, 'params' => ['count' => 1]]], $this->effects('customers.main_contact_kept'));
    }

    /**
     * What a merge moved and was deleted before the merge was undone is, in the bin, the merged customer's again: put
     * back, it comes back under the customer it was taken from, never under the one the merge had kept.
     */
    #[DataProvider('movedAndDeletable')]
    public function testWhatAMergeMovedAndWasDeletedComesBackUnderItsOwnCustomerOnceTheMergeIsUndone(string $subject): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $id = $this->ofCustomer($subject, $merged);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $version = $this->storedVersion($subject, $id);
        $removal = $this->deleted($subject, $id);

        $this->restored($merge);
        $this->restored($removal);

        self::assertSame($merged, $this->customerOf($subject, $id));
        self::assertSame($version + 1, $this->storedVersion($subject, $id), 'another version than the one a form opened while it was the customer kept\'s');
    }

    /** @return iterable<string, array{string}> */
    public static function movedAndDeletable(): iterable
    {
        yield 'a contact' => ['contact'];
        yield 'a draft invoice' => ['invoice'];
        yield 'a draft quote' => ['quote'];
        yield 'a draft delivery note' => ['delivery_note'];
        yield 'a price list' => ['price_list'];
    }

    private function ofCustomer(string $subject, string $customer): string
    {
        return match ($subject) {
            'contact' => $this->aContact($customer, 'Karim', primary: false),
            'invoice' => $this->anInvoice($customer),
            'quote' => $this->aQuote($customer),
            'delivery_note' => $this->aDeliveryNote($customer),
            'price_list' => $this->aPriceList($customer),
            default => throw new \LogicException('A subject a customer merge moves.'),
        };
    }

    /** The main contact a merge made step down, deleted meanwhile, is its own customer's main one again. */
    public function testAMainContactDeletedAfterTheMergeComesBackAsItsCustomersMainOneOnceTheMergeIsUndone(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $this->aContact($kept, 'Amel', primary: true);
        $karim = $this->aContact($merged, 'Karim', primary: true);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $removal = $this->deleted('contact', $karim);

        $this->restored($merge);
        $this->restored($removal);

        self::assertSame([$merged, ['Karim']], [$this->customerOf('contact', $karim), $this->mainContactsOf($merged)]);
        self::assertSame(['Amel'], $this->mainContactsOf($kept));
    }

    /** Another made the main one since the merge was undone keeps the role: the one put back joins it, and nothing is refused. */
    public function testAMainContactPutBackAfterTheMergeIsUndoneLeavesTheOneChosenSince(): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $this->aContact($kept, 'Amel', primary: true);
        $karim = $this->aContact($merged, 'Karim', primary: true);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        $removal = $this->deleted('contact', $karim);
        $this->restored($merge);
        $this->aContact($merged, 'Nour', primary: true);

        $this->restored($removal);

        self::assertSame([$merged, ['Nour']], [$this->customerOf('contact', $karim), $this->mainContactsOf($merged)]);
    }

    /**
     * A contact the merge moved and that became the kept customer's main one since goes back beside the one that was its
     * customer's main one before the merge, which is so again: the merge is undone, never refused over it.
     */
    #[DataProvider('waysToTakeTheRole')]
    public function testAContactMadeTheMainOneSinceTheMergeStepsDownWhenItIsUndone(bool $byHand): void
    {
        $this->signedIn();
        [$kept, $merged] = [$this->customerId('C-001'), $this->customerId('C-002')];
        $xavier = $this->aContact($merged, 'Xavier', primary: false);
        $this->aContact($merged, 'Yasmine', primary: true);
        $leila = $this->aContact($kept, 'Leila', primary: true);
        $merge = $this->stringAt($this->merged($kept, [$merged]), 'id');
        if ($byHand) {
            $this->sendJson('PUT', $this->path("customers/$kept/contacts/$xavier"), ['lastName' => 'Xavier', 'isPrimary' => true, 'version' => $this->storedVersion('contact', $xavier)]);
            self::assertResponseIsSuccessful();
        } else {
            $this->deleted('contact', $leila);
        }
        self::assertSame(['Xavier'], $this->mainContactsOf($kept));

        $this->restored($merge);

        self::assertSame(['Yasmine'], $this->mainContactsOf($merged));
        self::assertSame($merged, $this->customerOf('contact', $xavier));
        self::assertSame([], $this->mainContactsOf($kept));
    }

    /** @return iterable<string, array{bool}> */
    public static function waysToTakeTheRole(): iterable
    {
        yield 'the main one deleted' => [false];
        yield 'chosen by hand' => [true];
    }

    /**
     * Two customers merged into the same one, each with a main contact: the first undone, whose main contact served the
     * customer kept, the next one's serves it, as if it had been merged alone; undone in turn, it goes back as it came.
     */
    public function testUndoingTheFirstOfSeveralMergesLeavesTheCustomerKeptTheMainContactOfTheNext(): void
    {
        $this->signedIn();
        $kept = $this->customerId('C-001');
        $this->aContact($kept, 'Amel', primary: false);
        $merged = [$this->customerId('C-002'), $this->customerId('C-003'), $this->customerId('C-004')];
        // Registered under another number, it is no customer to merge with these: without one, it is.
        $this->em()->getConnection()->executeStatement("UPDATE customer SET identifiers = '{}' WHERE id = ?", [$merged[2]]);
        $this->aContact($merged[0], 'Karim', primary: true);
        $this->aContact($merged[1], 'Nour', primary: false);
        $this->aContact($merged[1], 'Olfa', primary: true);
        $this->aContact($merged[2], 'Rym', primary: true);
        $merges = \array_map(fn (string $id): string => $this->stringAt($this->merged($kept, [$id]), 'id'), $merged);
        self::assertSame(['Karim'], $this->mainContactsOf($kept));

        $mains = [];
        foreach ($merges as $merge) {
            $this->restored($merge);
            $mains[] = \array_map($this->mainContactsOf(...), [$kept, ...$merged]);
        }

        self::assertSame([
            [['Olfa'], ['Karim'], [], []],
            [['Rym'], ['Karim'], ['Olfa'], []],
            [[], ['Karim'], ['Olfa'], ['Rym']],
        ], $mains);
    }

    /** Several merged at once and undone after another merge: the first chosen among those left serves the customer kept. */
    public function testTheFirstChosenOfTheCustomersStillMergedGivesItsMainContact(): void
    {
        $this->signedIn();
        [$kept, $first, $second, $third] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-005'), $this->customerId('C-003')];
        $this->em()->getConnection()->executeStatement("UPDATE customer SET kind = 'company' WHERE id = ?", [$second]);
        $this->aContact($second, 'Sonia', primary: true);
        $this->aContact($third, 'Olfa', primary: true);
        $this->aContact($first, 'Karim', primary: true);
        $merge = $this->stringAt($this->merged($kept, [$first]), 'id');
        $this->merged($kept, [$third, $second]);

        $this->restored($merge);

        self::assertSame([['Olfa'], ['Karim']], [$this->mainContactsOf($kept), $this->mainContactsOf($first)]);
    }

    /**
     * No role is given but the one the undo takes away: a customer keeps its own main contact, or none where a person left none.
     *
     * @param list<string> $own
     */
    #[TestWith([['Amel']])]
    #[TestWith([[]])]
    public function testUndoingAMergeLeavesTheCustomerKeptItsOwnMainContactOrNone(array $own): void
    {
        $this->signedIn();
        [$kept, $first, $second] = [$this->customerId('C-001'), $this->customerId('C-002'), $this->customerId('C-003')];
        $amel = $this->aContact($kept, 'Amel', primary: true);
        $this->aContact($first, 'Karim', primary: true);
        $this->aContact($second, 'Olfa', primary: true);
        $merge = $this->stringAt($this->merged($kept, [$first]), 'id');
        $this->merged($kept, [$second]);
        $this->sendJson('PUT', $this->path("customers/$kept/contacts/$amel"), ['lastName' => 'Amel', 'isPrimary' => [] !== $own, 'version' => $this->storedVersion('contact', $amel)]);
        self::assertResponseIsSuccessful();

        $this->restored($merge);

        self::assertSame([$own, ['Karim']], [$this->mainContactsOf($kept), $this->mainContactsOf($first)]);
    }

    /** @return list<mixed> the last names of the customer's main contacts */
    private function mainContactsOf(string $customer): array
    {
        return $this->em()->getConnection()->fetchFirstColumn('SELECT last_name FROM contact WHERE customer_id = ? AND is_primary', [$customer]);
    }

    private function deleted(string $subject, string $id): string
    {
        $this->postJson($this->path('record-removals'), ['subject' => $subject, 'ids' => [$id]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        return $this->stringAt($this->json(), 'id');
    }

    private function restored(string $removal): void
    {
        $this->postJson($this->path("record-removals/$removal/restore"), null);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }

    /**
     * @param list<string> $merged
     *
     * @return array<string, mixed>
     */
    private function merged(string $kept, array $merged): array
    {
        $this->postJson($this->path('record-merges'), ['subject' => 'customer', 'keptId' => $kept, 'ids' => $merged]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->json();
    }

    private function anInvoice(string $customer, bool $issued = false): string
    {
        $this->postJson($this->path('invoices'), ['customerId' => $customer, 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'documentTaxComponentIds' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '2']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        if ($issued) {
            // issue-shortcut: the merge reads the state, and these customers lack, on purpose, the identity an issue needs
            $this->em()->getConnection()->executeStatement("UPDATE invoice SET status = 'issued', issued_at = CAST(? AS timestamp), updated_at = CAST(? AS timestamp) WHERE id = ?", [self::apiNow(), self::apiNow(), $id]);
        }

        return $id;
    }

    /**
     * A report of today read as a file is the day it was asked on, whenever the worker makes it: asked at the close of a
     * day and made after midnight, it is the balance the person saw, the invoice sixty days late and not sixty-one.
     */
    public function testAReportOfTodaysFileReadsTheDayItWasAskedOn(): void
    {
        $this->signedIn();
        $id = $this->anIssuedLateInvoice($this->customerId('C-001'));
        $this->pastFiscalGuard('puts the invoice at the last day of the 31 to 60 bracket, which the next day leaves', 'UPDATE invoice SET due_date = ? WHERE id = ?', [self::dayOf($this->company, '-60 days'), $id]);

        $this->postJson($this->path('exports/reports.csv?report=aged-balance'), null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $file = $this->json()['file'] ?? null;
        self::assertIsString($file);
        $messages = $this->queued();
        // Made a minute after the company's midnight, well within the day the file is kept.
        self::mockTime(new \DateTimeImmutable(self::dayOf($this->company, '+1 day').' 00:01', new \DateTimeZone($this->company->getTimezone())));
        $this->deliverLater($messages);
        // Fetched under the proof given when asked.
        $this->clockBack();
        $this->client->request('GET', $file);
        self::assertResponseIsSuccessful();

        $lines = array_values(array_filter(explode("\n", ltrim($this->client->getInternalResponse()->getContent(), "\xEF\xBB\xBF")), static fn (string $line): bool => '' !== trim($line)));
        $header = str_getcsv($lines[0] ?? '', escape: '');
        $late = [];
        foreach (str_getcsv($lines[1] ?? '', escape: '') as $at => $cell) {
            $heading = (string) ($header[$at] ?? '');
            if (str_starts_with($heading, 'late_') && is_numeric($cell) && 0 !== bccomp($cell, '0', 3)) {
                $late[] = $heading;
            }
        }
        self::assertCount(1, $late, implode("\n", $lines));
        self::assertStringContainsString('from=31', $late[0], 'sixty days late on the day asked, not sixty-one on the day made');
    }

    /** An invoice issued today, due forty days ago and unpaid, with a discount and a withholding: in every customer report. */
    private function anIssuedLateInvoice(string $customer): string
    {
        $id = $this->anInvoice($customer, issued: true);
        $this->pastFiscalGuard('gives the invoice the number, days and figures the customer reports read, without an issue these customers cannot make',
            'UPDATE invoice SET number = ?, issue_date = ?, due_date = ?, total_net = 12, total_gross = 12, amount_due = 12, savings = 1.000, withholding_amount = 1.000 WHERE id = ?',
            ['FAC-'.substr($id, -12), self::dayOf($this->company), self::dayOf($this->company, '-40 days'), $id],
        );

        return $id;
    }

    private function aQuote(string $customer, bool $sent = false): string
    {
        $this->postJson($this->path('quotes'), ['customerId' => $customer, 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '3']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        if ($sent) {
            // issue-shortcut: sent a minute before the merge, which a send through the API cannot backdate
            $this->em()->getConnection()->executeStatement("UPDATE quote SET status = 'sent', updated_at = ? WHERE id = ?", [self::apiNow('-1 minute'), $id]);
        }

        return $id;
    }

    private function aDeliveryNote(string $customer, bool $validated = false): string
    {
        $this->postJson($this->path('delivery-notes'), ['customerId' => $customer, 'establishmentId' => null, 'deliveryDate' => null, 'deliveryAddressLine1' => null, 'deliveryAddressLine2' => null, 'deliveryPostalCode' => null, 'deliveryCity' => null, 'deliveryCountryCode' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        if ($validated) {
            // issue-shortcut: validated a minute before the merge, which a validation through the API cannot backdate
            $this->em()->getConnection()->executeStatement("UPDATE delivery_note SET status = 'validated', updated_at = ? WHERE id = ?", [self::apiNow('-1 minute'), $id]);
        }

        return $id;
    }

    private function aContact(string $customer, string $lastName, bool $primary): string
    {
        $owner = $this->em()->find(Customer::class, Uuid::fromString($customer));
        self::assertNotNull($owner);
        $contact = Contact::create($owner, new ContactDetails(null, $lastName, null, null, null), $primary, self::heldNow());
        $this->em()->persist($contact);
        self::inATransaction(fn () => $this->em()->flush());

        return $contact->getId()->toRfc4122();
    }

    private function aPriceList(string $customer): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->em()->getConnection()->insert('price_list', ['id' => $id, 'company_id' => $this->companyId(), 'name' => 'Tarif '.$id, 'customer_id' => $customer, 'is_active' => 'true', 'created_at' => '2026-10-20 08:00:00', 'updated_at' => '2026-10-20 08:00:00']);

        return $id;
    }

    /** Money the customer has to their credit, written a minute before the merge, or a minute after it. */
    private function aCreditEntry(string $customer, bool $later = false): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->em()->getConnection()->executeStatement(
            "INSERT INTO customer_credit_entry (id, company_id, customer_id, entry_date, kind, amount, created_at) VALUES (?, ?, ?, ?, 'overpayment', '25.000', ?)",
            [$id, $this->companyId(), $customer, self::dayOf($this->company), self::apiNow($later ? '+1 minute' : '-1 minute')],
        );

        return $id;
    }

    /** @return list<string> what the nightly credit check says of this company */
    private function creditFindings(): array
    {
        $found = static::getContainer()->get(RunDataChecks::class)->findings();

        return array_values(\array_map(
            static fn (DataFinding $finding): string => $finding->detail,
            array_filter($found, fn (DataFinding $finding): bool => InvoiceDataChecks::CREDIT_BALANCE === $finding->check && $finding->companyId?->toRfc4122() === $this->companyId()),
        ));
    }

    private function aSetting(string $customer, string $key, mixed $value): void
    {
        // A request in between rebooted the kernel: the company is read again from this entity manager.
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? $this->company;
        $this->em()->persist(new Setting(SettingAddress::customer($company, Uuid::fromString($customer)), $key, $value, self::heldNow()));
        $this->em()->flush();
    }

    /** The company's own choice, written as its settings page saves one, replacing any earlier. */
    private function aCompanySetting(string $key, mixed $value): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? $this->company;
        $this->em()->getConnection()->executeStatement("DELETE FROM setting WHERE company_id = ? AND level = 'company' AND key = ?", [$company->getId()->toRfc4122(), $key]);
        $this->em()->persist(new Setting(SettingAddress::company($company), $key, $value, self::heldNow()));
        $this->em()->flush();
    }

    private function customerOf(string $table, string $id): mixed
    {
        return $this->em()->getConnection()->fetchOne(\sprintf('SELECT customer_id::text FROM %s WHERE id = ?', $table), [$id]);
    }

    private function customerId(string $number): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id::text FROM customer WHERE company_id = ? AND number = ?', [$this->companyId(), $number]);
        self::assertIsString($id);

        return $id;
    }

    private function signedIn(bool $prove = true): void
    {
        $permissions = ['company.read', 'customer.read', 'customer.write', 'customer.remove', 'invoice.read', 'invoice.write', 'invoice.remove', 'invoice.issue', 'invoice.credit', 'payment.write', 'payment.remove', 'quote.read', 'quote.write', 'quote.remove', 'delivery_note.read', 'delivery_note.write', 'delivery_note.remove', 'delivery_note.validate', 'product.read', 'product.write', 'product.remove'];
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

    private function path(string $rest): string
    {
        return '/api/companies/'.$this->companyId().'/'.$rest;
    }
}
