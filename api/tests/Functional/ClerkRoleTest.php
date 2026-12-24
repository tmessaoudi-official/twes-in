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
use App\Tenancy\Application\Seed\SeedPlatform;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * The built-in clerk, « Caissier / Vendeur » (docs/SPEC.md § 7, audit 2026-10-06 B-12): they sell, which is issuing an
 * invoice and taking its payment, and draft delivery notes; a credit note, which reverses revenue, a validated delivery
 * note, deleting or merging a customer and a product's cost stay a manager's.
 */
final class ClerkRoleTest extends ApiTestCase
{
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
        $this->createUser('clerk@twes.local', 'password-1234', $this->company, SeedPlatform::BUILT_IN_ROLES[Role::CLERK], Role::CLERK);
        $this->createUser('manager@twes.local', 'password-1234', $this->company, SeedPlatform::BUILT_IN_ROLES[Role::ADMIN], 'manager');
    }

    public function testAClerkIssuesAnInvoiceAndTakesItsPayment(): void
    {
        $this->login('clerk@twes.local', 'password-1234');

        $id = $this->issued();
        // The company's day, not the server's: the two differ for an hour or two each night.
        $issueDay = $this->stringAt($this->json(), 'issueDate');

        $this->postJson($this->path($id).'/payments', ['date' => $issueDay, 'amount' => '10', 'method' => 'cash', 'reference' => null, 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testAClerkCannotCreateOrIssueACreditNoteButAManagerCan(): void
    {
        $this->login('manager@twes.local', 'password-1234');
        $invoice = $this->issued();
        $this->postJson($this->path($invoice).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'a manager creates one');
        $credit = $this->stringAt($this->json(), 'id');

        $this->client->getCookieJar()->clear();
        $this->login('clerk@twes.local', 'password-1234');

        $this->postJson($this->path($invoice).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a clerk creates none');
        $this->postJson($this->path($credit).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor issues the manager\'s draft');
        // Audit 2026-10-06, C-F4: nor changes it, nor cancels it.
        $this->sendJson('PUT', $this->path($credit), [
            'version' => 1,
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'supplyDate' => null,
            'paymentTermsDays' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'documentTaxComponentIds' => [],
            'lines' => [['description' => 'Prestation', 'quantity' => '1', 'unitId' => $this->unitId(), 'unitPriceNet' => '1', 'taxComponentIds' => []]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor changes the manager\'s draft');
        $this->postJson($this->path($credit).'/cancel', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor cancels it');

        $this->client->getCookieJar()->clear();
        $this->login('manager@twes.local', 'password-1234');
        $this->postJson($this->path($credit).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, 'a manager does');
    }

    /** Deleting a draft goes through the records' own route, which every kind of document shares: a credit note stays a manager's there too. */
    public function testAClerkNeitherDeletesNorPutsBackACreditNoteDraftButAManagerDoes(): void
    {
        $company = '/api/companies/'.$this->company->getId()->toRfc4122();
        $this->login('manager@twes.local', 'password-1234');
        $invoice = $this->issued();
        $this->postJson($this->path($invoice).'/credit-notes', ['creditNoteReason' => 'Retour']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $credit = $this->stringAt($this->json(), 'id');

        $this->client->getCookieJar()->clear();
        $this->login('clerk@twes.local', 'password-1234');
        $draft = $this->drafted();
        $this->postJson($company.'/record-removals', ['subject' => 'invoice', 'ids' => [$credit]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a clerk does not delete the manager\'s draft credit note');
        $this->postJson($company.'/record-removals', ['subject' => 'invoice', 'ids' => [$draft, $credit]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor among drafts they may delete');
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM invoice WHERE id IN (?, ?)', [$draft, $credit]));
        $this->postJson($company.'/record-removals', ['subject' => 'invoice', 'ids' => [$draft]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'an invoice draft they do delete');
        $ofTheDraft = $this->stringAt($this->json(), 'id');

        $this->client->getCookieJar()->clear();
        $this->login('manager@twes.local', 'password-1234');
        $this->postJson($company.'/record-removals', ['subject' => 'invoice', 'ids' => [$credit]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'a manager deletes it');
        $ofTheCredit = $this->stringAt($this->json(), 'id');

        $this->client->getCookieJar()->clear();
        $this->login('clerk@twes.local', 'password-1234');
        $this->client->request('GET', $company.'/record-removals');
        self::assertSame([$ofTheDraft], array_column($this->jsonList(), 'id'), 'the bin offers a clerk no credit note to put back');
        $this->postJson($company.'/record-removals/'.$ofTheCredit.'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor puts one back');
        $this->postJson($company.'/record-removals/'.$ofTheDraft.'/restore', null);
        self::assertResponseIsSuccessful();

        $this->client->getCookieJar()->clear();
        $this->login('manager@twes.local', 'password-1234');
        $this->client->request('GET', $company.'/record-removals');
        self::assertSame([$ofTheCredit], array_column($this->jsonList(), 'id'));
        $this->postJson($company.'/record-removals/'.$ofTheCredit.'/restore', null);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM invoice WHERE id = ?', [$credit]), 'a manager puts it back');
    }

    /**
     * A clerk adds a customer at the counter, and may add one twice: deleting or merging customers stays a manager's,
     * and so does deleting a customer group.
     */
    public function testAClerkAddsCustomersButNeitherDeletesNorMergesThemAndSeesNoMembers(): void
    {
        $this->login('clerk@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $company = '/api/companies/'.$this->company->getId()->toRfc4122();

        $this->client->request('GET', $company.'/customers/'.$this->customerId);
        self::assertResponseIsSuccessful();
        $this->postJson($company.'/customers', ['number' => 'CLI-0002', 'kind' => 'individual', 'name' => 'Sonia Ben Ali', 'taxRegime' => 'standard', 'defaultTaxComponentIds' => [], 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'a clerk adds a customer at the counter');
        $added = $this->stringAt($this->json(), 'id');

        $this->postJson($company.'/record-removals', ['subject' => 'customer', 'ids' => [$added]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'deleting a customer is a manager\'s');
        $this->postJson($company.'/record-merges', ['subject' => 'customer', 'keptId' => $this->customerId, 'ids' => [$added]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'so is merging customers');
        $this->client->request('GET', $company.'/record-merges/preview?subject=customer&ids[]='.$added.'&ids[]='.$this->customerId);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'and what a merge would move');
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM customer WHERE company_id = ? AND is_active', [$this->company->getId()->toRfc4122()]));

        $this->postJson($company.'/customer-groups', ['name' => 'Grossistes', 'description' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($company.'/record-removals', ['subject' => 'customer_group', 'ids' => [$this->stringAt($this->json(), 'id')]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'deleting a group is a manager\'s');

        $this->client->request('GET', $company.'/members');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'nor who the members are');
    }

    /** A contact mistyped at the counter is corrected there; taking one away stays with whoever may remove customers. */
    public function testAClerkCorrectsAContactAndIsRefusedItsDeletion(): void
    {
        $company = '/api/companies/'.$this->company->getId()->toRfc4122();
        $contacts = $company.'/customers/'.$this->customerId.'/contacts';
        $this->login('clerk@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->postJson($contacts, ['firstName' => 'Leila', 'lastName' => 'Ben Sala', 'isPrimary' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $contact = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $contacts.'/'.$contact, ['firstName' => 'Leila', 'lastName' => 'Ben Salah', 'isPrimary' => true, 'version' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK, (string) $this->client->getResponse()->getContent());
        self::assertSame('Ben Salah', $this->json()['lastName']);

        $this->postJson($company.'/record-removals', ['subject' => 'contact', 'ids' => [$contact]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'deleting a contact is a manager\'s');
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM contact WHERE id = ?', [$contact]));

        $this->login('manager@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->postJson($company.'/record-removals', ['subject' => 'contact', 'ids' => [$contact]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'who deletes it');
    }

    /** Putting back a customer a manager deleted takes nothing away, so a clerk who sees it gone may restore it. */
    public function testAClerkPutsBackACustomerAManagerDeleted(): void
    {
        $company = '/api/companies/'.$this->company->getId()->toRfc4122();
        $this->login('manager@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->postJson($company.'/record-removals', ['subject' => 'customer', 'ids' => [$this->customerId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'a manager deletes');
        $removal = $this->stringAt($this->json(), 'id');

        $this->login('clerk@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->client->request('GET', $company.'/record-removals');
        self::assertSame([$removal], array_column($this->jsonList(), 'id'), 'the clerk sees what was deleted');
        $this->postJson($company.'/record-removals/'.$removal.'/restore', null);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM customer WHERE id = ?', [$this->customerId]));
    }

    private function path(string $id): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/invoices/'.$id;
    }

    private function issued(): string
    {
        $id = $this->drafted();
        $this->postJson($this->path($id).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $id;
    }

    private function drafted(): string
    {
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/invoices', [
            'customerId' => $this->customerId,
            'establishmentId' => null,
            'supplyDate' => null,
            'paymentTermsDays' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'documentTaxComponentIds' => [],
            'lines' => [['description' => 'Prestation', 'quantity' => '1', 'unitId' => $this->unitId(), 'unitPriceNet' => '100', 'taxComponentIds' => []]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function unitId(): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);

        return $unit->getId()->toRfc4122();
    }
}
