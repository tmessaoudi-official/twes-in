<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\DemoCompanies;
use App\DataFixtures\Scale\MakeSmallCompaniesCommand;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Tenancy\Application\Company\SellerIdentity;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Many small companies beside each other, for the load script: each a real one, with an owner of its own. */
final class SmallCompaniesTest extends ApiTestCase
{
    public function testEachCompanyIsWorkedInByItsOwnOwnerAndASecondRunAddsOnlyWhatIsMissing(): void
    {
        $this->createUser(DemoCompanies::OPERATOR, 'operator-secret', operator: true);

        self::assertStringContainsString('2 small companies made', $this->make('2')->getDisplay());
        self::assertStringContainsString('1 small companies made', $this->make('3')->getDisplay(), 'the two there already are left as they are');

        $this->login(MakeSmallCompaniesCommand::ownerOf(3), DemoCompanies::TESTER_PASSWORD);
        $this->getJson('/api/me/companies');
        self::assertResponseIsSuccessful();
        self::assertSame([MakeSmallCompaniesCommand::nameOf(3)], array_column($this->jsonList(), 'name'), 'an owner sees their own company and no other');
        $third = static::getContainer()->get(CompanyRepository::class)->ofName(MakeSmallCompaniesCommand::nameOf(3));
        self::assertNotNull($third);
        self::assertSame([], SellerIdentity::missing($third, static::getContainer()->get(FiscalPresets::class)->get('TN')), 'and may issue an invoice at once');
    }

    public function testItSaysWhatIsMissingBeforeItMakesAny(): void
    {
        $tester = $this->make('2');

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('app:seed', $tester->getDisplay());

        self::assertSame(1, $this->make('0')->getStatusCode());
        self::assertSame(1, $this->make('plenty')->getStatusCode());
    }

    private function make(string $companies): CommandTester
    {
        $tester = new CommandTester((new Application(static::$kernel ?? throw new \LogicException('kernel not booted')))->find('app:scale:companies'));
        $tester->execute(['--companies' => $companies]);

        return $tester;
    }
}
