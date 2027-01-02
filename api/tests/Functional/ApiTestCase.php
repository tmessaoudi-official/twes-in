<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Application\PasswordHasher;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\ValueObject\Email;
use App\Identity\Infrastructure\Mail\SecurityNoticeToMail;
use App\Identity\Infrastructure\Mfa\OtphpTotpCodes;
use App\Identity\Infrastructure\Mfa\SodiumSecretCipher;
use App\Identity\Infrastructure\Security\CsrfRequestListener;
use App\Inbox\Domain\Repository\InboxRepository;
use App\Inbox\Infrastructure\Doctrine\DoctrineInboxRepository;
use App\Legal\Application\SeedLegalDrafts;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Shared\Infrastructure\Effects\EffectsAnswer;
use App\Shared\Infrastructure\Submissions\Submissions;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tenancy\Domain\ValueObject\Permission;
use App\Tests\Support\Events\HandOverEvents;
use App\Tests\Support\InboxDown;
use App\Tests\Support\MailServerDown;
use App\Tests\Support\PastFiscalGuard;
use App\Tests\Support\WritesInATransaction;
use App\Texts\Application\OverrideText;
use App\Texts\Domain\Repository\TextOverrideRepository;
use App\Texts\Domain\ValueObject\TextAddress;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Functional tests talk to the API the way the SPA does: JSON bodies, a random csrf-token header on every
 * unsafe request, cookies kept between requests. Rows are created through the entity manager and rolled back by dama.
 */
abstract class ApiTestCase extends WebTestCase
{
    use ClockSensitiveTrait;
    use PastFiscalGuard;
    use WritesInATransaction;

    /** The authenticator createUser enrols; .env.test's key encrypts it. */
    protected const string AUTHENTICATOR_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /** The session cookie as the browser holds it. */
    protected const string SESSION_COOKIE = '__Host-twes_session';
    private const string MFA_TEST_KEY = 'Fh0hAlB8Q7xUq0mJ0zRz2s4vXn6yKbPd8eGtWc3AjQY=';

    protected KernelBrowser $client;

    /** @var array<string, true> the addresses createUser enrolled, whose login() goes through the code step */
    private array $enrolled = [];

    /** The address login() last signed in, whose step-up sends the authenticator code beside the password where it is enrolled. */
    private ?string $signedIn = null;

    /** The instant setUp held the clock at, from which moveClock() counts. */
    private \DateTimeImmutable $heldSince;

    /** The 202 that queued the last job followed (an import, its undo, a restore), while it is the client's answer. */
    private static ?Response $jobAnswer = null;

    /** @var array{status: string, reason: ?string, report: ?array<string, mixed>, preview: bool, effects: list<mixed>}|null that job, ended */
    private ?array $endedJob = null;

    protected function setUp(): void
    {
        // The clock the API reads stands still for the case, on a whole second: a day the test reads and the request
        // sending it are one instant, so midnight in Tunis never falls between them, and apiNow() writes that very
        // second. ClockSensitiveTrait puts the clock back after the case; a case moves it with self::mockTime('+…').
        // test-clock: the wall's now, which the case's clock is held at
        $this->heldSince = new \DateTimeImmutable('@'.new \DateTimeImmutable()->getTimestamp());
        self::mockTime($this->heldSince);
        self::$jobAnswer = null;
        $this->client = static::createClient();
        // Every request from a browser tab carries the site's origin; the CSRF manager checks it.
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        // Every request from the web names the screen's language, French unless the person chose another; the browser
        // kit would otherwise send its own « en-us », and the API answers in the language a request names.
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'fr');
        // The login limiter's counters live in a filesystem pool that outlives the transaction dama rolls back.
        static::getContainer()->get('cache.rate_limiter')->clear();
        HandOverEvents::forget();
    }

    /** A listener the outbox ran that failed reds the case, unless the case read it through listenerFailures(). */
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();
        self::assertSame([], HandOverEvents::takeFailures(), 'a listener the outbox ran failed, which the worker would retry and then set aside');
    }

    /**
     * The listeners that failed since the case began or this was last read, by name and what they threw: a case planning
     * a failure reads it here, and so expects it.
     *
     * @return list<string>
     */
    protected function listenerFailures(): array
    {
        return HandOverEvents::takeFailures();
    }

    /** Runs what the outbox holds, as the worker would, for a change a case made without a request; how many ran. */
    protected function handOverEvents(): int
    {
        return static::getContainer()->get(HandOverEvents::class)->run();
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** A one-pixel red picture, set as a company's logo where a test tells two logos apart by their bytes. */
    protected const string RED_LOGO = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGM4wcAAAAJcAMlDyBJGAAAAAElFTkSuQmCC';
    /** A one-pixel blue picture, the other of the two. */
    protected const string BLUE_LOGO = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYDgBAADMAMkncsFaAAAAAElFTkSuQmCC';

    /**
     * Sets a company's logo to a picture given in base64, through the container as it stands now (each request reboots
     * the kernel), and answers the id of its stored file; null removes the logo.
     */
    protected function companyLogo(Uuid $companyId, ?string $base64): ?Uuid
    {
        $company = $this->em()->find(Company::class, $companyId) ?? throw new \LogicException('No such company.');
        $logos = static::getContainer()->get(CompanyLogo::class);
        if (null === $base64) {
            $logos->remove($company, null);

            return null;
        }

        return $logos->set($company, 'logo.png', (string) base64_decode($base64, true), null)->getFile()->getId();
    }

    /**
     * Words a printed label (`pdf`, in French) for a company, or for the installation when no company is named, through
     * the container as it stands now; null takes the wording back.
     */
    protected function printedLabel(?Uuid $companyId, string $key, ?string $value): void
    {
        $company = null === $companyId ? null : ($this->em()->find(Company::class, $companyId) ?? throw new \LogicException('No such company.'));
        $texts = static::getContainer()->get(OverrideText::class);
        $address = new TextAddress('fr', 'pdf', $key);
        foreach (static::getContainer()->get(TextOverrideRepository::class)->of($company, $address->language) as $worded) {
            if ($worded->address() == $address) {
                $texts->reset($company, $address, $worded->getVersion(), null);
            }
        }
        if (null !== $value) {
            $texts->override($company, $address, $value, 0, null);
        }
    }

    /**
     * The version a record is stored at, which its revision sends back: a test of something other than the version
     * revises the record as it stands.
     */
    protected function storedVersion(string $table, string $id): int
    {
        $version = $this->em()->getConnection()->fetchOne(\sprintf('SELECT version FROM %s WHERE id = ?', $table), [$id]);
        self::assertIsInt($version, "$table $id carries a version");

        return $version;
    }

    /**
     * An operator gets an authenticator unless `$authenticator` says otherwise: every operator must carry one
     * (docs/SPEC.md § 7, 2026-09-15, S3), so a test of anything else signs them in the way they really sign in.
     *
     * @param list<string> $permissions
     */
    protected function createUser(string $email, string $password, ?Company $company = null, array $permissions = ['*'], string $roleName = Role::OWNER, bool $operator = false, bool $active = true, ?bool $authenticator = null): User
    {
        $em = $this->em();
        $user = new User(Email::fromString($email), ucfirst(strtok($email, '@') ?: 'User'), 'fr', self::heldNow());
        $user->setPasswordHash(static::getContainer()->get(PasswordHasher::class)->hash($password), self::heldNow());
        $user->setPlatformOperator($operator, self::heldNow());
        $user->setActive($active, self::heldNow());
        if ($authenticator ?? $operator) {
            $user->beginTotpEnrolment((new SodiumSecretCipher(self::MFA_TEST_KEY))->encrypt(self::AUTHENTICATOR_SECRET), self::heldNow());
            $user->confirmTotpEnrolment(self::spentTimestep(), self::heldNow());
            $this->enrolled[strtolower($email)] = true;
        }
        $em->persist($user);
        if (null !== $company) {
            $role = new Role($roleName, $permissions, $company, self::heldNow());
            $em->persist($role);
            $em->persist(new Membership($user, $company, $role, self::heldNow()));
        }
        $em->flush();

        return $user;
    }

    /**
     * Now as the API stamps it, its clock in UTC to the second, for a row a test writes in SQL beside the API's own
     * stamps: the database's `now()` is the test transaction's start, which can fall a second before a request the test
     * made since, so a row written « after » it would read as before it. Shifted (`-1 hour`), it is that moment from the
     * held instant, for a row placed before or after the API's.
     */
    protected static function apiNow(string $shift = 'now'): string
    {
        return self::heldNow()->modify($shift)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Now by the clock the API reads, which setUp holds still: what a test stamps beside the API's own stamps. */
    protected static function heldNow(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface(Clock::get()->now());
    }

    /**
     * Moves the clock the API reads to the case's start shifted (`+16 minutes`), held there: every move of a case counts
     * from the same instant, as the wall clock's would, where `mockTime('+…')` counts from the clock as it stands.
     */
    protected function moveClock(string $shift): void
    {
        self::mockTime($this->heldSince->modify($shift));
    }

    /** Back to the instant the case started at, for what the case does after a moved clock. */
    protected function clockBack(): void
    {
        self::mockTime($this->heldSince);
    }

    /** The authenticator's code for the API's now, or a step later (`+30 seconds`): a code is checked against its clock. */
    protected static function authenticatorCode(string $secret = self::AUTHENTICATOR_SECRET, string $shift = 'now'): string
    {
        return new OtphpTotpCodes()->codeAt($secret, self::heldNow()->modify($shift));
    }

    /**
     * The day it is for the company, or that day shifted (`-100 days`), which is how the API reads a day it is sent or
     * counts days to: in UTC it is still yesterday for the hour after midnight in Tunis, and a receipt dated so is refused
     * as before its order was sent. Read from the clock the API reads, so a test that sets its clock, or holds it still
     * (`ClockSensitiveTrait::mockTime()`), sends the day the API is on: PHP's own clock moves on between a day read and
     * the request sending it, and midnight in Tunis fell there once.
     */
    protected static function dayOf(Company $company, string $shift = 'today'): string
    {
        return Clock::get()->now()->setTimezone(new \DateTimeZone($company->getTimezone()))->modify($shift)->format('Y-m-d');
    }

    /** The same day as dayOf, at midnight in the company's zone, for a test that moves it on or hands it to the domain. */
    protected static function dayAsDate(Company $company, string $shift = 'today'): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::dayOf($company, $shift), new \DateTimeZone($company->getTimezone()));
    }

    /**
     * A Tunisian company, named as an invoice must name its seller unless `$named` is false: issuing refuses a company
     * without its legal name, address and matricule fiscal, and the tests that are not about that issue all the same.
     */
    protected function createCompany(string $name = 'Demo', bool $named = true): Company
    {
        $company = new Company($name, 'TN', 'TND', 'fr', 'Africa/Tunis', self::heldNow());
        if ($named) {
            $company->reviseProfile(new CompanyProfile(legalName: $name.' SARL', identifiers: ['matricule_fiscal' => '1234567A/B/M/000'], addressLine1: 'Rue de Marseille', postalCode: '1000', city: 'Tunis'), self::heldNow());
        }
        $this->em()->persist($company);
        $this->em()->flush();

        return $company;
    }

    /**
     * A business customer at home in Tunisia, named as an invoice must name it: its billing address and its matricule
     * fiscal. Issuing refuses a customer without them, and the tests that are not about that issue all the same.
     */
    protected static function aTunisianBusiness(string $name, ?string $defaultDiscountRate = null): CustomerProfile
    {
        return new CustomerProfile(CustomerKind::Company, $name, identifiers: ['matricule_fiscal' => '7654321A/B/M/000'], billingAddress: new PostalAddress('Rue de Rome', null, '1000', 'Tunis', 'TN'), defaultDiscountRate: $defaultDiscountRate);
    }

    /** The SPA's token: one random value per page load, sent as a header (framework.csrf_protection, header only). */
    private const string CSRF_TOKEN = '0123456789abcdef0123456789abcdef';

    /**
     * A second (or third) company for a user who already exists.
     *
     * @param list<string> $permissions
     */
    protected function addMembership(User $user, Company $company, string $roleName = Role::MEMBER, array $permissions = ['*']): void
    {
        $em = $this->em();
        $role = new Role($roleName, $permissions, $company, self::heldNow());
        $em->persist($role);
        $em->persist(new Membership($user, $company, $role, self::heldNow()));
        $em->flush();
    }

    /**
     * Each POST names its own attempt, as the screen does (`Submissions`): a fresh `Idempotency-Key` unless `$server`
     * names one, or names it null to send none.
     *
     * @param array<string, mixed>|null  $body
     * @param array<string, string|null> $server extra server parameters, such as `HTTP_X_TAB`; null leaves one out
     */
    protected function postJson(string $path, ?array $body, bool $withCsrf = true, array $server = []): void
    {
        $headers = array_filter(['CONTENT_TYPE' => 'application/json', Submissions::KEY_SERVER => Uuid::v4()->toRfc4122(), ...$server], static fn (?string $value): bool => null !== $value);
        if ($withCsrf) {
            $headers['HTTP_'.strtoupper(str_replace('-', '_', CsrfRequestListener::HEADER))] = self::CSRF_TOKEN;
        }
        $this->client->request('POST', $path, [], [], $headers, null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * A file sent the way the SPA's FormData does: one multipart part under `$field`.
     *
     * @param array<string, string|array<array-key, string|list<string>>> $parameters form fields sent beside the file, a list as
     *                                                                                `name[]`, a map as `name[key]`, a list in
     *                                                                                either as `name[key][]` (a value no screen
     *                                                                                sends, to see it refused)
     * @param array<string, string>                                       $server     more headers, as server parameters (a paired phone's key)
     */
    protected function uploadFile(string $path, string $name, string $contents, string $field = 'file', array $parameters = [], array $server = []): void
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($tmp, $contents);
        try {
            $this->client->request('POST', $path, $parameters, [$field => new UploadedFile($tmp, $name, null, null, true)], $server + [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_'.strtoupper(str_replace('-', '_', CsrfRequestListener::HEADER)) => self::CSRF_TOKEN,
                Submissions::KEY_SERVER => Uuid::v4()->toRfc4122(),
            ]);
        } finally {
            // The toolchain's TMPDIR outlives the run on the host's tmpfs: a file per upload adds up to its inodes.
            unlink($tmp);
        }
    }

    /**
     * A file the server could not take in, as PHP hands one over: its name and what stopped it (`UPLOAD_ERR_…`), and no
     * bytes anywhere.
     *
     * @param array<string, string> $parameters
     */
    protected function uploadNotReceived(string $path, string $name, int $error, array $parameters = []): void
    {
        $this->client->request('POST', $path, $parameters, ['file' => new UploadedFile('', $name, null, $error, true)], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_'.strtoupper(str_replace('-', '_', CsrfRequestListener::HEADER)) => self::CSRF_TOKEN,
            Submissions::KEY_SERVER => Uuid::v4()->toRfc4122(),
        ]);
    }

    /**
     * A file sent to be imported or previewed as the screen sends it, `POST …/import-jobs/{subject}`, and run at once as
     * the import worker would: a request between the two would boot the kernel again, and the queue held in memory
     * with it. The client's answer stays the request's own, a 202 once queued, and json() reads the ended job's report
     * while it stands, as the screen reads it once the job ended; a file the request refused leaves its answer to read.
     * Assert what came of it with assertImportStands(), assertImportStopped() or assertJobAsksProof().
     *
     * @param array<string, string|array<array-key, string|list<string>>> $parameters as uploadFile() sends them
     * @param array<string, string>                                       $server
     */
    protected function importFile(string $path, string $name, string $contents, array $parameters = [], array $server = [], string $field = 'file'): void
    {
        $this->uploadFile($path, $name, $contents, $field, $parameters, $server);
        $this->followJob();
    }

    /** An undo (`…/undo-job`) or a restore (`…/restore-job`) queued as the screen queues it, and run at once, as importFile() runs a file. */
    protected function queueJob(string $path): void
    {
        $this->postJson($path, null);
        $this->followJob();
    }

    /**
     * A list's file, a printed selection or the TEJ declaration asked for as the screen asks, `POST …/exports/{subject}.{format}`, made at
     * once as the import worker would make it, then fetched: the client's answer is the file, or what refused it, as one
     * made inside the request answered; a request refused before anything was queued leaves its own answer. Any other
     * file (a report's) is still made inside its request, and fetched as it is.
     *
     * @param array<string, string> $server headers sent with the ask, as the language the file is written in
     */
    protected function exportFile(string $path, array $server = []): void
    {
        if (1 !== preg_match('#/api/companies/[^/]+/exports/[a-z-]+\.(csv|xlsx|pdf|zip|xml)(\?|$)#', $path)) {
            $this->client->request('GET', $path);

            return;
        }
        $this->postJson($path, null, server: $server);
        $answer = $this->client->getResponse();
        if (Response::HTTP_ACCEPTED !== $answer->getStatusCode()) {
            return;
        }
        $queued = json_decode((string) $answer->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($queued);
        $file = $queued['file'] ?? null;
        self::assertIsString($file);
        $this->deliverQueued();
        $this->client->request('GET', $file);
    }

    /** The job's work stood: a file imported, or previewed, an undo or a restore made. */
    protected function assertImportStands(string $message = ''): void
    {
        $job = $this->endedJob();
        $report = $job['report'] ?? [];
        self::assertSame('done', $job['status'], $message.' '.json_encode($job));
        if (\array_key_exists('committed', $report)) {
            self::assertTrue($job['preview'] || true === $report['committed'], $message.' '.json_encode($job));
        }
    }

    /**
     * The work did not stand: a value sent refused before anything was queued (422), or a job that ended with a file
     * refused whole, rejected rows that stopped it, an undo or a restore refused.
     */
    protected function assertImportStopped(string $message = ''): void
    {
        if (null === self::$jobAnswer) {
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $message);

            return;
        }
        $job = $this->endedJob();
        $report = $job['report'] ?? [];
        $stopped = 'refused' === $job['status'] || ('done' === $job['status'] && !$job['preview'] && false === ($report['committed'] ?? null));
        self::assertTrue($stopped, $message.' '.json_encode($job));
    }

    /** The job ended asking who is at the screen to prove it, its work not done. */
    protected function assertJobAsksProof(string $message = ''): void
    {
        self::assertSame('step_up_required', $this->endedJob()['status'], $message);
    }

    /**
     * A job's answer is the job: a 202 is a success whatever came of it, so this assertion refuses to read one
     * importFile() or queueJob() followed and names the assertions that read what came of it.
     */
    public static function assertResponseIsSuccessful(string $message = '', ?bool $verbose = null): void
    {
        if (null !== self::$jobAnswer && self::getClient()?->getResponse() === self::$jobAnswer) {
            self::fail('The answer is a queued job\'s: assert what came of it with assertImportStands(), assertImportStopped() or assertJobAsksProof().');
        }
        parent::assertResponseIsSuccessful($message, $verbose);
    }

    /**
     * The job importFile() or queueJob() followed, as it ended, for a case that reads every way it can end.
     *
     * @return array{status: string, reason: ?string, report: ?array<string, mixed>, preview: bool, effects: list<mixed>}
     */
    protected function endedJob(): array
    {
        self::assertNotNull(self::$jobAnswer, 'no job was queued: '.$this->client->getResponse()->getStatusCode().' '.$this->client->getResponse()->getContent());
        self::assertSame(self::$jobAnswer, $this->client->getResponse(), 'a request since the job replaced its answer');
        self::assertNotNull($this->endedJob);

        return $this->endedJob;
    }

    private function followJob(): void
    {
        $answer = $this->client->getResponse();
        self::$jobAnswer = null;
        $this->endedJob = null;
        if (Response::HTTP_ACCEPTED !== $answer->getStatusCode()) {
            return;
        }
        $queued = json_decode((string) $answer->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($queued);
        $id = $queued['id'] ?? null;
        self::assertIsString($id);
        $this->deliverQueued();
        // Read without a request, which would replace the answer the case reads next.
        $row = $this->em()->getConnection()->fetchAssociative('SELECT status, reason, report, options, effects FROM import_job WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);
        $report = null === $row['report'] ? null : json_decode(Rows::text($row['report']), true, 512, \JSON_THROW_ON_ERROR);
        $options = json_decode(Rows::text($row['options']), true, 512, \JSON_THROW_ON_ERROR);
        self::assertTrue(null === $report || \is_array($report));
        self::assertIsArray($options);
        $status = Rows::text($row['status']);
        self::assertNotContains($status, ['queued', 'running'], 'the job did not end: '.$status);
        $reason = null === $row['reason'] ? null : Rows::text($row['reason']);
        $effects = null === $row['effects'] ? [] : json_decode(Rows::text($row['effects']), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsList($effects);
        $this->endedJob = ['status' => $status, 'reason' => $reason, 'report' => null === $report ? null : self::stringKeyed($report), 'preview' => true === ($options['dryRun'] ?? null), 'effects' => $effects];
        self::$jobAnswer = $answer;
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $server more headers, as server parameters, such as `HTTP_X_TAB`
     */
    protected function sendJson(string $method, string $path, ?array $body = null, bool $withCsrf = true, array $server = []): void
    {
        $headers = ['CONTENT_TYPE' => 'application/json', Submissions::KEY_SERVER => Uuid::v4()->toRfc4122(), ...$server];
        if ($withCsrf) {
            $headers['HTTP_'.strtoupper(str_replace('-', '_', CsrfRequestListener::HEADER))] = self::CSRF_TOKEN;
        }
        $this->client->request($method, $path, [], [], $headers, null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /** Accepts what the SPA's HttpClient accepts: a list answers JSON-LD, a single record plain JSON (docs/SPEC.md § 7). */
    protected function getJson(string $path): void
    {
        $this->client->request('GET', $path, [], [], ['HTTP_ACCEPT' => 'application/json, text/plain, */*']);
    }

    /** @return list<array<string, mixed>> the rows of a list, whether a Hydra page or a plain array */
    protected function jsonList(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        if (\array_key_exists('member', $body)) {
            $body = $body['member'];
            self::assertIsArray($body);
        }
        $out = [];
        foreach ($body as $row) {
            self::assertIsArray($row);
            $out[] = self::stringKeyed($row);
        }

        return $out;
    }

    /**
     * The statements one page of a list costs, asked for this many rows, which the page must hold (audit PF-07). A list
     * that reads a relation per row costs more for more rows; one that reads each relation once for the page does not.
     */
    protected function statementsForAPageOf(string $path, int $rows): int
    {
        $this->warmSession();
        $this->client->enableProfiler();
        $this->getJson($path.(str_contains($path, '?') ? '&' : '?').'itemsPerPage='.$rows);
        self::assertResponseIsSuccessful();
        self::assertCount($rows, $this->jsonList());
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile, 'the profiler recorded the request');
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    /** The statements one plain GET costs, once the session is warm; the page must answer 200. */
    protected function statementsFor(string $path): int
    {
        $this->warmSession();
        $this->client->enableProfiler();
        $this->getJson($path);
        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile, 'the profiler recorded the request');
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    /**
     * The first request of a session records it for the person's list of devices, which is a cost of that request and not
     * of the page it asked for; a request made first leaves the pages measured after it at what they cost every time.
     */
    private function warmSession(): void
    {
        $this->client->request('GET', '/api/auth/me');
    }

    /**
     * The SQL one page of a list runs, in order.
     *
     * @return list<string>
     */
    protected function sqlForAPageOf(string $path): array
    {
        $this->warmSession();
        $this->client->enableProfiler();
        $this->getJson($path.(str_contains($path, '?') ? '&' : '?').'itemsPerPage=1');
        self::assertResponseIsSuccessful();

        return $this->sqlOfTheLastRequest();
    }

    /**
     * The SQL the last request ran, in order; `enableProfiler()` must have been called before it.
     *
     * @return list<string>
     */
    protected function sqlOfTheLastRequest(): array
    {
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile, 'the profiler recorded the request');
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $sql = [];
        foreach ($collector->getQueries() as $connection) {
            self::assertIsArray($connection);
            foreach ($connection as $query) {
                self::assertIsArray($query);
                self::assertIsString($query['sql'] ?? null);
                $sql[] = $query['sql'];
            }
        }

        return $sql;
    }

    /**
     * A row is read `FOR UPDATE` before the statement that changes what it guards: two requests racing for one spend
     * then take turns, and the second reads what the first left.
     *
     * @param list<string> $sql
     */
    protected static function assertLockedBefore(array $sql, string $lockedTable, string $change): void
    {
        $lock = null;
        $changed = null;
        foreach ($sql as $at => $statement) {
            if (null === $lock && 1 === preg_match('/\\bFROM '.preg_quote($lockedTable, '/').'\\s.*\\bFOR UPDATE\\b/is', $statement)) {
                $lock = $at;
            }
            if (null === $changed && str_starts_with(ltrim($statement), $change)) {
                $changed = $at;
            }
        }
        self::assertNotNull($changed, \sprintf('the request ran "%s"', $change));
        self::assertNotNull($lock, \sprintf('the request locked a row of %s', $lockedTable));
        self::assertLessThan($changed, $lock, \sprintf('%s is locked before "%s"', $lockedTable, $change));
    }

    /** An invitation and its acceptance resolve a role through RoleRepository::builtIn, which only ever returns a company-less role. */
    protected function seedBuiltInRoles(): void
    {
        $em = $this->em();
        $em->persist(new Role(Role::OWNER, [Permission::WILDCARD], null, self::heldNow()));
        $em->persist(new Role(Role::ADMIN, ['user.read', 'user.write', 'company.read'], null, self::heldNow()));
        $em->persist(new Role(Role::MEMBER, ['company.read'], null, self::heldNow()));
        $em->persist(new Role(Role::CLERK, ['company.read'], null, self::heldNow()));
        $em->persist(new Role(Role::ACCOUNTANT, ['company.read'], null, self::heldNow()));
        $em->flush();
    }

    /** @return array<string, int> how many times the last request read each table, from Doctrine's own record of it */
    protected function tablesRead(): array
    {
        $holder = $this->client->getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $read = [];
        foreach ($holder->getData() as $queries) {
            foreach ($queries as $query) {
                self::assertIsString($query['sql']);
                if (1 === preg_match('/^\s*SELECT\b.*?\bFROM\s+(\w+)/is', $query['sql'], $from)) {
                    $read[$from[1]] = ($read[$from[1]] ?? 0) + 1;
                }
            }
        }

        return $read;
    }

    /** The id of the session the browser holds, null when it holds none. */
    protected function sessionId(): ?string
    {
        return $this->client->getCookieJar()->get(self::SESSION_COOKIE)?->getValue();
    }

    /** Signs in; for an account createUser enrolled, the code step too, leaving the answer a one-step login gives. */
    protected function login(string $email, string $password): void
    {
        $this->postJson('/api/auth/login', ['email' => $email, 'password' => $password]);
        $this->signedIn = strtolower($email);
        if (!isset($this->enrolled[strtolower($email)]) || Response::HTTP_OK !== $this->client->getResponse()->getStatusCode() || true !== ($this->json()['mfaRequired'] ?? null)) {
            return;
        }

        $this->rewindSpentStep($email);
        $this->postJson('/api/auth/mfa/verify', ['code' => self::authenticatorCode()]);
    }

    /** The last spent step goes back into the past, so a code given twice within thirty seconds is not a replay. */
    private function rewindSpentStep(string $email): void
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString($email)]);
        self::assertNotNull($user);
        $user->confirmTotpEnrolment(self::spentTimestep(), self::heldNow());
        $this->em()->flush();
    }

    /** A step a minute before the API's now: any code for its now is newer than it. */
    private static function spentTimestep(): int
    {
        return intdiv(self::heldNow()->modify('-1 minute')->getTimestamp(), 30);
    }

    /**
     * What a Hydra page says about itself: `totalItems` and, when there is more than one page, `view`.
     *
     * @return array{totalItems: int, view?: array<string, mixed>}
     */
    protected function jsonPage(): array
    {
        self::assertResponseHeaderSame('Content-Type', 'application/ld+json');
        $body = $this->json();
        self::assertIsInt($body['totalItems'] ?? null, 'a page carries its total');
        $page = ['totalItems' => $body['totalItems']];
        if (isset($body['view'])) {
            $page['view'] = $this->section($body, 'view');
        }

        return $page;
    }

    /**
     * A spent budget says when it may be tried again: `Retry-After` in whole seconds, within the budget's window. The
     * rate limiter dates the moment its window ends rounded up to the next whole second, so that no client comes back
     * before it, and the wait counted to that moment may be the window and that one second more, never beyond. A wait
     * the framework words in coarser steps, the sign-in throttle's whole minutes, may be the window and one such step.
     */
    protected function assertTheWaitIsSaid(int $window, int $roundedTo = 1): void
    {
        $wait = $this->client->getResponse()->headers->get('Retry-After');
        self::assertNotNull($wait, 'a spent budget says when to come back');
        self::assertMatchesRegularExpression('/^[1-9]\d*$/', $wait);
        self::assertLessThanOrEqual($window + $roundedTo, (int) $wait, 'the wait is the window, rounded up by one step at most');
    }

    /**
     * What the last answer said the request did beyond its subject (`X-Effects`), all of it or one kind's.
     *
     * @return list<mixed>
     */
    protected function effects(?string $kind = null): array
    {
        if (null !== self::$jobAnswer && $this->client->getResponse() === self::$jobAnswer) {
            // A job's effects are kept on it, as X-Effects says them, since no answer carries them from the worker.
            $effects = $this->endedJob()['effects'];
        } else {
            $header = $this->client->getResponse()->headers->get(EffectsAnswer::HEADER);
            if (null === $header) {
                return [];
            }
            $effects = json_decode($header, true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsList($effects);
        }

        return null === $kind ? $effects : array_values(array_filter($effects, static fn (mixed $effect): bool => \is_array($effect) && $kind === ($effect['kind'] ?? null)));
    }

    /** @return array<string, mixed> */
    protected function json(): array
    {
        if (null !== self::$jobAnswer && $this->client->getResponse() === self::$jobAnswer) {
            // What came of a job the case followed: its report, with what stopped it, as a refusal's answer names it.
            $job = $this->endedJob();

            return ($job['report'] ?? []) + (null === $job['reason'] ? [] : ['error' => $job['reason']]);
        }
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return self::stringKeyed($body);
    }

    /**
     * An import's answer without the id of the import it kept, which is new on every run: an id once committed, none
     * for a preview or a file that stopped.
     *
     * @return array<string, mixed>
     */
    protected function importReport(): array
    {
        $report = $this->json();
        self::assertArrayHasKey('run', $report);
        if (true === $report['committed']) {
            self::assertIsString($report['run']);
            self::assertTrue(Uuid::isValid($report['run']));
        } else {
            self::assertNull($report['run']);
        }
        unset($report['run']);

        return $report;
    }

    /**
     * The types a record's attachment may be, as the operator set them: what a refusal of another type names.
     *
     * @return list<string>
     */
    protected function typesTaken(): array
    {
        return array_values(static::getContainer()->getParameter('app.files.attachment_types'));
    }

    /**
     * What a 422 refused, as a screen reads it: each violation's property, the reason it translates and that text's
     * parameters (none when the payload carries none).
     *
     * @return list<array{propertyPath: mixed, reason: mixed, params: mixed}>
     */
    protected function refusals(): array
    {
        $refusals = [];
        foreach ($this->arrayAt($this->json(), 'violations') as $violation) {
            self::assertIsArray($violation);
            $payload = $violation['payload'] ?? [];
            self::assertIsArray($payload, 'a payload is an object');
            $refusals[] = ['propertyPath' => $violation['propertyPath'] ?? null, 'reason' => $payload['reason'] ?? null, 'params' => $payload['params'] ?? []];
        }

        return $refusals;
    }

    /**
     * The reason and parameters a 422 refused one field with, as the screen reads them.
     *
     * @return array{mixed, mixed}
     */
    protected function refusalOf(string $field): array
    {
        foreach ($this->refusals() as $refusal) {
            if ($refusal['propertyPath'] === $field) {
                return [$refusal['reason'], $refusal['params']];
            }
        }
        self::fail("no refusal of $field");
    }

    /**
     * A list asked for a filter value it has not, answered as the screen reads one: a 422 with one violation on that
     * filter, as the query named it (`status`, `date[from]`), its reason `filter_refused`, so the list says to clear its
     * filters rather than to try again.
     */
    protected function assertFilterRefused(string $query): void
    {
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $query);
        $refusals = $this->refusals();
        self::assertCount(1, $refusals, $query);
        ['propertyPath' => $filter, 'reason' => $reason, 'params' => $params] = $refusals[0];
        self::assertSame('filter_refused', $reason, $query);
        self::assertSame([], $params, $query);
        self::assertIsString($filter, $query);
        self::assertNotSame('', $filter, $query);
        self::assertStringContainsString($filter, urldecode($query), $query.': the violation names the filter asked');
    }

    /**
     * The reason a request was refused with as a whole, and the names of its parameters: for a refusal whose values
     * (a document's number) the unit test of its rule pins, the functional case asserts what reaches the screen.
     *
     * @return array{mixed, list<int|string>}
     */
    protected function refusedWholeAs(): array
    {
        [$reason, $params] = $this->refusalOf('');
        self::assertIsArray($params);

        return [$reason, array_keys($params)];
    }

    /**
     * A part of the installation the request needed did not do its work, answered as the screen tells it from a server
     * out of reach: 503 with its Retry-After, and the reason as a refusal of the whole request.
     */
    protected function assertUnavailable(string $reason): void
    {
        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        self::assertResponseHeaderSame('retry-after', '30');
        $response = $this->client->getResponse();
        self::assertJson((string) $response->getContent(), \sprintf('a refusal the screen reads, whatever was asked; got %s: %s', $response->headers->get('content-type'), substr((string) $response->getContent(), 0, 300)));
        self::assertSame([$reason, []], $this->refusedWholeAs());
    }

    /**
     * Scalars out of a JSON body, asserted to be what they are. PHPStan runs at max here, so a test that
     * indexes straight into a decoded body is indexing into `mixed`.
     *
     * @param array<string, mixed> $body
     */
    protected function stringAt(array $body, string $key): string
    {
        $value = $body[$key] ?? null;
        self::assertIsString($value, "$key is a string");

        return $value;
    }

    /** @param array<string, mixed> $body */
    protected function intAt(array $body, string $key): int
    {
        $value = $body[$key] ?? null;
        self::assertIsInt($value, "$key is an integer");

        return $value;
    }

    /** @param array<string, mixed> $body */
    protected function boolAt(array $body, string $key): bool
    {
        $value = $body[$key] ?? null;
        self::assertIsBool($value, "$key is a boolean");

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    protected function arrayAt(array $body, string $key): array
    {
        $value = $body[$key] ?? null;
        self::assertIsArray($value, "$key is an array");

        return $value;
    }

    /**
     * A nested object of a JSON body, asserted to be one.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    protected function section(array $body, string $key): array
    {
        $section = $body[$key] ?? null;
        self::assertIsArray($section, "$key is an object");

        return self::stringKeyed($section);
    }

    /**
     * @param array<mixed> $array
     *
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $array): array
    {
        $out = [];
        foreach ($array as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    /** What security.yaml declares public answers a signed-in browser a hold keeps from everything else. */
    protected function assertWhatAnyoneMayAskAnswers(): void
    {
        static::getContainer()->get(SeedLegalDrafts::class)->seed();
        foreach (['/api/health', '/api/texts/fr', '/api/legal/privacy/fr', '/api/web-manifest', '/api/auth/password/rule'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
        }
        $this->postJson('/api/client-errors', ['message' => 'Something broke', 'page' => '/']);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    /**
     * Forgets the account's second-factor and step-up attempts, as if it had been set up earlier than the window they
     * count in: a factor is added after a step-up, which spends one of the five, and a case counting its five guesses
     * starts from none.
     */
    protected function forgetSecondFactorAttempts(string $email): void
    {
        $user = static::getContainer()->get(UserRepository::class)->ofEmail(Email::fromString($email));
        self::assertNotNull($user);
        $limiters = static::getContainer()->get('limiter.mfa_verify');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limiters);
        $limiters->create($user->getId()->toRfc4122())->reset();
    }

    /** Proves this sign-in for a company, as entering one asks of an account in two companies or more. */
    protected function proveCompany(Company $company, string $password): void
    {
        $this->postJson('/api/companies/'.$company->getId()->toRfc4122().'/proof', ['password' => $password]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    /** A customer switched off since, as its screen's « Désactiver » leaves it, everything else kept. */
    protected function customerSwitchedOff(string $customerId): void
    {
        $customer = $this->em()->find(Customer::class, Uuid::fromString($customerId)) ?? throw new \LogicException('no customer '.$customerId);
        $customer->revise($customer->getNumber(), $customer->getProfile(), $customer->getGroup(), $customer->getTaxRegime(), \array_map(Uuid::fromString(...), $customer->getDefaultTaxComponentIds()), false, self::heldNow());
        $this->em()->flush();
    }

    /** What the company chose for one of its settings, written through the settings use case. */
    protected function companyChooses(Company $company, string $key, mixed $value): void
    {
        $company = $this->em()->find(Company::class, $company->getId()) ?? throw new \LogicException('no company');
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company), $key, SettingLevel::Company, $value, null);
    }

    /**
     * A refusal readable before a step-up is said whether or not the person proved who they are: nobody proves it only
     * to be told no, and a proof given already changes nothing. A case refused this way runs on both.
     *
     * @return iterable<string, array{bool}>
     */
    public static function proofOrNone(): iterable
    {
        yield 'before any proof' => [false];
        yield 'after a proof' => [true];
    }

    /** The account signed in again, as from another browser: a new sign-in carries no proof of who is at the screen. */
    protected function withoutProof(string $password): void
    {
        $email = $this->signedIn ?? throw new \LogicException('Nobody is signed in.');
        $this->client->getCookieJar()->clear();
        $this->login($email, $password);
    }

    /** Proves who is at the screen again, as the step-up dialog does before an export (docs/SPEC.md § 7, audit H-b2). */
    protected function stepUp(string $password): void
    {
        // An enrolled account gives its code beside the password wherever a second factor is required of it, as an
        // operator always is; one asked for none ignores it.
        if (null !== $this->signedIn && isset($this->enrolled[$this->signedIn])) {
            $this->rewindSpentStep($this->signedIn);
            $this->postJson('/api/auth/step-up', ['password' => $password, 'code' => self::authenticatorCode()]);
        } else {
            $this->postJson('/api/auth/step-up', ['password' => $password]);
        }
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    /**
     * What the last request left for the worker, as it sits in the queue (config/packages/messenger.yaml: in memory under
     * test). Read it before the next request: the kernel reboots then, and the queue with it.
     *
     * @return list<object>
     */
    protected function queued(): array
    {
        // get() hands over one message unless asked for more: each queue is read whole.
        $queued = [];
        foreach (self::queues() as $queue) {
            $queued = [...$queued, ...\array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), array_values([...$queue->get(\PHP_INT_MAX)]))];
        }

        return $queued;
    }

    /**
     * The security notices the last request queued, by the change each tells (SecurityChange's values). Read it before
     * the next request, as queued() is.
     *
     * @return list<string>
     */
    protected function securityNotices(): array
    {
        return array_values(\array_map(
            static fn (SecurityNoticeToMail $notice): string => $notice->change,
            array_filter($this->queued(), static fn (object $message): bool => $message instanceof SecurityNoticeToMail),
        ));
    }

    /**
     * How many mails the test has sent so far. Symfony's mailer assertions see the mails of every request the test made,
     * not only the last one's, so what one step sent is what came after the mark taken before it.
     */
    protected static function mailMark(): int
    {
        return \count(self::getMailerMessages());
    }

    /**
     * A mail server that cannot be reached for the case's next requests and for what the worker sends meanwhile: a kernel
     * of its own, kept between requests, whose mailer throws until the case sets `down` to false. Sign in before it.
     */
    protected function mailServerDown(): MailServerDown
    {
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $this->client->disableReboot();
        // Built as the framework builds its own, from the same transports, bus and listeners: the real one cannot be read
        // first, since a service read once can no longer be replaced.
        $transports = static::getContainer()->get('mailer.transports');
        self::assertInstanceOf(TransportInterface::class, $transports);
        $bus = static::getContainer()->get(MessageBusInterface::class);
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $down = new MailServerDown(new Mailer($transports, $bus, $dispatcher));
        static::getContainer()->set('mailer.mailer', $down);

        return $down;
    }

    /**
     * A port replaced by a double for the case's next requests: a kernel of its own, kept between requests. Used with a
     * double that throws, it proves what goes through the port is part of the change: the change is not stored either.
     * Sign in before it.
     *
     * @param class-string $port
     */
    protected function replacePort(string $port, object $double): void
    {
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $this->client->disableReboot();
        static::getContainer()->set($port, $double);
    }

    /**
     * The notification centre's table refusing every new notification for the case's next requests, read through the
     * real one: a request telling someone inside its unit is then refused whole, and nothing it changed is stored.
     * Sign in before it.
     */
    protected function inboxDown(): void
    {
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $this->client->disableReboot();
        static::getContainer()->set(InboxRepository::class, new InboxDown(new DoctrineInboxRepository($this->em())));
    }

    /**
     * A list of documents sorted by their number reads 9 before 10, whichever way it goes, as the reports do.
     *
     * @param list<string> $drafts three of them, given numbers of one series that grew a digit
     */
    protected function assertSortedByNumber(string $table, string $path, array $drafts): void
    {
        self::assertCount(3, $drafts);
        foreach (['D-9', 'D-10', 'D-8'] as $index => $number) {
            $this->em()->getConnection()->update($table, ['number' => $number], ['id' => $drafts[$index]]);
        }
        foreach (['asc' => ['D-8', 'D-9', 'D-10'], 'desc' => ['D-10', 'D-9', 'D-8']] as $direction => $numbers) {
            $this->getJson("$path?order[number]=$direction");
            self::assertResponseIsSuccessful();
            self::assertSame($numbers, array_column($this->jsonList(), 'number'), $direction);
        }
    }

    /** The notification centre's table written to again: a fresh kernel, which a scheduled run asked next runs in. */
    protected function inboxBack(): void
    {
        $this->client->enableReboot();
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
    }

    /** @return list<RawMessage> the mails sent since the mark, in the order they went */
    protected static function mailsSince(int $mark): array
    {
        return \array_slice(array_values(self::getMailerMessages()), $mark);
    }

    /** The last mail the test sent, from whichever of its requests. */
    protected static function newestMail(): ?RawMessage
    {
        $mails = array_values(self::getMailerMessages());

        return [] === $mails ? null : $mails[\count($mails) - 1];
    }

    /**
     * Hands what is queued to the bus as the worker would, until nothing is left; how many it handed. A worker has
     * nobody signed in: the request that queued a message leaves its person in the token storage, which a handler
     * reading who acts would otherwise find, though the worker never does. The test's own person is back afterwards.
     */
    protected function deliverQueued(): int
    {
        $bus = static::getContainer()->get(MessageBusInterface::class);
        $tokens = static::getContainer()->get(TokenStorageInterface::class);
        $signedIn = $tokens->getToken();
        $tokens->setToken(null);
        try {
            return $this->handOver($bus);
        } finally {
            $tokens->setToken($signedIn);
        }
    }

    /**
     * Hands the worker messages taken from the queue (`queued()`) before a later request emptied it, as a worker reaching
     * them only after that request would: what the job reads then is what stands after it.
     *
     * @param list<object> $messages
     */
    protected function deliverLater(array $messages, string $transport = 'imports'): void
    {
        $bus = static::getContainer()->get(MessageBusInterface::class);
        $tokens = static::getContainer()->get(TokenStorageInterface::class);
        $signedIn = $tokens->getToken();
        $tokens->setToken(null);
        try {
            foreach ($messages as $message) {
                $bus->dispatch(Envelope::wrap($message)->with(new ReceivedStamp($transport)));
            }
            $this->handOver($bus);
        } finally {
            $tokens->setToken($signedIn);
        }
    }

    private function handOver(MessageBusInterface $bus): int
    {
        $handed = 0;
        do {
            $before = $handed;
            foreach (self::queues() as $transport => $queue) {
                while ([] !== $envelopes = array_values([...$queue->get()])) {
                    foreach ($envelopes as $envelope) {
                        $bus->dispatch($envelope->with(new ReceivedStamp($transport)));
                        $queue->ack($envelope);
                        ++$handed;
                    }
                }
            }
        } while ($handed > $before);

        return $handed;
    }

    /**
     * Every transport a message leaves the request on, by name.
     *
     * @return array<string, InMemoryTransport>
     */
    private static function queues(): array
    {
        $queues = [];
        foreach (['async', 'demo', 'imports'] as $transport) {
            $queue = static::getContainer()->get('messenger.transport.'.$transport);
            self::assertInstanceOf(InMemoryTransport::class, $queue);
            $queues[$transport] = $queue;
        }

        return $queues;
    }

    /** The kernel reboots between requests, so an entity from before a request must be re-read, not refreshed. */
    protected function reload(User $user): User
    {
        $fresh = $this->em()->find(User::class, $user->getId());
        self::assertNotNull($fresh);

        return $fresh;
    }
}
