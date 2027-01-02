<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Identity\Domain\Model\User;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * A plain controller's answer is written by hand in the contract, so nothing but this holds the two together: each one is
 * asked, and what it answers names exactly the properties the contract gives it, every required one among them.
 */
final class PlainRouteAnswersTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    private Company $company;

    /** @var array<array-key, mixed>|null */
    private ?array $contract = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
    }

    public function testWhatThePlainRoutesAnswerIsWhatTheContractSays(): void
    {
        $vendor = Vendor::create($this->company, 'FRN-0001', new VendorProfile('Sotumag', paymentTermsDays: 30), self::heldNow());
        $this->em()->persist($vendor);
        $this->em()->flush();
        $vendorId = $vendor->getId()->toRfc4122();
        $clerk = $this->createUser('clerk@twes.local', self::PASSWORD, $this->company, ['company.read'], Role::MEMBER);
        $this->login('clerk@twes.local', self::PASSWORD);
        $this->getJson('/api/auth/me');
        $this->client->getCookieJar()->clear();
        $this->owner();

        $this->getJson('/api/auth/password/rule');
        $this->assertAsSaid('/api/auth/password/rule', 'get');
        $this->getJson('/api/auth/sessions');
        $this->assertAsSaid('/api/auth/sessions', 'get');
        $this->getJson($this->path('members/'.$clerk->getId()->toRfc4122().'/sessions'));
        $this->assertAsSaid('/api/companies/{companyId}/members/{userId}/sessions', 'get');
        $this->sendJson('DELETE', $this->path('members/'.$clerk->getId()->toRfc4122().'/sessions'));
        $this->assertAsSaid('/api/companies/{companyId}/members/{userId}/sessions', 'delete');
        $this->getJson($this->path('support-access'));
        $this->assertAsSaid('/api/companies/{companyId}/support-access', 'get');
        $this->getJson($this->path('data-erasure'));
        $this->assertAsSaid('/api/companies/{companyId}/data-erasure', 'get');

        $this->postJson($this->path('record-removals'), ['subject' => 'vendor', 'ids' => [$vendorId]]);
        $this->assertAsSaid('/api/companies/{companyId}/record-removals', 'post');
        $this->getJson($this->path('record-removals'));
        self::assertNotSame([], $this->jsonList());
        $this->assertAsSaid('/api/companies/{companyId}/record-removals', 'get');
        $this->getJson($this->path('removed-files'));
        $this->assertAsSaid('/api/companies/{companyId}/removed-files', 'get');
        $this->postJson($this->path('close-down'), []);
        $this->assertAsSaid('/api/companies/{companyId}/close-down', 'post');
    }

    private function owner(): User
    {
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        $owner = $this->createUser('owner@twes.local', self::PASSWORD, $company);
        $this->login('owner@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();
        $this->stepUp(self::PASSWORD);

        return $owner;
    }

    private function path(string $resource): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource;
    }

    private function assertAsSaid(string $path, string $method): void
    {
        $response = $this->client->getResponse();
        $status = $response->getStatusCode();
        self::assertLessThan(300, $status, "$method $path: ".$response->getContent());
        if (Response::HTTP_NO_CONTENT === $status) {
            self::assertNull($this->at(['paths', $path, $method, 'responses', '204', 'content']), "$method $path");

            return;
        }
        $schema = $this->at(['paths', $path, $method, 'responses', (string) $status, 'content', 'application/json', 'schema']);
        self::assertIsArray($schema, "$method $path says no $status");
        self::assertSame([], $this->differences($schema, json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR), "$method $path"));
    }

    /**
     * @param array<array-key, mixed> $schema
     *
     * @return list<string>
     */
    private function differences(array $schema, mixed $answer, string $where): array
    {
        if (\is_string($schema['$ref'] ?? null)) {
            $named = $this->at(['components', 'schemas', substr($schema['$ref'], \strlen('#/components/schemas/'))]);
            self::assertIsArray($named, $schema['$ref'].' names no schema');

            return $this->differences($named, $answer, $where);
        }
        $types = (array) ($schema['type'] ?? []);
        $type = match (true) {
            null === $answer => 'null',
            \is_bool($answer) => 'boolean',
            \is_int($answer) => 'integer',
            \is_float($answer) => 'number',
            \is_string($answer) => 'string',
            [] === $answer => \in_array('object', $types, true) ? 'object' : 'array',
            \is_array($answer) && array_is_list($answer) => 'array',
            default => 'object',
        };
        if ([] !== $types && !\in_array($type, $types, true)) {
            return ["$where: $type, said ".implode('|', array_filter($types, \is_string(...)))];
        }
        if (!\is_array($answer)) {
            return [];
        }
        $found = [];
        if ('array' === $type) {
            foreach ($answer as $index => $item) {
                $found = [...$found, ...(\is_array($schema['items'] ?? null) ? $this->differences($schema['items'], $item, "{$where}[$index]") : [])];
            }

            return $found;
        }
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach (\is_array($schema['required'] ?? null) ? $schema['required'] : [] as $required) {
            if (\is_string($required) && !\array_key_exists($required, $answer)) {
                $found[] = "$where: no $required, said to be always there";
            }
        }
        foreach ($answer as $name => $value) {
            $said = $properties[$name] ?? $schema['additionalProperties'] ?? null;
            $found = [...$found, ...(\is_array($said) ? $this->differences($said, $value, "$where.$name") : ["$where: $name, never said"])];
        }

        return $found;
    }

    /** @param list<string> $keys */
    private function at(array $keys): mixed
    {
        if (null === $this->contract) {
            $written = static::getContainer()->get(NormalizerInterface::class)->normalize(static::getContainer()->get(OpenApiFactoryInterface::class)(), 'json');
            $this->contract = (array) json_decode(json_encode($written, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        }
        $value = $this->contract;
        foreach ($keys as $key) {
            $value = \is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }
}
