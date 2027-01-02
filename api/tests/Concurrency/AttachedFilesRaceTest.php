<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Module\Expenses\Application\ExpenseInput;
use App\Module\Expenses\Application\ManageExpenseCategories;
use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Expenses\Domain\ValueObject\ExpenseDetails;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\Signal;
use App\Tests\Concurrency\Support\Steps\ChangeAnExpensesFiles;
use App\Tests\Concurrency\Support\Steps\ChangeTheLogo;
use App\Tests\Functional\ApiTestCase;
use App\Tests\Support\MakesPictures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What a record says of its files holds while two people change them at once: an expense in the books keeps the files it
 * was recorded with, and a company has one logo. No file's row says either, so the record itself is held (`ManageExpenses`,
 * `CompanyLogo`) before its files are read: without it each case is red.
 */
final class AttachedFilesRaceTest extends ApiTestCase
{
    use MakesPictures;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Race '.bin2hex(random_bytes(6)));
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
    }

    /** @return iterable<string, array{string}> */
    public static function changesOfAFile(): iterable
    {
        yield 'taken off' => ['detach'];
        yield 'put back' => ['restore'];
    }

    #[DataProvider('changesOfAFile')]
    public function testAnExpenseRecordedMeanwhileKeepsTheFilesItWasRecordedWith(string $act): void
    {
        $manage = static::getContainer()->get(ManageExpenses::class);
        $category = static::getContainer()->get(ManageExpenseCategories::class)->create($this->company, 'Loyers', null, true, null)->getId();
        $expense = $manage->create($this->company, new ExpenseInput(new ExpenseDetails(self::dayAsDate($this->company), 'Loyer'), [['amountNet' => '500', 'taxComponentIds' => []]], categoryId: $category), null)->getId();
        $attachment = $manage->attach($this->company, $expense, 'recu.jpg', self::jpeg(64, 48), null)->getId();
        if ('restore' === $act) {
            $manage->detach($this->company, $expense, $attachment, null);
        }

        $outcomes = Race::run(ChangeAnExpensesFiles::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'signal' => Signal::draw(), 'expense' => $expense->toRfc4122(), 'attachment' => $attachment->toRfc4122(), 'act' => $act]);

        self::assertSame([Outcome::OK, Outcome::ERROR], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), self::said($outcomes));
        self::assertStringContainsString('ExpenseTransitionRefused', $outcomes[1]->message, self::said($outcomes));
        self::assertSame('detach' === $act ? 1 : 0, $this->standing($expense->toRfc4122()), 'the files it was recorded with');
    }

    /** @return iterable<string, array{string, string, int}> the two acts, and which racer's logo stands after both */
    public static function changesOfTheLogo(): iterable
    {
        yield 'two pictures given' => ['set', 'set', 1];
        yield 'a picture given, the one before put back' => ['set', 'restore', 1];
        yield 'the one before put back, a picture given' => ['restore', 'set', 1];
        yield 'a picture given, the logo taken off' => ['set', 'remove', 1];
        yield 'the logo taken off, a picture given' => ['remove', 'set', 1];
    }

    /** The later act stands alone, as it does when the two come one after the other. */
    #[DataProvider('changesOfTheLogo')]
    public function testTheLogoChangedTwiceAtOnceIsTheLaterOneAlone(string $first, string $second, int $standing): void
    {
        $logo = static::getContainer()->get(CompanyLogo::class);
        $before = $logo->set($this->company, 'before.jpg', self::jpeg(64, 48), null)->getId()->toRfc4122();
        $logo->set($this->company, 'now.jpg', self::jpeg(48, 64), null);

        $outcomes = Race::run(ChangeTheLogo::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'signal' => Signal::draw(), 'acts' => [$first, $second], 'logo' => $before]);

        self::assertSame([Outcome::OK, Outcome::OK], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), self::said($outcomes));
        $this->em()->clear();
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        self::assertSame($outcomes[$standing]->value, $logo->current($company)?->getId()->toRfc4122(), 'the later act stands: '.self::said($outcomes));
        self::assertSame('remove' === $second ? 0 : 1, $this->standing($this->company->getId()->toRfc4122()), 'and stands alone');
    }

    private function standing(string $record): int
    {
        return Rows::int($this->em()->getConnection()->fetchOne('SELECT count(*) FROM attachment WHERE entity_id = ? AND removed_at IS NULL', [$record]));
    }

    /** @param list<Outcome> $outcomes */
    private static function said(array $outcomes): string
    {
        return implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
    }
}
