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
use App\ImportExport\Domain\Repository\ImportJobRepository;
use App\ImportExport\Domain\ValueObject\ImportJobStatus;
use App\ImportExport\Infrastructure\Messenger\ImportToRun;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Application\RealtimePublisher;
use App\Shared\Infrastructure\ApiPlatform\Output\StorageFullProblem;
use App\Shared\Infrastructure\Http\ReceivedFile;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Support\RecordingRealtimePublisher;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;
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
    /** What the worker says live, heard by a case that keeps one kernel from its sending to the run. */
    private RecordingRealtimePublisher $publisher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->publisher = new RecordingRealtimePublisher();
        static::getContainer()->set(RealtimePublisher::class, $this->publisher);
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

    /** The screen waiting on a job hears it end, whichever way it ends, and nobody else's screen hears of it. */
    public function testAJobsEndIsSaidToWhoeverSentItHoweverItEnds(): void
    {
        // One kernel from the sending to the run, whose live changes the recorder hears.
        $this->client->disableReboot();

        $done = $this->send('product-categories', "name,parent\nQuincaillerie,\n");
        $this->deliverQueued();
        $refused = $this->send('product-categories', "name,parent\nVisserie,\n");
        $this->em()->getConnection()->executeStatement('DELETE FROM membership WHERE user_id = :user', ['user' => $this->buyer->getId()->toRfc4122()]);
        $this->deliverQueued();

        self::assertSame(['done', 'refused'], [$this->stored($done)['status'], $this->stored($refused)['status']]);
        $ended = array_values(array_filter($this->publisher->pushed, static fn (array $push): bool => 'import_job' === ($push['data']['kind'] ?? null)));
        self::assertSame(
            [['user:'.$this->buyer->getId()->toRfc4122(), $done, 'import_job.ended'], ['user:'.$this->buyer->getId()->toRfc4122(), $refused, 'import_job.ended']],
            \array_map(static fn (array $push): array => [$push['channel'], $push['data']['id'] ?? null, $push['data']['action'] ?? null], $ended),
        );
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
        self::assertSame([[2, 'parent', 'unknown_category']], \array_map(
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

    /** The contract declares it an object, which PHP writes as a list when it is empty. */
    public function testWhatARejectionNamesIsAnObjectEvenWhenItNamesNothing(): void
    {
        $file = "name,parent\nQuincaillerie,\n";
        $this->send('product-categories', $file);
        $this->deliverQueued();
        $job = $this->send('product-categories', $file."Quincaillerie,\n", dryRun: true);
        $this->deliverQueued();

        $this->job($job);

        $answer = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('"params":{}', $answer);
        self::assertStringNotContainsString('"params":[]', $answer);
    }

    public function testAFileTheRequestCannotReadIsRefusedThereAndQueuesNothing(): void
    {
        $this->uploadFile($this->companyPath().'/import-jobs/product-categories', 'categories.pdf', 'x', 'file', ['mode' => 'create']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(0, $this->deliverQueued());
    }

    /**
     * A file the server could not take in is refused in words, though the key naming the attempt is read before the
     * route: a disk with no room says so, and a file cut short is asked for again.
     */
    public function testAFileTheServerCouldNotReceiveIsRefusedInWordsAndQueuesNothing(): void
    {
        $path = $this->companyPath().'/import-jobs/product-categories';

        $this->uploadNotReceived($path, 'categories.csv', \UPLOAD_ERR_CANT_WRITE, ['mode' => 'create']);
        self::assertResponseStatusCodeSame(507);
        self::assertSame(StorageFullProblem::TYPE, $this->json()['type'] ?? null);

        $this->uploadNotReceived($path, 'categories.csv', \UPLOAD_ERR_PARTIAL, ['mode' => 'create']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(ReceivedFile::NOT_RECEIVED, $this->refusalOf('file')[0]);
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

    /**
     * An end that ends nothing leaves what the job keeps: a second delivery of its message, or a worker finding the job
     * taken while another finished it, never takes the file a done job made for its person to fetch.
     */
    public function testALateEndLeavesTheFileADoneJobKeeps(): void
    {
        $this->stepUp(self::PASSWORD);
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/exports/product-categories.csv', null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $id = $this->json()['id'] ?? null;
        $file = $this->json()['file'] ?? null;
        self::assertIsString($id);
        self::assertIsString($file);
        $this->deliverQueued();
        self::assertSame('done', $this->stored($id)['status']);

        static::getContainer()->get(ImportJobRepository::class)->end(Uuid::fromString($id), ImportJobStatus::Failed, 'worker_stopped', null, null, self::heldNow());

        self::assertSame('done', $this->stored($id)['status']);
        $this->client->request('GET', $file);
        self::assertResponseIsSuccessful('the file made stays for its person');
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

    public function testAJobWhoseWriteTheDatabaseRefusesEndsAsFailedAndIsSaid(): void
    {
        $this->client->disableReboot();
        $job = $this->send('product-categories', "name,parent\nRefusée,\n");
        // A write refused in the middle of the flush, which closes the entity manager the end is then written through.
        $this->em()->getEventManager()->addEventListener(Events::postPersist, new class {
            public function postPersist(PostPersistEventArgs $args): void
            {
                if ($args->getObject() instanceof ProductCategory) {
                    throw new \RuntimeException('Refused by the database.');
                }
            }
        });

        $this->deliverQueued();

        $row = $this->stored($job);
        self::assertSame(['failed', 'failed'], [$row['status'], $row['reason']]);
        self::assertSame([$job], array_values(\array_map(
            static fn (array $push): mixed => $push['data']['id'] ?? null,
            array_filter($this->publisher->pushed, static fn (array $push): bool => 'import_job' === ($push['data']['kind'] ?? null)),
        )));
    }

    public function testAJobWhoseFlushFailsBeforeWritingEndsAsFailed(): void
    {
        $this->client->disableReboot();
        $job = $this->send('product-categories', "name,parent\nRefusée,\n");
        // Refused before the flush writes anything, which leaves the entity manager open with the category still to
        // insert: the end, written through it, would flush it again.
        $this->em()->getEventManager()->addEventListener(Events::onFlush, new class {
            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if ($entity instanceof ProductCategory) {
                        throw new \RuntimeException('Refused before the write.');
                    }
                }
            }
        });

        $this->deliverQueued();

        $row = $this->stored($job);
        self::assertSame(['failed', 'failed'], [$row['status'], $row['reason']]);
    }

    /**
     * Every file the screen sends runs on the worker, where nobody is signed in: what an import asks of the person
     * (whether they read costs, which a products file, a product's vendors, a purchase history and an opening stock ask)
     * is answered for whoever sent it, as their own request would.
     */
    public function testEverySubjectIsImportedByTheWorkerAsItsSender(): void
    {
        // A customer takes the preset's default regime, which the platform keeps as a row of its own.
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, self::heldNow()));
        $this->em()->flush();
        // The establishment's own place, « 000 », which the stock file names.
        static::getContainer()->get(ManageStockLocations::class)->defaultOf(static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0]);
        $this->em()->flush();
        $this->createUser('keeper@twes.local', self::PASSWORD, $this->company, ['customer.read', 'customer.write', 'vendor.read', 'vendor.write', 'product.read', 'product.write', 'product.cost.read', 'stock.read', 'stock.write'], 'keeper');
        $this->login('keeper@twes.local', self::PASSWORD);
        self::assertResponseIsSuccessful();

        $ended = [];
        foreach ([
            'customers' => "number,name,kind\nCLI-0001,Carthage Conseil,individual\n",
            'vendors' => "number,name\nF-001,Sotumag\n",
            'product-categories' => "name,parent\nVisserie,\n",
            'products' => "reference,name,unit_code,unit_price_net,cost_price\nP-1,Vis 6x40,H87,1.000,0.400\n",
            'product-vendors' => "product_reference,vendor_number,vendor_code\nP-1,F-001,SOT-1\n",
            'purchase-history' => "product_reference,vendor_number,date,invoice_number,quantity,unit_cost\nP-1,F-001,2025-06-10,FA-12,72,0.410\n",
            'opening-stock' => "reference,location_code,stock_add\nP-1,000,10\n",
        ] as $subject => $file) {
            $job = $this->send($subject, $file);
            $this->deliverQueued();
            $read = $this->job($job);
            $report = $read['report'] ?? null;
            $ended[$subject] = [$read['status'] ?? null, $read['reason'] ?? null, \is_array($report) ? ($report['rejected'] ?? null) : null];
        }

        self::assertSame(array_fill_keys(['customers', 'vendors', 'product-categories', 'products', 'product-vendors', 'purchase-history', 'opening-stock'], ['done', null, []]), $ended);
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

    /**
     * Read from the database each time: a job's state changes between two reads.
     *
     * @return array{status: mixed, reason: mixed}
     *
     * @phpstan-impure
     */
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
