<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Identity\Domain\Model\User;
use App\ImportExport\Infrastructure\Messenger\ImportToRun;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Uid\Uuid;

/**
 * A file sent to be imported is a job the worker runs, for the company and the person who sent it, judged again when
 * it runs: the request checks the file and its options and answers at once, and the job says what came of it.
 */
final class ImportJobTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    private Company $company;
    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->em()->persist(ProductCategory::create($this->company, 'Outillage', null, self::heldNow()));
        $this->em()->flush();
        $this->buyer = $this->createUser('buyer@twes.local', self::PASSWORD, $this->company, ['product.read', 'product.write', 'vendor.read', 'vendor.write'], 'member');
        $this->login('buyer@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();
    }

    public function testAFileSentIsImportedByTheWorkerAndTheJobSaysWhatCameOfIt(): void
    {
        $job = $this->send('product-categories', "name,parent\nQuincaillerie,\nVisserie,Quincaillerie\nPerceuses,Outillage\n");

        // Read without a request: one would boot the kernel again, and the queue held in memory with it.
        self::assertSame('queued', $this->stored($job)['status']);
        self::assertSame(['Outillage' => null], $this->tree(), 'nothing is imported before the worker runs it');

        self::assertSame(1, $this->deliverQueued());

        $read = $this->job($job);
        self::assertSame('done', $read['status']);
        self::assertNull($read['reason']);
        $report = $this->arrayAt($read, 'report');
        self::assertSame([true, [2, 3, 4], []], [$report['committed'] ?? null, $report['created'] ?? null, $report['rejected'] ?? null]);
        self::assertIsString($report['run'] ?? null);
        self::assertSame(['Outillage' => null, 'Perceuses' => 'Outillage', 'Quincaillerie' => null, 'Visserie' => 'Quincaillerie'], $this->tree());
    }

    public function testAPreviewRunByTheWorkerKeepsNothingAndTheImportAfterItKeepsItOnce(): void
    {
        $file = "name,parent\nQuincaillerie,\nVisserie,Quincaillerie\n";
        $preview = $this->send('product-categories', $file, dryRun: true);
        $this->deliverQueued();

        $report = $this->arrayAt($this->job($preview), 'report');
        self::assertSame([false, [2, 3]], [$report['committed'] ?? null, $report['created'] ?? null]);
        self::assertSame(['Outillage' => null], $this->tree(), 'a preview run by the worker leaves nothing behind');

        // The same worker, the next message: what the preview wrote and rolled back is not written by the import after it.
        $import = $this->send('product-categories', $file);
        $this->deliverQueued();

        self::assertSame('done', $this->job($import)['status']);
        self::assertSame(['Outillage' => null, 'Quincaillerie' => null, 'Visserie' => 'Quincaillerie'], $this->tree());
    }

    public function testARowNamingAnotherCompanysCategoryIsRefusedAsUnknown(): void
    {
        $other = $this->createCompany('Ailleurs');
        $this->em()->persist(ProductCategory::create($other, 'Jardinage', null, self::heldNow()));
        $this->em()->flush();

        $job = $this->send('product-categories', "name,parent\nTondeuses,Jardinage\n");
        $this->deliverQueued();

        $rejected = $this->arrayAt($this->job($job), 'report')['rejected'] ?? null;
        self::assertIsArray($rejected);
        self::assertSame([[2, 'parent', 'unknown_category']], array_map(
            static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null] : [],
            $rejected,
        ));
    }

    public function testAJobWhosePersonLeftTheCompanyMeanwhileIsRefusedAndImportsNothing(): void
    {
        $job = $this->send('product-categories', "name,parent\nQuincaillerie,\n");
        $this->em()->getConnection()->executeStatement('DELETE FROM membership WHERE user_id = :user', ['user' => $this->buyer->getId()->toRfc4122()]);

        $this->deliverQueued();

        self::assertSame(['Outillage' => null], $this->tree());
        $row = $this->stored($job);
        self::assertSame(['refused', 'not_a_member'], [$row['status'], $row['reason']]);
    }

    public function testAJobIsReadOnlyByWhoeverSentIt(): void
    {
        $job = $this->send('product-categories', "name,parent\nQuincaillerie,\n");
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        $this->createUser('other@twes.local', self::PASSWORD, $company, ['product.read', 'product.write'], 'colleague');
        $this->login('other@twes.local', self::PASSWORD);

        $this->getJson($this->companyPath().'/import-jobs/'.$job);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAFileTheRequestCannotReadIsRefusedThereAndQueuesNothing(): void
    {
        $this->uploadFile($this->companyPath().'/import-jobs/product-categories', 'categories.pdf', 'x', 'file', ['mode' => 'create']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(0, $this->deliverQueued());
    }

    public function testBankDetailsAreImportedOnAProofGivenBeforeTheFileWasSentHoweverLongTheWait(): void
    {
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->stepUp(self::PASSWORD);
        $job = $this->send('vendors', "number,name,iban,bic\nFRN-0001,Aciers du Sud,TN5910006035183598478831,BIATTNTT\n");
        // The proof was judged when the file was sent: a worker reaching it after the proof's few minutes still runs it.
        $this->moveClock('+1 hour');

        $this->deliverQueued();

        self::assertSame('done', $this->job($job)['status']);
    }

    public function testBankDetailsSentWithoutAProofEndTheJobAskingForOneAndImportNothing(): void
    {
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $job = $this->send('vendors', "number,name,iban,bic\nFRN-0001,Aciers du Sud,TN5910006035183598478831,BIATTNTT\n");

        $this->deliverQueued();

        $read = $this->job($job);
        self::assertSame(['step_up_required', 'step_up_required'], [$read['status'], $read['reason']]);
        self::assertSame(0, $this->counted('SELECT count(*) FROM vendor WHERE company_id = :company', ['company' => $this->company->getId()->toRfc4122()]));
    }

    public function testAJobFoundAlreadyRunningIsEndedAsStoppedRatherThanRunAgain(): void
    {
        $job = $this->send('product-categories', "name,parent\nQuincaillerie,\n");
        // Its worker died holding it: the message is handed out again with the job still marked as running.
        $this->em()->getConnection()->executeStatement("UPDATE import_job SET status = 'running' WHERE id = :id", ['id' => $job]);

        $this->deliverQueued();

        self::assertSame(['Outillage' => null], $this->tree());
        $row = $this->stored($job);
        self::assertSame(['failed', 'worker_stopped'], [$row['status'], $row['reason']]);
    }

    public function testAJobWhoseRunFailsUnexpectedlyEndsAsFailed(): void
    {
        $job = $this->send('product-categories', "name,parent\nQuincaillerie,\n");
        // Its file gone from under it: the worker cannot run it, and says so rather than leave it waiting.
        $this->em()->getConnection()->executeStatement('DELETE FROM import_job_file WHERE job_id = :id', ['id' => $job]);

        $this->deliverQueued();

        $row = $this->stored($job);
        self::assertSame(['failed', 'failed'], [$row['status'], $row['reason']]);
    }

    public function testAJobAlreadyEndedIsNotRunAgainWhenItsMessageComesBack(): void
    {
        $job = $this->send('product-categories', "name,parent\nQuincaillerie,\n");
        $this->deliverQueued();
        self::assertSame('done', $this->job($job)['status']);

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new ImportToRun(Uuid::fromString($job)), [new ReceivedStamp('imports')]);

        self::assertSame('done', $this->stored($job)['status']);
        self::assertSame(1, $this->counted('SELECT count(*) FROM import_run WHERE company_id = :company', ['company' => $this->company->getId()->toRfc4122()]));
    }

    public function testAnEndedJobKeepsNoFile(): void
    {
        $job = $this->send('product-categories', "name,parent\nQuincaillerie,\n");
        self::assertSame(1, $this->counted('SELECT count(*) FROM import_job_file WHERE job_id = :id', ['id' => $job]));

        $this->deliverQueued();

        self::assertSame(0, $this->counted('SELECT count(*) FROM import_job_file WHERE job_id = :id', ['id' => $job]));
    }

    /** The job's id, once the request took the file. */
    private function send(string $subject, string $contents, bool $dryRun = false): string
    {
        $this->uploadFile($this->companyPath().'/import-jobs/'.$subject, $subject.'.csv', $contents, 'file', ['mode' => 'create', 'dryRun' => $dryRun ? '1' : '0']);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $id = $this->json()['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /** @return array<string, mixed> */
    private function job(string $id): array
    {
        $this->getJson($this->companyPath().'/import-jobs/'.$id);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @return array{status: mixed, reason: mixed} */
    private function stored(string $id): array
    {
        $row = $this->em()->getConnection()->fetchAssociative('SELECT status, reason FROM import_job WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);

        return ['status' => $row['status'] ?? null, 'reason' => $row['reason'] ?? null];
    }

    /** @param array<string, string> $parameters */
    private function counted(string $sql, array $parameters): int
    {
        $count = $this->em()->getConnection()->fetchOne($sql, $parameters);
        self::assertIsInt($count);

        return $count;
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    /** @return array<string, ?string> */
    private function tree(): array
    {
        $this->em()->clear();
        $tree = [];
        foreach ($this->em()->getRepository(ProductCategory::class)->findBy(['company' => $this->company->getId()]) as $category) {
            $tree[$category->getName()] = $category->getParent()?->getName();
        }
        ksort($tree);

        return $tree;
    }
}
