<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Shared\Application\ListLimits;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;

/**
 * A company's custom fields: declared by whoever may change its settings, read by every member so screens can render
 * them, and checked on every customer written.
 */
final class CustomFieldsTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
    }

    public function testASettingsWriterDeclaresAndRevisesAField(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->sendJson('POST', $this->path(), self::sector());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $created = $this->json();
        self::assertSame(['sector', 'choice', ['retail', 'wholesale'], true, true], [$created['key'], $created['type'], $created['choices'], $created['required'], $created['isActive']]);

        $this->sendJson('PUT', $this->path(self::id($created)), [...self::sector(), 'version' => 1, 'label' => 'Activité', 'isActive' => false]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Activité', false], [$this->json()['label'], $this->json()['isActive']]);

        $this->getJson($this->path().'?entity=customer');
        self::assertSame(['sector'], array_column($this->jsonList(), 'key'));
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'custom_field.revised'"));
    }

    /** A role made for one screen, without `company.read`: its form reads the fields before it saves anything. */
    public function testWhoReadsAKindOfRecordReadsItsFieldsAndNoOther(): void
    {
        $this->createUser('shelves@twes.local', 'password-1234', $this->company, ['product.read'], 'shelves');
        $this->signedIn(['customer.read', 'customer.write']);

        $this->getJson($this->path().'?entity=customer');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList());
        foreach (['product', 'robot'] as $other) {
            $this->getJson($this->path().'?entity='.$other);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $other);
        }

        $this->login('shelves@twes.local', 'password-1234');
        $this->getJson($this->path().'?entity=product');
        self::assertResponseIsSuccessful();
        $this->getJson($this->path().'?entity=customer');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAMemberReadsTheFieldsButDeclaresNone(): void
    {
        $this->signedIn(['company.read', 'customer.read']);

        $this->getJson($this->path().'?entity=customer');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList());

        $this->getJson($this->path().'?entity=robot');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $this->sendJson('POST', $this->path(), self::sector());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAChoiceFieldOffersAsManyChoicesAsTheOperatorLetsAndOneMoreIsRefusedWithTheLimit(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $most = $this->choicesMost();
        $this->sendJson('POST', $this->path(), [...self::sector(), 'choices' => \array_map(static fn (int $n): string => "c$n", range(1, $most + 1))]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'choices', 'reason' => 'choices_count', 'params' => ['max' => $most]]], $this->refusals());

        $this->sendJson('POST', $this->path(), [...self::sector(), 'choices' => \array_map(static fn (int $n): string => "c$n", range(1, $most))]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testAKeyTakenAMalformedFieldAndAChangedKeyAreRefused(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->sendJson('POST', $this->path(), self::sector());
        $id = self::id($this->json());

        $this->sendJson('POST', $this->path(), self::sector());
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'key', 'reason' => 'key_taken', 'params' => []]], $this->refusals(), 'said on the key, where the form says it');

        $this->sendJson('POST', $this->path(), [...self::sector(), 'key' => 'segment', 'choices' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'choices', 'reason' => 'choices_count', 'params' => ['max' => $this->choicesMost()]]], $this->refusals());

        $this->sendJson('POST', $this->path(), [...self::sector(), 'key' => 'segment', 'choices' => ['retail', 'retail']]);
        self::assertSame([['propertyPath' => 'choices', 'reason' => 'choice_twice', 'params' => []]], $this->refusals());

        $this->sendJson('POST', $this->path(), [...self::sector(), 'key' => 'segment', 'choices' => [str_repeat('x', 81)]]);
        self::assertSame([['propertyPath' => 'choices', 'reason' => 'invalid_text', 'params' => ['max' => 80]]], $this->refusals());

        $this->sendJson('POST', $this->path(), [...self::sector(), 'key' => 'segment', 'choices' => ['first' => 'retail']]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'choices are a list, never a map');
        self::assertStringContainsString('choices', (string) $this->client->getResponse()->getContent());

        $this->sendJson('POST', $this->path(), [...self::sector(), 'key' => 'Segment']);
        self::assertSame([['propertyPath' => 'key', 'reason' => 'invalid_field_key', 'params' => []]], $this->refusals());

        $this->sendJson('POST', $this->path(), [...self::sector(), 'key' => 'segment', 'type' => 'text']);
        self::assertSame([['propertyPath' => 'choices', 'reason' => 'choices_need_choice_field', 'params' => []]], $this->refusals());

        $this->sendJson('PUT', $this->path($id), [...self::sector(), 'version' => 1, 'key' => 'segment']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'key', 'reason' => 'field_shape_kept', 'params' => []]], $this->refusals());
    }

    public function testAnotherCompanysFieldIsNotFound(): void
    {
        // Every account exists before the first request: the test client reboots the kernel, detaching these companies.
        $globex = $this->createCompany('Globex');
        $this->createUser('boss@globex.test', 'password-1234', $globex, ['company.read', 'company.settings'], 'owner');
        $this->createUser('admin@twes.local', 'password-1234', $this->company, ['company.read', 'company.settings'], 'member');
        $this->login('boss@globex.test', 'password-1234');
        $this->sendJson('POST', '/api/companies/'.$globex->getId()->toRfc4122().'/custom-fields', self::sector());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $theirs = self::id($this->json());
        $this->sendJson('POST', '/api/auth/logout', []);

        $this->login('admin@twes.local', 'password-1234');
        $this->sendJson('PUT', $this->path($theirs), [...self::sector(), 'version' => 1]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testACustomersValuesAreCheckedAgainstItsCompanysFields(): void
    {
        $this->signedIn(['company.read', 'company.settings', 'customer.read', 'customer.write']);
        $this->sendJson('POST', $this->path(), self::sector());
        $sector = self::id($this->json());
        $customers = '/api/companies/'.$this->company->getId()->toRfc4122().'/customers';

        $this->sendJson('POST', $customers, self::customer([]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('customFields.sector', (string) $this->client->getResponse()->getContent());

        $this->sendJson('POST', $customers, self::customer(['sector' => 'retail', 'colour' => 'blue']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('customFields.colour', (string) $this->client->getResponse()->getContent());

        $this->sendJson('POST', $customers, self::customer(['sector' => 'retail']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $customer = $this->json();
        self::assertSame(['sector' => 'retail'], $customer['customFields']);

        $this->sendJson('PUT', $this->path($sector), [...self::sector(), 'version' => 1, 'isActive' => false]);
        $this->sendJson('PUT', $customers.'/'.self::id($customer), [...self::customer([]), 'version' => $customer['version']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['sector' => 'retail'], $this->json()['customFields'], 'a retired field keeps what the customer holds');
    }

    /**
     * A screen that could not read the company's fields saves a customer by sending back what it read of the customer
     * itself: every value a record holds must be taken back as it is, a retired field's included, since a field left
     * out of a save is emptied.
     */
    public function testTheValuesACustomerWasReadWithAreTakenBackAsTheyAre(): void
    {
        $this->signedIn(['company.read', 'company.settings', 'customer.read', 'customer.write']);
        $this->sendJson('POST', $this->path(), self::sector());
        $this->sendJson('POST', $this->path(), ['entity' => 'customer', 'key' => 'region', 'label' => 'Région', 'type' => 'text', 'required' => false, 'choices' => [], 'sortOrder' => 1, 'isActive' => true]);
        $this->sendJson('POST', $this->path(), ['entity' => 'customer', 'key' => 'legacy', 'label' => 'Ancien', 'type' => 'text', 'required' => false, 'choices' => [], 'sortOrder' => 2, 'isActive' => true]);
        $legacy = self::id($this->json());
        $customers = '/api/companies/'.$this->company->getId()->toRfc4122().'/customers';
        $this->sendJson('POST', $customers, self::customer(['sector' => 'retail', 'region' => 'Sfax', 'legacy' => 'A12']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = self::id($this->json());
        $this->sendJson('PUT', $this->path($legacy), ['entity' => 'customer', 'key' => 'legacy', 'label' => 'Ancien', 'type' => 'text', 'required' => false, 'choices' => [], 'sortOrder' => 2, 'isActive' => false, 'version' => 1]);
        self::assertResponseIsSuccessful();

        $this->getJson($customers.'/'.$id);
        $read = $this->json();
        $this->sendJson('PUT', $customers.'/'.$id, [...self::customer([]), 'customFields' => (object) $read['customFields'], 'version' => $read['version'], 'notes' => 'Rappeler en janvier']);

        self::assertResponseIsSuccessful();
        self::assertSame(['legacy' => 'A12', 'region' => 'Sfax', 'sector' => 'retail'], $this->sorted($this->json()['customFields']));
    }

    public function testARevisionOfAVersionSavedSinceIsRefusedAsChangedAndWhatWasSavedStays(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->sendJson('POST', $this->path(), self::sector());
        $id = self::id($this->json());
        self::assertSame(1, $this->json()['version']);
        $this->sendJson('PUT', $this->path($id), [...self::sector(), 'version' => 1, 'label' => 'Activité']);
        self::assertSame(2, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), [...self::sector(), 'version' => 1, 'label' => 'Métier']);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->getJson($this->path().'?entity=customer');
        self::assertSame([['Activité', 2]], \array_map(static fn (array $row): array => [$row['label'], $row['version']], $this->jsonList()));
    }

    public function testARevisionThatChangesNothingKeepsItsVersionAndOneWithoutAVersionIsRefused(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->sendJson('POST', $this->path(), self::sector());
        $id = self::id($this->json());

        $this->sendJson('PUT', $this->path($id), [...self::sector(), 'version' => 1]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), [...self::sector(), 'label' => 'Métier']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['version'], array_column($this->arrayAt($this->json(), 'violations'), 'propertyPath'));
    }

    /** @return array<string, mixed> */
    private static function sector(): array
    {
        return ['entity' => 'customer', 'key' => 'sector', 'label' => 'Secteur', 'type' => 'choice', 'required' => true, 'choices' => ['retail', 'wholesale'], 'sortOrder' => 0, 'isActive' => true];
    }

    /**
     * @param array<string, mixed> $customFields
     *
     * @return array<string, mixed>
     */
    private static function customer(array $customFields): array
    {
        return ['number' => 'CLI-0001', 'kind' => 'individual', 'name' => 'Amel', 'taxRegime' => 'standard', 'customFields' => (object) $customFields];
    }

    /** @param array<string, mixed> $row */
    private static function id(array $row): string
    {
        $id = $row['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('admin@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('admin@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    /** @return array<string, mixed> */
    private function sorted(mixed $values): array
    {
        self::assertIsArray($values);
        $sorted = [];
        foreach ($values as $key => $value) {
            $sorted[(string) $key] = $value;
        }
        ksort($sorted);

        return $sorted;
    }

    private function path(?string $id = null): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/custom-fields'.(null === $id ? '' : '/'.$id);
    }

    private function choicesMost(): int
    {
        return static::getContainer()->getParameter('app.list_limits')[ListLimits::CUSTOM_FIELD_CHOICES];
    }
}
