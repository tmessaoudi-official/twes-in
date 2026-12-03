<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Module\Invoices\Application\Reminder\LateFeeTaxesNamed;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;

/**
 * The taxes a late fee's line carries (docs/SPEC.md § 7, 2026-11-18 11:25, A60) are the company's own, named by code:
 * the save refuses a code the company has no tax under, a tax it retired, one charged on the whole document rather than
 * on a line, and a tax named twice, each naming the code, so no fee is later drafted on what the save let through.
 */
final class LateFeeTaxesSettingTest extends ApiTestCase
{
    private const string KEY = 'late_fees.line_taxes';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->createUser('owner@acme.local', 'password-1234', $this->company, ['*'], 'owner');
        $this->login('owner@acme.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    public function testNoTaxIsTodaysDefaultAndTheCompanysLineTaxesAreTaken(): void
    {
        $this->getJson($this->path().'?chain=parties');
        self::assertResponseIsSuccessful();
        $row = array_values(array_filter($this->jsonList(), static fn (array $row): bool => self::KEY === $row['key']))[0] ?? null;
        self::assertNotNull($row, 'the setting is offered with the parties');
        self::assertSame([[], []], [$row['value'], $row['default']], 'a fee carries no tax until the company names one');

        $this->put(['TVA19', 'FODEC']);
        self::assertResponseIsSuccessful();
        $this->put([]);
        self::assertResponseIsSuccessful();
    }

    /**
     * @param list<mixed>               $value
     * @param array<string, string|int> $params
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testWhatNoFeeCouldCarryIsRefusedNamingTheTax(array $value, string $reason, array $params): void
    {
        $this->em()->getConnection()->executeStatement("UPDATE tax_component SET is_active = false WHERE company_id = :c AND code = 'TVA7'", ['c' => $this->company->getId()->toRfc4122()]);

        $this->put($value);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => self::KEY, 'reason' => $reason, 'params' => $params]], $this->refusals());
    }

    /** @return iterable<string, array{list<mixed>, string, array<string, string|int>}> */
    public static function refused(): iterable
    {
        yield 'a code the company has no tax under' => [['TVA19', 'NOPE'], LateFeeTaxesNamed::UNKNOWN, ['tax' => 'NOPE']];
        yield 'a tax retired' => [['TVA7'], LateFeeTaxesNamed::RETIRED, ['tax' => 'TVA7']];
        yield 'the stamp, charged once per document' => [['TIMBRE'], LateFeeTaxesNamed::NOT_ON_LINES, ['tax' => 'TIMBRE']];
        yield 'a withholding, on the total' => [['RS1'], LateFeeTaxesNamed::NOT_ON_LINES, ['tax' => 'RS1']];
        yield 'a tax named twice' => [['FODEC', 'FODEC'], LateFeeTaxesNamed::TWICE, ['tax' => 'FODEC']];
        yield 'something other than a code' => [[19], LateFeeTaxesNamed::UNKNOWN, ['tax' => '19']];
    }

    public function testAListOfCodesIsAskedNotAnObject(): void
    {
        $this->sendJson('PUT', $this->path().'/'.self::KEY, ['level' => 'company', 'value' => ['vat' => 'TVA19']]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(LateFeeTaxesNamed::UNKNOWN, $this->refusals()[0]['reason'] ?? null);
    }

    /** @param list<mixed> $value */
    private function put(array $value): void
    {
        $this->sendJson('PUT', $this->path().'/'.self::KEY, ['level' => 'company', 'value' => $value]);
    }

    private function path(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/settings';
    }
}
