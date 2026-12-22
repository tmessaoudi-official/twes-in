<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a request may write and the database cannot take, a page past the last number it counts to, a day of a year it
 * lacks, a text it cannot hold, is refused where it was written: never a server error, never kept cut short.
 */
final class UnreadableRequestsTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->createUser('clerk@twes.local', 'password-1234', $this->company, ['company.read', 'company.settings', 'customer.read', 'customer.write', 'invoice.read', 'stock.read'], 'clerk');
        $this->login('clerk@twes.local', 'password-1234');
        $this->stepUp('password-1234');
    }

    #[TestWith(['customers?page=0'])]
    #[TestWith(['customers?page=9223372036854775807'])]
    #[TestWith(['stock-movements?page=9223372036854775807&itemsPerPage=100'])]
    public function testAPageNumberNoListReachesIsRefused(string $list): void
    {
        $this->getJson($this->path($list));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    #[TestWith(['invoices?issueDate[from]=0000-01-01'])]
    #[TestWith(['stock-movements?movedAt[from]=0001-01-01'])]
    #[TestWith(['stock-movements?q=%E9'])]
    #[TestWith(['stock-movements?lot=%E9'])]
    #[TestWith(['stock-movements?lot=a%00b'])]
    #[TestWith(['customers?q=a%00b'])]
    public function testAFilterTheDatabaseCannotReadIsRefusedByName(string $list): void
    {
        $this->getJson($this->path($list));

        $this->assertFilterRefused($list);
    }

    #[TestWith(['q', 100])]
    #[TestWith(['lot', 40])]
    public function testAMovementsSearchIsAsLongAsWhatItSearches(string $filter, int $most): void
    {
        $this->getJson($this->path('stock-movements?'.$filter.'='.str_repeat('a', $most)));
        self::assertResponseIsSuccessful();

        $asked = 'stock-movements?'.$filter.'='.str_repeat('a', $most + 1);
        $this->getJson($this->path($asked));
        $this->assertFilterRefused($asked);
    }

    /** A list's file is asked with the list's own address, so it refuses what the list refuses. */
    #[TestWith(['q=%E9'])]
    #[TestWith(['q=a%00b'])]
    #[TestWith(['lot=%E9'])]
    public function testAFileAskedWithSuchAFilterIsRefused(string $query): void
    {
        $this->exportFile($this->path('exports/stock-movements.csv?'.$query));

        $this->assertFilterRefused($query);
    }

    #[TestWith(['q', 101])]
    #[TestWith(['lot', 41])]
    public function testAFileAskedWithASearchPastTheListsLengthIsRefused(string $filter, int $length): void
    {
        $query = $filter.'='.str_repeat('a', $length);
        $this->exportFile($this->path('exports/stock-movements.csv?'.$query));

        $this->assertFilterRefused($query);
    }

    /**
     * Written in a body, the byte no text holds is refused on the field carrying it, however deep it sits.
     *
     * @param array<string, mixed> $body
     */
    #[TestWith(['POST', 'customers', ['name' => "Garage\0Martin"], 'name'])]
    #[TestWith(['POST', 'customers', ['name' => 'Garage Martin', 'customFields' => ['note' => "a\0b"]], 'customFields.note'])]
    #[TestWith(['POST', 'customers', ['name' => 'Garage Martin', 'taxComponentIds' => ["a\0b"]], 'taxComponentIds[0]'])]
    #[TestWith(['POST', 'customers', ['name' => 'Garage Martin', 'lines' => [['note' => "a\0b"]]], 'lines[0][note]'])]
    #[TestWith(['PUT', 'settings/document.printed_notes', ['level' => 'company', 'value' => "a\0b"], 'value'])]
    public function testATextTheDatabaseCannotHoldIsRefusedOnItsField(string $method, string $path, array $body, string $field): void
    {
        $this->sendJson($method, $this->path($path), $body);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => $field, 'reason' => 'invalid_value', 'params' => []]], $this->refusals());
    }

    /** A controller of its own answers it as a resource does, whatever its route says of how it answers. */
    public function testAPlainRouteRefusesItAsAResourceDoes(): void
    {
        $this->postJson($this->path('record-removals'), ['subject' => 'customer', 'ids' => ["a\0b"]]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'ids[0]', 'reason' => 'invalid_value', 'params' => []]], $this->refusals());
    }

    /** What a person wrote about that byte, or a line they broke, is a text as any other. */
    public function testATextNamingTheByteIsKeptAsWritten(): void
    {
        $this->sendJson('PUT', $this->path('settings/document.printed_notes'), ['level' => 'company', 'value' => "Le code \\u0000\nest « nul »."]);

        self::assertResponseIsSuccessful();
    }

    private function path(string $rest): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$rest;
    }
}
