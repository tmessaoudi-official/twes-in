<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Demo\Application\RemoveSandboxes;
use App\Erasure\Application\EndDueErasures;
use App\Erasure\Domain\Model\DataErasure;
use App\Files\Application\Files;
use App\Files\Application\FileStorage;
use App\Files\Domain\Model\StoredFile;
use App\Identity\Application\Account\FinalizeAccountDeletions;
use App\Records\Application\EndDueRemovals;
use App\Records\Domain\Model\RecordRemoval;
use App\Tenancy\Application\Closing\RemoveClosedCompanies;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\RefusedFlush;
use App\Tests\Support\StorageDeletingNothing;
use Symfony\Component\Uid\Uuid;

/**
 * A clean-up pass takes each item on its own: one that fails waits for the next pass and keeps none of the others
 * waiting, and bytes the storage refuses to delete are left to the hourly task taking those no row names.
 */
final class CleanUpPassIsolationTest extends ApiTestCase
{
    use MakesSandboxes;

    public function testDeletesPastTheirWindow(): void
    {
        foreach (['Un', 'Deux', 'Trois'] as $name) {
            $company = $this->createCompany($name);
            $removal = new RecordRemoval(Uuid::v7(), $company, 'quote', [['id' => Uuid::v7()->toRfc4122(), 'label' => 'DEV-1']], null, self::heldNow()->modify('-2 days'), new \DateInterval('PT24H'));
            $this->em()->persist($removal);
            $this->em()->flush();
            $this->copied('record_removal_row', 'removal_id', $removal->getId(), $this->filed($company));
        }

        $this->onePassEndsAllButTheFirst(EndDueRemovals::ENDED, static fn (): int => static::getContainer()->get(EndDueRemovals::class)->handle(), 2);
    }

    public function testErasuresPastTheirWindow(): void
    {
        foreach (['Un', 'Deux', 'Trois'] as $name) {
            $company = $this->createCompany($name);
            $erasure = new DataErasure(Uuid::v7(), $company, ['drafts'], [], null, self::heldNow()->modify('-2 days'), new \DateInterval('PT24H'));
            $this->em()->persist($erasure);
            $this->em()->flush();
            $this->copied('data_erasure_row', 'erasure_id', $erasure->getId(), $this->filed($company));
        }

        $this->onePassEndsAllButTheFirst(EndDueErasures::ENDED, static fn (): int => static::getContainer()->get(EndDueErasures::class)->handle(), 2);
    }

    public function testClosedCompaniesPastTheirKeepingTime(): void
    {
        foreach (['Un', 'Deux', 'Trois'] as $name) {
            $this->filed($company = $this->createCompany($name));
            $this->em()->getConnection()->executeStatement("UPDATE company SET status = 'closed', closed_down_at = ?, retain_until = ?, removal_told_at = ? WHERE id = ?", [self::apiNow('-11 years'), self::dayOf($company, '-1 month'), self::apiNow(), $company->getId()->toRfc4122()]);
        }

        $this->onePassEndsAllButTheFirst(RemoveClosedCompanies::REMOVED, static fn (): int => static::getContainer()->get(RemoveClosedCompanies::class)->handle(), 2);
    }

    public function testSandboxesStoppedHalfway(): void
    {
        foreach (['TN', 'FR', 'TN'] as $country) {
            $sandbox = $this->openedSandbox($country, '-2 hours');
            $this->em()->flush();
            $companyId = $sandbox->getCompanyId();
            self::assertNotNull($companyId);
            $this->filed($this->em()->find(Company::class, $companyId) ?? self::fail('no company'));
        }

        $this->onePassEndsAllButTheFirst(RemoveSandboxes::REMOVED, static fn (): int => static::getContainer()->get(RemoveSandboxes::class)->stale(), 2);
    }

    public function testAccountsWhoseDeletionIsFinal(): void
    {
        foreach (['un@twes.local', 'deux@twes.local', 'trois@twes.local'] as $email) {
            $this->createUser($email, 'password-1234', $this->createCompany($email), [], 'member')->requestDeletion(self::heldNow()->modify('-9 days'), self::heldNow()->modify('-2 days'));
        }
        $this->em()->flush();

        $this->onePassEndsAllButTheFirst(FinalizeAccountDeletions::DELETED, static fn (): int => static::getContainer()->get(FinalizeAccountDeletions::class)->handle()['deleted'], 0);
    }

    /** @param callable(): int $pass how many it ended */
    private function onePassEndsAllButTheFirst(string $action, callable $pass, int $files): void
    {
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $storage = new StorageDeletingNothing();
        static::getContainer()->set(FileStorage::class, $storage);

        self::assertSame(2, RefusedFlush::ofTheFirst($action)->during($this->em(), $pass), 'the two after the one refused');
        self::assertCount($files, $storage->asked, 'their bytes were tried, after their records had gone');
        self::assertSame(1, $pass(), 'the one refused waits for the next pass alone');
        self::assertSame(0, $pass());
    }

    private function filed(Company $company): StoredFile
    {
        return static::getContainer()->get(Files::class)->store($company, 'plan.pdf', 'application/pdf', '%PDF-1.7', null);
    }

    /** The undo's copy of an attachment taken off with its record: the only row still naming its file. */
    private function copied(string $table, string $owner, Uuid $id, StoredFile $file): void
    {
        $row = ['id' => Uuid::v7()->toRfc4122(), 'table_name' => 'attachment', 'step' => 0, 'snapshot' => json_encode(['file_id' => $file->getId()->toRfc4122()], \JSON_THROW_ON_ERROR), $owner => $id->toRfc4122(), 'company_id' => $file->getCompany()->getId()->toRfc4122()];
        $this->em()->getConnection()->insert($table, 'data_erasure_row' === $table ? [...$row, 'kind' => 'row'] : $row);
    }
}
