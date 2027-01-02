<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;

/**
 * A contact is deleted through the bin and « Annuler » puts it back as it was. A customer keeps one main contact: the
 * main one deleted hands it to the customer's next contact, by the order the contacts are listed in, and put back takes
 * it again while that one still holds it, or while the customer has none; one made the main contact since keeps it, and
 * the contact comes back beside it, which the answer says.
 */
final class ContactRemovalTest extends ApiTestCase
{
    private Company $company;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->company = $this->createCompany('Acme');
        $this->customer = $this->customerOf('CLI-0001');
        $this->createUser('sales@twes.local', 'password-1234', $this->company, ['customer.read', 'customer.write', 'customer.remove'], 'member');
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['customer.read'], 'reader');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    public function testTheMainContactDeletedHandsItToTheNextAndAnnulerTakesItBack(): void
    {
        [$leila, $karim, $amel] = [$this->aContact('Leila'), $this->aContact('Karim'), $this->aContact('Amel')];
        self::assertSame([$leila], $this->mains());

        $removal = $this->removed([$leila]);

        self::assertSame([$karim, $amel], $this->contacts());
        self::assertSame([$karim], $this->mains(), 'the next contact takes over');
        $this->restore($removal);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([$leila], $this->mains(), 'and hands it back');
        self::assertSame([$leila, $karim, $amel], $this->contacts());
        self::assertSame([], $this->effects('customers.main_contact_kept'));
        $actions = $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_type = 'contact' AND entity_id = ?", [$leila]);
        self::assertEqualsCanonicalizing(['contact.created', 'contact.deleted', 'contact.restored'], $actions);
    }

    public function testAMainContactChosenSinceStaysAndTheOnePutBackComesBesideIt(): void
    {
        [$leila, $karim, $amel] = [$this->aContact('Leila'), $this->aContact('Karim'), $this->aContact('Amel')];
        $removal = $this->removed([$leila]);
        $this->sendJson('PUT', $this->path($amel), ['lastName' => 'Amel', 'isPrimary' => true, 'version' => $this->version($amel)]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $this->restore($removal);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([$amel], $this->mains(), 'the main contact chosen since keeps it');
        self::assertSame([$leila, $karim, $amel], $this->contacts());
        self::assertSame([['kind' => 'customers.main_contact_kept', 'id' => $removal, 'params' => ['count' => 1]]], $this->effects('customers.main_contact_kept'));
    }

    public function testTheMainAndItsNextDeletedTogetherHandItToTheThirdAndEachCustomerToItsOwn(): void
    {
        [$leila, $karim, $amel] = [$this->aContact('Leila'), $this->aContact('Karim'), $this->aContact('Amel')];
        $other = $this->customerOf('CLI-0002');
        [$sami, $nour] = [$this->aContact('Sami', $other), $this->aContact('Nour', $other)];

        $removal = $this->removed([$karim, $leila, $sami]);

        self::assertSame([$amel], $this->mains());
        self::assertSame([$nour], $this->mains($other));
        $this->restore($removal);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([$leila], $this->mains());
        self::assertSame([$sami], $this->mains($other));
        self::assertSame([$leila, $karim, $amel], $this->contacts());
    }

    public function testTheLastContactDeletedLeavesNoMainAndComesBackAsIt(): void
    {
        $leila = $this->aContact('Leila');

        $removal = $this->removed([$leila]);

        self::assertSame([], $this->mains());
        $this->restore($removal);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([$leila], $this->mains());
    }

    public function testAContactNotMainDeletedChangesNoOtherAndComesBackNotMain(): void
    {
        [$leila, $karim] = [$this->aContact('Leila'), $this->aContact('Karim')];
        $versions = [$this->version($leila)];

        $removal = $this->removed([$karim]);

        self::assertSame([$leila], $this->mains());
        self::assertSame($versions, [$this->version($leila)], 'the main contact is left as it was');
        $this->restore($removal);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([$leila], $this->mains());
        self::assertSame([$leila, $karim], $this->contacts());
    }

    public function testTwoDeletesOfOneCustomerArePutBackInEitherOrder(): void
    {
        foreach ([true, false] as $inOrder) {
            $customer = $this->customerOf($inOrder ? 'CLI-0010' : 'CLI-0011');
            [$leila, $karim, $amel] = [$this->aContact('Leila', $customer), $this->aContact('Karim', $customer), $this->aContact('Amel', $customer)];
            $first = $this->removed([$leila]);
            self::assertSame([$karim], $this->mains($customer));
            $second = $this->removed([$karim]);
            self::assertSame([$amel], $this->mains($customer));

            foreach ($inOrder ? [$second, $first] : [$first, $second] as $removal) {
                $this->restore($removal);
                self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
            }

            self::assertSame([$leila, $karim, $amel], $this->contacts($customer));
            self::assertCount(1, $this->mains($customer), 'one main contact, whatever the order');
            self::assertSame($inOrder ? [$leila] : [$karim], $this->mains($customer), $inOrder ? 'each put back where it was' : 'the first comes back beside the one promoted for the second, whose undo then takes it back');
        }
    }

    public function testAContactWhoseCustomerWasDeletedSinceIsRefusedWithItsWordsAndTheCustomersUndoBringsBoth(): void
    {
        [$leila, $karim] = [$this->aContact('Leila'), $this->aContact('Karim')];
        $contact = $this->removed([$karim]);
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/record-removals', ['subject' => 'customer', 'ids' => [$this->customer->getId()->toRfc4122()]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $customer = $this->stringAt($this->json(), 'id');

        $this->restore($contact);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, (string) $this->client->getResponse()->getContent());
        self::assertSame('restore_conflict', $this->stringAt($this->json(), 'error'));
        self::assertSame([], $this->contacts(), 'nothing came back without its customer');
        $this->restore($customer);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->restore($contact);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame([$leila, $karim], $this->contacts());
        self::assertSame([$leila], $this->mains());
    }

    public function testTheContactsOwnDeleteIsRetired(): void
    {
        $leila = $this->aContact('Leila');

        $this->sendJson('DELETE', $this->path($leila));

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        self::assertSame([$leila], $this->contacts());
    }

    public function testAReaderDeletesNoContact(): void
    {
        $leila = $this->aContact('Leila');
        $this->login('reader@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();

        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/record-removals', ['subject' => 'contact', 'ids' => [$leila]]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame([$leila], $this->contacts());
    }

    /** @param list<string> $ids */
    private function removed(array $ids): string
    {
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/record-removals', ['subject' => 'contact', 'ids' => $ids]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        return $this->stringAt($this->json(), 'id');
    }

    private function restore(string $removal): void
    {
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/record-removals/'.$removal.'/restore', null);
    }

    private function aContact(string $lastName, ?Customer $customer = null): string
    {
        $this->postJson($this->path(null, $customer), ['lastName' => $lastName, 'isPrimary' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @return list<string> the customer's contacts, by the order they were added in */
    private function contacts(?Customer $customer = null): array
    {
        return \array_map(Rows::text(...), $this->em()->getConnection()->fetchFirstColumn('SELECT id::text FROM contact WHERE customer_id = ? ORDER BY id', [($customer ?? $this->customer)->getId()->toRfc4122()]));
    }

    /** @return list<string> */
    private function mains(?Customer $customer = null): array
    {
        return \array_map(Rows::text(...), $this->em()->getConnection()->fetchFirstColumn('SELECT id::text FROM contact WHERE customer_id = ? AND is_primary ORDER BY id', [($customer ?? $this->customer)->getId()->toRfc4122()]));
    }

    private function version(string $contact): int
    {
        $version = $this->em()->getConnection()->fetchOne('SELECT version FROM contact WHERE id = ?', [$contact]);
        self::assertIsInt($version);

        return $version;
    }

    private function customerOf(string $number): Customer
    {
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $customer = Customer::create($company, $number, new CustomerProfile(CustomerKind::Company, 'Carthage Conseil '.$number), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return $customer;
    }

    private function path(?string $contactId = null, ?Customer $customer = null): string
    {
        $customer ??= $this->customer;

        return '/api/companies/'.$this->company->getId()->toRfc4122().'/customers/'.$customer->getId()->toRfc4122().'/contacts'.(null === $contactId ? '' : '/'.$contactId);
    }
}
