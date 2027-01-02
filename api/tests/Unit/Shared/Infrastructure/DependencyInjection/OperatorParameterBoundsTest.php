<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\DependencyInjection;

use App\Audit\Infrastructure\Scheduler\FailedSignInPurgeBounds;
use App\DataHealth\Infrastructure\Scheduler\DataCheckBounds;
use App\Demo\Infrastructure\Http\DemoBounds;
use App\Erasure\Infrastructure\Http\ErasureUndoBounds;
use App\Files\Infrastructure\AttachmentBounds;
use App\Files\Infrastructure\Gd\PhotoQualityBounds;
use App\Files\Infrastructure\Scheduler\UnnamedBytesBounds;
use App\Identity\Infrastructure\Account\EmailChangeBounds;
use App\Identity\Infrastructure\Mfa\PendingSecondFactorBounds;
use App\Identity\Infrastructure\Mfa\RecoveryCodeBounds;
use App\Identity\Infrastructure\Password\PasswordLengthBounds;
use App\Identity\Infrastructure\Password\PasswordResetBounds;
use App\Identity\Infrastructure\Scheduler\AccountDeletionBounds;
use App\Identity\Infrastructure\Security\LockoutBounds;
use App\Identity\Infrastructure\Session\SessionBounds;
use App\ImportExport\Infrastructure\Scheduler\ImportJobBounds;
use App\Inbox\Infrastructure\InboxPageBounds;
use App\Inbox\Infrastructure\Mail\MailStopKeysBounds;
use App\Kernel;
use App\Licensing\Infrastructure\Http\SubscriptionHistoryBounds;
use App\Licensing\Infrastructure\Scheduler\LapseNoticeBounds;
use App\Module\AccountingExport\Infrastructure\Export\JournalPeriodBounds;
use App\Module\DeliveryNotes\Infrastructure\Watch\DraftWatchBounds;
use App\Module\Products\Infrastructure\Http\CostHistoryBounds;
use App\Module\Products\Infrastructure\Http\CustomerScreenBounds;
use App\Module\Products\Infrastructure\Http\PhotoCacheBounds;
use App\Module\Products\Infrastructure\Http\ProductPhotoBounds;
use App\Module\Products\Infrastructure\Scheduler\RemovedPhotosBounds;
use App\Module\Recurring\Infrastructure\Scheduler\RecurringPassBounds;
use App\Module\RecurringExpenses\Infrastructure\Scheduler\RecurringExpensePassBounds;
use App\Module\Reports\Infrastructure\Http\ReportDocumentsBounds;
use App\Module\Reports\Infrastructure\Http\ReportPeriodBounds;
use App\Records\Infrastructure\Http\RecordUndoBounds;
use App\Records\Infrastructure\Http\RestoreStepUpBounds;
use App\Shared\Infrastructure\ErrorReporting\ClientErrorBounds;
use App\Shared\Infrastructure\ErrorReporting\ErrorReportingMasksBounds;
use App\Shared\Infrastructure\Health\HealthBounds;
use App\Shared\Infrastructure\Http\LongRequestBounds;
use App\Shared\Infrastructure\Http\PickerBounds;
use App\Shared\Infrastructure\Http\RateLimitBounds;
use App\Shared\Infrastructure\Http\UploadWeightBounds;
use App\Shared\Infrastructure\Logging\DebugRecordsBounds;
use App\Shared\Infrastructure\Pdf\PdfCatchUpBounds;
use App\Shared\Infrastructure\Realtime\RealtimeTokenBounds;
use App\Shared\Infrastructure\Spreadsheet\InflatedWorkbookBounds;
use App\Shared\Infrastructure\Storage\ScratchRoomBounds;
use App\Shared\Infrastructure\Submissions\SubmissionRetryBounds;
use App\Shared\Infrastructure\Validation\ListLimitsBounds;
use App\Tenancy\Infrastructure\Console\EarlierNumberingDaysBounds;
use App\Tenancy\Infrastructure\Http\CompaniesPerPersonBounds;
use App\Tenancy\Infrastructure\Http\RoleHoldersBounds;
use App\Tenancy\Infrastructure\Http\SupportVisitBounds;
use App\Tenancy\Infrastructure\Http\SupportWindowBounds;
use App\Tenancy\Infrastructure\Invitation\InvitationBounds;
use App\Tenancy\Infrastructure\Scheduler\RemovalNoticeBounds;
use App\Tenancy\Infrastructure\Session\CompanyProofBounds;
use App\Tenancy\Infrastructure\Signup\SignupBounds;
use App\Texts\Infrastructure\Http\TextCatalogueBounds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/**
 * What only the operator may set is a parameter of services.yaml, each held between a floor and a ceiling when the
 * container is built, so a deployment outside them never starts: no value an operator types can weaken the protection
 * the shipped value gives (a session's use noted an hour late, a support visit's pages unrecorded, a recovery set of
 * three codes, a reset link open for a week, an invitation open for a year, a mask that is no regular expression, a restore
 * switch written as text, a browser's report cut to nothing or sent without end, a lost write's key held past the API's
 * own memory of it, a signup link gone before its mail arrives, a delete or an erasure that cannot be taken back, or
 * whose copy outlives what the bin is for, a session or a company proof longer than ruled, a lockout of no time, a
 * realtime token outliving its session by a quarter hour, a long request shorter than an import).
 */
final class OperatorParameterBoundsTest extends TestCase
{
    /** What a shop sees before an operator edits anything: today's values, every one of them within its bounds. */
    public function testTheShippedValuesAreTodaysAndWithinTheBounds(): void
    {
        $parameters = $this->shipped();

        self::assertSame('PT5M', $parameters['app.session.touch_every']);
        self::assertSame('PT15M', $parameters['app.support.read_recorded_every']);
        self::assertSame(10, $parameters['app.recovery_codes.per_set']);
        self::assertSame('PT1H', $parameters['app.password_reset.valid_for']);
        self::assertSame('PT15M', $parameters['app.email_change.valid_for']);
        // NewPasswordPolicy::MIN_LENGTH before it was a parameter: the floor no installation goes under.
        self::assertSame(12, $parameters['app.password.min_length']);
        // HmacMailStopTokens signed under the application secret alone before its keys were a parameter.
        self::assertSame(['%kernel.secret%'], $parameters['app.notification.stop_keys']);
        // SupportGrant::HOURS and the web's DEFAULT_SUPPORT_HOURS before they were parameters.
        self::assertSame([1, 24, 72], $parameters['app.support.windows_hours']);
        self::assertSame(24, $parameters['app.support.default_window_hours']);
        // HealthController said the whole build to anyone before it was a parameter (docs/SPEC.md § 7, 2026-10-07 14:31).
        self::assertSame('full', $parameters['app.health.public_build']);
        // A removed product photo was kept without limit before this was a parameter.
        self::assertNull($parameters['app.products.removed_photos_kept_for']);
        // ProductPhotosController's year before it was a parameter.
        self::assertSame(31_536_000, $parameters['app.products.photo_cache_max_age']);
        self::assertSame([], $parameters['app.error_reporting.extra_masks']);
        self::assertFalse($parameters['app.step_up.on_restore'], 'a restore asks no proof until the operator says so');
        // ClientErrorController's constants and the web's MAX_REPORTS_PER_PAGE before they were parameters.
        self::assertSame(16_384, $parameters['app.client_errors.max_body']);
        self::assertSame(500, $parameters['app.client_errors.max_message']);
        self::assertSame(4_000, $parameters['app.client_errors.max_stack']);
        self::assertSame(5, $parameters['app.client_errors.per_page']);
        // The web's SUBMISSION_KEY_KEPT_MS (15 minutes) before it was the API's, below the day the API keeps a key.
        self::assertSame(15, $parameters['app.submissions.retry_minutes']);
        self::assertSame(24, $parameters['app.submissions.kept_hours']);
        // docs/START.md's « valid 24 hours », and the Corbeille's day of row 162.
        self::assertSame('PT24H', $parameters['app.signup.valid_for']);
        self::assertSame('PT24H', $parameters['app.records.undoable_for']);
        self::assertSame('PT24H', $parameters['app.erasure.undoable_for']);
        // Far past what any write takes between its bytes and its row, the worker's included, which no request bound holds.
        self::assertSame('PT24H', $parameters['app.files.unnamed_removed_after']);
        self::assertSame('PT24H', $parameters['app.imports.jobs_kept_for']);
        // The 30 minutes idle and 12 hours in all authentication was ruled with, the lockout's fifteen minutes, the company
        // proof's 30 minutes and 12 hours, the demo visitor's two hours away, the realtime token's two minutes.
        self::assertSame(1_800, $parameters['app.session.idle_ttl']);
        self::assertSame(43_200, $parameters['app.session.absolute_ttl']);
        self::assertSame('PT15M', $parameters['app.auth.lock_duration']);
        self::assertSame('PT5M', $parameters['app.mfa.pending_ttl']);
        self::assertSame('PT30M', $parameters['app.company_proof.idle']);
        self::assertSame('PT12H', $parameters['app.company_proof.lifetime']);
        self::assertSame(120, $parameters['app.realtime.token_lifetime']);
        self::assertSame('P30D', $parameters['app.invitation.expired_shown_for']);
        self::assertSame(7_200, $parameters['app.demo.idle_ttl']);
        self::assertSame('PT1H', $parameters['app.demo.build_gives_up_after']);
        self::assertSame(240, $parameters['app.long_request.max_seconds']);
        self::assertSame(600, $parameters['app.health.oldest_waiting_seconds']);
        self::assertSame(7_200, $parameters['app.health.behind_a_job_seconds']);
        self::assertSame(2, $parameters['app.watch.drafts_to_validate_after_hours']);
        // RunRecurringInvoices and RunRecurringExpenses::MOST_PER_PASS, GdPictures::QUALITY and
        // ManageProducts::COST_HISTORY_LIMIT before they were parameters.
        self::assertSame(24, $parameters['app.recurring.invoices_per_pass']);
        self::assertSame(24, $parameters['app.recurring.expenses_per_pass']);
        self::assertSame(82, $parameters['app.files.photo_quality']);
        self::assertSame(200, $parameters['app.products.cost_history_shown']);
        self::assertSame(200, $parameters['app.reports.documents_shown']);
        // ReportPeriod::LONGEST_DAYS before it was a parameter.
        self::assertSame(366, $parameters['app.reports.longest_days']);
        // JournalPeriod::LONGEST before it was a parameter.
        self::assertSame(366, $parameters['app.accounting_export.longest_days']);
        self::assertSame(5, $parameters['app.roles.named_holders']);
        // PickProducts, PickCustomers and PickVendors::SHOWN, and CustomerScreenProducts::SHOWN, before they were parameters.
        self::assertSame(20, $parameters['app.pickers.shown']);
        self::assertSame(8, $parameters['app.customer_screen.shown']);
        self::assertSame(10, $parameters['app.subscription.history_shown']);
        self::assertSame(200, $parameters['app.companies.per_person']);
        self::assertSame(30, $parameters['app.company.removal_notice_days']);
        self::assertSame(7, $parameters['app.subscription.lapse_notice_days']);
        self::assertSame(72, $parameters['app.numbering.earlier_days_hours_max']);
        // The lockout's five failures and every limiter's budget as they were before their bounds.
        self::assertSame(5, $parameters['app.auth.lock_after_failures']);
        self::assertSame(50, $parameters['app.auth.account_lock_after_failures']);
        self::assertSame(10, $parameters['app.rate_limit.login.limit']);
        self::assertSame('15 minutes', $parameters['app.rate_limit.login.interval']);
        self::assertSame(1, $parameters['app.rate_limit.signup_address.limit']);
        self::assertSame(240, $parameters['app.rate_limit.scan_pairing_phone.limit']);
        self::assertSame('1 minute', $parameters['app.rate_limit.scan_pairing_phone.interval']);
        self::assertCount(20 * 2, array_filter(array_keys($parameters), static fn (string $name): bool => str_starts_with($name, 'app.rate_limit.')));

        $container = new ContainerBuilder();
        foreach ($parameters as $name => $value) {
            $container->setParameter($name, $value);
        }
        foreach (self::passes() as $pass) {
            $pass->process($container);
        }
        $this->addToAssertionCount(1);
    }

    /** A pass the kernel does not add checks nothing: every one is added where the container is built. */
    public function testTheKernelAddsEveryPass(): void
    {
        $container = new ContainerBuilder();
        $build = new \ReflectionMethod(Kernel::class, 'build');
        $build->invoke(new Kernel('test', false), $container);

        $added = \array_map(static fn (CompilerPassInterface $pass): string => $pass::class, $container->getCompilerPassConfig()->getPasses());
        foreach (self::passes() as $pass) {
            self::assertContains($pass::class, $added);
        }
    }

    /** @return iterable<string, array{0: string, 1: array<mixed>|bool|float|int|string, 2?: array<string, array<mixed>|int|string>}> */
    public static function withinBounds(): iterable
    {
        yield 'every restore asks a proof' => ['app.step_up.on_restore', true];
        yield 'a restore asks no proof' => ['app.step_up.on_restore', false];
        yield 'a session noted every minute' => ['app.session.touch_every', 'PT1M'];
        yield 'a session noted every quarter hour' => ['app.session.touch_every', 'PT15M'];
        yield 'every support read recorded' => ['app.support.read_recorded_every', 'PT0M'];
        yield 'a support read recorded once an hour' => ['app.support.read_recorded_every', 'PT1H'];
        yield 'eight recovery codes' => ['app.recovery_codes.per_set', 8];
        yield 'sixteen recovery codes' => ['app.recovery_codes.per_set', 16];
        yield 'a code for five minutes' => ['app.email_change.valid_for', 'PT5M'];
        yield 'a code for a day' => ['app.email_change.valid_for', 'PT24H'];
        yield 'a reset link for a quarter hour' => ['app.password_reset.valid_for', 'PT15M'];
        yield 'a reset link for a day' => ['app.password_reset.valid_for', 'PT24H'];
        yield 'a new password of twelve characters at least' => ['app.password.min_length', 12];
        yield 'a new password of sixty-four characters at least' => ['app.password.min_length', 64];
        yield 'stop links signed under a key of its own, the secret still read' => ['app.notification.stop_keys', ['%env(MAIL_STOP_KEY)%', '%kernel.secret%']];
        yield 'stop links under a written key of thirty-two characters' => ['app.notification.stop_keys', [str_repeat('k', 32)]];
        yield 'support for an hour or four' => ['app.support.windows_hours', [1, 4], ['app.support.default_window_hours' => 4]];
        yield 'support offered for four hours first' => ['app.support.default_window_hours', 4, ['app.support.windows_hours' => [1, 4, 8]]];
        yield 'the release alone said to anyone' => ['app.health.public_build', 'version'];
        yield 'removed photos kept for a month' => ['app.products.removed_photos_kept_for', 'P30D'];
        yield 'removed photos kept for a day at least' => ['app.products.removed_photos_kept_for', 'P1D'];
        yield 'photos asked again each time they are shown' => ['app.products.photo_cache_max_age', 0];
        yield 'photos kept by the browser for a day' => ['app.products.photo_cache_max_age', 86_400];
        yield 'a report body of 1 KiB' => ['app.client_errors.max_body', 1_024];
        yield 'a report body of 64 KiB' => ['app.client_errors.max_body', 65_536];
        yield 'a message of 100 characters' => ['app.client_errors.max_message', 100];
        yield 'a message of 2,000 characters' => ['app.client_errors.max_message', 2_000];
        yield 'a stack of 500 characters' => ['app.client_errors.max_stack', 500];
        yield 'a stack of 16,000 characters' => ['app.client_errors.max_stack', 16_000];
        yield 'no report from a page' => ['app.client_errors.per_page', 0];
        yield 'twenty reports from a page' => ['app.client_errors.per_page', 20];
        yield 'a lost write retried within a minute' => ['app.submissions.retry_minutes', 1];
        yield 'a lost write retried within a minute less than a day' => ['app.submissions.retry_minutes', 1_439];
        yield 'a signup link for an hour' => ['app.signup.valid_for', 'PT1H'];
        yield 'a signup link for a week' => ['app.signup.valid_for', 'P7D'];
        yield 'a delete taken back within an hour' => ['app.records.undoable_for', 'PT1H'];
        yield 'a delete taken back within thirty days' => ['app.records.undoable_for', 'P30D'];
        yield 'an erasure taken back within an hour' => ['app.erasure.undoable_for', 'PT1H'];
        yield 'an erasure taken back within a week' => ['app.erasure.undoable_for', 'P7D'];
        yield 'bytes no row names removed after six hours' => ['app.files.unnamed_removed_after', 'PT6H'];
        yield 'bytes no row names removed after thirty days' => ['app.files.unnamed_removed_after', 'P30D'];
        yield 'import jobs kept an hour' => ['app.imports.jobs_kept_for', 'PT1H'];
        yield 'import jobs kept thirty days' => ['app.imports.jobs_kept_for', 'P30D'];
        yield 'a session idle for five minutes' => ['app.session.idle_ttl', 300];
        yield 'a session idle for thirty minutes' => ['app.session.idle_ttl', 1_800];
        // A demo visitor is away no longer than any session lasts, so an hour in all asks the demo's hour too.
        yield 'a session of an hour in all' => ['app.session.absolute_ttl', 3_600, ['app.demo.idle_ttl' => 3_600]];
        yield 'a session of twelve hours in all' => ['app.session.absolute_ttl', 43_200];
        yield 'a lock of five minutes' => ['app.auth.lock_duration', 'PT5M'];
        yield 'a lock of a day' => ['app.auth.lock_duration', 'PT24H'];
        yield 'a second factor awaited a minute' => ['app.mfa.pending_ttl', 'PT1M'];
        yield 'a second factor awaited a quarter hour' => ['app.mfa.pending_ttl', 'PT15M'];
        yield 'a company proof idle for five minutes' => ['app.company_proof.idle', 'PT5M'];
        yield 'a company proof idle for thirty minutes' => ['app.company_proof.idle', 'PT30M'];
        yield 'a company proof of an hour' => ['app.company_proof.lifetime', 'PT1H'];
        yield 'a company proof of twelve hours' => ['app.company_proof.lifetime', 'PT12H'];
        yield 'a realtime token of a minute' => ['app.realtime.token_lifetime', 60];
        yield 'a realtime token of five minutes' => ['app.realtime.token_lifetime', 300];
        yield 'an expired invitation shown a day' => ['app.invitation.expired_shown_for', 'P1D'];
        yield 'an expired invitation shown ninety days' => ['app.invitation.expired_shown_for', 'P90D'];
        yield 'a demo visitor away thirty minutes' => ['app.demo.idle_ttl', 1_800];
        yield 'a demo visitor away as long as a session lasts' => ['app.demo.idle_ttl', 43_200];
        yield 'a demo build given ten minutes' => ['app.demo.build_gives_up_after', 'PT10M'];
        yield 'a demo build given six hours' => ['app.demo.build_gives_up_after', 'PT6H'];
        yield 'a long request of a minute' => ['app.long_request.max_seconds', 60];
        yield 'a long request of a quarter hour' => ['app.long_request.max_seconds', 900];
        yield 'a message waiting a minute' => ['app.health.oldest_waiting_seconds', 60];
        yield 'a job waiting its turn ten minutes' => ['app.health.behind_a_job_seconds', 600];
        yield 'a job waiting its turn a day' => ['app.health.behind_a_job_seconds', 86_400];
        yield 'a message waiting an hour' => ['app.health.oldest_waiting_seconds', 3_600];
        yield 'a draft watched after an hour' => ['app.watch.drafts_to_validate_after_hours', 1];
        yield 'a draft watched after three days' => ['app.watch.drafts_to_validate_after_hours', 72];
        yield 'one recurring invoice a pass' => ['app.recurring.invoices_per_pass', 1];
        yield 'a year of daily recurring invoices a pass' => ['app.recurring.invoices_per_pass', 366];
        yield 'one recurring expense a pass' => ['app.recurring.expenses_per_pass', 1];
        yield 'a year of daily recurring expenses a pass' => ['app.recurring.expenses_per_pass', 366];
        yield 'photos at half quality' => ['app.files.photo_quality', 50];
        yield 'photos at full quality' => ['app.files.photo_quality', 100];
        yield 'ten cost changes shown' => ['app.products.cost_history_shown', 10];
        yield 'a thousand cost changes shown' => ['app.products.cost_history_shown', 1_000];
        yield 'ten documents a report row lists' => ['app.reports.documents_shown', 10];
        yield 'a thousand documents a report row lists' => ['app.reports.documents_shown', 1_000];
        yield 'a report of a month at most' => ['app.reports.longest_days', 31];
        yield 'a report of ten years at most' => ['app.reports.longest_days', 3_660];
        yield 'an accountant\'s file of a leap year at most' => ['app.accounting_export.longest_days', 366];
        yield 'an accountant\'s file of ten years at most' => ['app.accounting_export.longest_days', 3_660];
        yield 'one holder a role refusal names' => ['app.roles.named_holders', 1];
        yield 'fifty holders a role refusal names' => ['app.roles.named_holders', 50];
        yield 'five records a picker shows' => ['app.pickers.shown', 5];
        yield 'a hundred records a picker shows' => ['app.pickers.shown', 100];
        yield 'one product the customer screen lists' => ['app.customer_screen.shown', 1];
        yield 'as many products as one lookup names' => ['app.customer_screen.shown', 100];
        yield 'one past payment shown' => ['app.subscription.history_shown', 1];
        yield 'ten years of monthly payments shown' => ['app.subscription.history_shown', 120];
        yield 'ten companies a person is read in' => ['app.companies.per_person', 10];
        yield 'a thousand companies a person is read in' => ['app.companies.per_person', 1_000];
        yield 'a removal told a week before' => ['app.company.removal_notice_days', 7];
        yield 'a removal told ninety days before' => ['app.company.removal_notice_days', 90];
        yield 'a lapse told a day before' => ['app.subscription.lapse_notice_days', 1];
        yield 'a lapse told thirty days before' => ['app.subscription.lapse_notice_days', 30];
        yield 'earlier days for an hour' => ['app.numbering.earlier_days_hours_max', 1];
        yield 'earlier days for three days' => ['app.numbering.earlier_days_hours_max', 72];
        yield 'an account locked after three failures' => ['app.auth.lock_after_failures', 3];
        yield 'an account locked after twenty failures' => ['app.auth.lock_after_failures', 20];
        yield 'a password locked everywhere after twice an address\'s failures' => ['app.auth.account_lock_after_failures', 10];
        yield 'a password locked everywhere after a thousand failures' => ['app.auth.account_lock_after_failures', 1_000];
        yield 'one sign-in a quarter hour' => ['app.rate_limit.login.limit', 1];
        yield 'a thousand sign-ins a quarter hour' => ['app.rate_limit.login.limit', 1_000];
        yield 'sign-ins counted over a minute' => ['app.rate_limit.login.interval', '1 minute'];
        yield 'sign-ins counted over a day' => ['app.rate_limit.login.interval', '1 day'];
        yield 'mail stops counted over 24 hours' => ['app.rate_limit.notification_mail_stop.interval', '24 hours'];
        yield 'failed sign-ins kept five years' => ['app.audit.failed_sign_in_months', 60];
        yield 'the data checks at midnight' => ['app.data_check.at', '00:00'];
        yield 'the data checks a minute before midnight' => ['app.data_check.at', '23:59'];
        yield 'one missing PDF a pass' => ['app.documents.pdf_catch_up_batch', 1];
        yield 'no share of the disk asked free' => ['app.health.disk_free_minimum', 0];
        yield 'nine tenths of the disk asked free' => ['app.health.disk_free_minimum', 0.9];
        yield 'an attachment as large as the web server lets through' => ['app.files.upload_max_bytes', 11_534_336];
        yield 'a page of the texts at its most' => ['app.texts.catalogue_page_size', 200];
        yield 'a mask of the operator' => ['app.error_reporting.extra_masks', [['pattern' => '/\bTN\d{2}\b/', 'replacement' => '[branch]']]];
    }

    /**
     * @param array<mixed>|bool|float|int|string     $value
     * @param array<string, array<mixed>|int|string> $beside other parameters a bound is measured against, set first
     */
    #[DataProvider('withinBounds')]
    public function testAValueWithinItsBoundsIsKept(string $parameter, array|bool|float|int|string $value, array $beside = []): void
    {
        $container = $this->withShipped($parameter, $value, $beside);
        foreach (self::passes() as $pass) {
            $pass->process($container);
        }
        self::assertSame($value, $container->getParameter($parameter));
    }

    /** @return iterable<string, array{0: string, 1: array<mixed>|float|int|string, 2?: array<string, array<mixed>|int|string>}> */
    public static function outOfBounds(): iterable
    {
        yield 'a session noted every 59 seconds' => ['app.session.touch_every', 'PT59S'];
        yield 'a session noted every 16 minutes' => ['app.session.touch_every', 'PT16M'];
        yield 'a session noted by no duration' => ['app.session.touch_every', 'five minutes'];
        yield 'support reads recorded every 61 minutes' => ['app.support.read_recorded_every', 'PT61M'];
        yield 'support reads recorded once a day' => ['app.support.read_recorded_every', 'P1D'];
        yield 'seven recovery codes' => ['app.recovery_codes.per_set', 7];
        yield 'seventeen recovery codes' => ['app.recovery_codes.per_set', 17];
        yield 'recovery codes as text' => ['app.recovery_codes.per_set', '10'];
        yield 'a code for four minutes' => ['app.email_change.valid_for', 'PT4M'];
        yield 'a code for 25 hours' => ['app.email_change.valid_for', 'PT25H'];
        yield 'a reset link for 14 minutes' => ['app.password_reset.valid_for', 'PT14M'];
        yield 'a reset link for 25 hours' => ['app.password_reset.valid_for', 'PT25H'];
        yield 'a new password shorter than the floor of twelve' => ['app.password.min_length', 11];
        yield 'a new password of sixty-five characters at least' => ['app.password.min_length', 65];
        yield 'a password length as text' => ['app.password.min_length', '14'];
        yield 'stop links with no key' => ['app.notification.stop_keys', []];
        yield 'a stop key as text, not a list' => ['app.notification.stop_keys', '%kernel.secret%'];
        yield 'an empty stop key' => ['app.notification.stop_keys', ['']];
        yield 'a written stop key shorter than thirty-two characters' => ['app.notification.stop_keys', [str_repeat('k', 31)]];
        yield 'stop keys as a map' => ['app.notification.stop_keys', ['new' => str_repeat('k', 32)]];
        // Support stays time-boxed (2026-10-12 08:53): the ruled windows are the ceiling, a parameter only shortens.
        yield 'no support window' => ['app.support.windows_hours', []];
        yield 'a support window over three days' => ['app.support.windows_hours', [24, 96]];
        yield 'a support window of no hour' => ['app.support.windows_hours', [0, 24]];
        yield 'a support window offered twice' => ['app.support.windows_hours', [24, 24]];
        yield 'support windows out of order' => ['app.support.windows_hours', [24, 1]];
        yield 'a support window as text' => ['app.support.windows_hours', ['24']];
        yield 'a first support window not offered' => ['app.support.default_window_hours', 8, ['app.support.windows_hours' => [1, 24]]];
        yield 'a build said some other way' => ['app.health.public_build', 'none'];
        yield 'a removed photo let go within its undo' => ['app.products.removed_photos_kept_for', 'PT12H'];
        yield 'removed photos kept for a number' => ['app.products.removed_photos_kept_for', 30];
        yield 'photos kept by the browser for less than nothing' => ['app.products.photo_cache_max_age', -1];
        yield 'photos kept by the browser past a year' => ['app.products.photo_cache_max_age', 31_536_001];
        yield 'photos kept by the browser for words' => ['app.products.photo_cache_max_age', 'P1Y'];
        yield 'a mask that is no regular expression' => ['app.error_reporting.extra_masks', [['pattern' => '/(unclosed/', 'replacement' => 'x']]];
        yield 'a mask with no replacement' => ['app.error_reporting.extra_masks', [['pattern' => '/x/']]];
        yield 'a mask with a key of its own' => ['app.error_reporting.extra_masks', [['pattern' => '/x/', 'replacement' => 'y', 'flags' => 'i']]];
        yield 'masks as a map' => ['app.error_reporting.extra_masks', ['/x/' => 'y']];
        yield 'an account locked after two failures' => ['app.auth.lock_after_failures', 2];
        yield 'an account locked after 21 failures' => ['app.auth.lock_after_failures', 21];
        yield 'an account locked after no failure' => ['app.auth.lock_after_failures', 0];
        yield 'failures counted as text' => ['app.auth.lock_after_failures', '5'];
        yield 'a password locked everywhere after 1001 failures' => ['app.auth.account_lock_after_failures', 1_001];
        yield 'a password locked everywhere as soon as from one address' => ['app.auth.account_lock_after_failures', 5];
        yield 'no sign-in at all' => ['app.rate_limit.login.limit', 0];
        yield 'sign-ins without end' => ['app.rate_limit.login.limit', 100_000];
        yield 'a budget as text' => ['app.rate_limit.mfa_verify.limit', '5'];
        yield 'a budget counted over 59 seconds' => ['app.rate_limit.mfa_verify.interval', '59 seconds'];
        yield 'a budget counted over 25 hours' => ['app.rate_limit.signup_client.interval', '25 hours'];
        yield 'a budget counted over a year' => ['app.rate_limit.client_errors.interval', '1 year'];
        yield 'a budget counted over no time' => ['app.rate_limit.invitation_link.interval', '0 minutes'];
        yield 'a budget counted over words' => ['app.rate_limit.invitation_link.interval', 'a while'];
        yield 'a budget counted as a number' => ['app.rate_limit.scan_pairing_photo.interval', 300];
        yield 'masks as text' => ['app.error_reporting.extra_masks', '/x/'];
        // YAML reads « yes », « no », « on » and « off » as text, which a bool argument would take as true.
        yield 'a restore proof as « no »' => ['app.step_up.on_restore', 'no'];
        yield 'a restore proof as 1' => ['app.step_up.on_restore', 1];
        yield 'a report body of 1,023 bytes' => ['app.client_errors.max_body', 1_023];
        yield 'a report body of 64 KiB and one' => ['app.client_errors.max_body', 65_537];
        yield 'a report body as text' => ['app.client_errors.max_body', '16384'];
        yield 'a message of 99 characters' => ['app.client_errors.max_message', 99];
        yield 'a message of 2,001 characters' => ['app.client_errors.max_message', 2_001];
        yield 'a stack of 499 characters' => ['app.client_errors.max_stack', 499];
        yield 'a stack of 16,001 characters' => ['app.client_errors.max_stack', 16_001];
        yield 'reports from a page below none' => ['app.client_errors.per_page', -1];
        yield 'twenty-one reports from a page' => ['app.client_errors.per_page', 21];
        yield 'a lost write retried at once' => ['app.submissions.retry_minutes', 0];
        yield 'a lost write retried as long as the API keeps it' => ['app.submissions.retry_minutes', 1_440];
        yield 'a lost write retried longer than the API keeps it' => ['app.submissions.retry_minutes', 2_000];
        yield 'a lost write retried as text' => ['app.submissions.retry_minutes', '15'];
        yield 'a signup link for 59 minutes' => ['app.signup.valid_for', 'PT59M'];
        yield 'a signup link for eight days' => ['app.signup.valid_for', 'P8D'];
        yield 'a signup link by no duration' => ['app.signup.valid_for', '24 hours'];
        yield 'a delete taken back within 59 minutes' => ['app.records.undoable_for', 'PT59M'];
        yield 'a delete taken back within 31 days' => ['app.records.undoable_for', 'P31D'];
        yield 'a delete taken back by no duration' => ['app.records.undoable_for', 'a day'];
        yield 'an erasure taken back within 59 minutes' => ['app.erasure.undoable_for', 'PT59M'];
        yield 'an erasure taken back within eight days' => ['app.erasure.undoable_for', 'P8D'];
        yield 'an erasure taken back by no duration' => ['app.erasure.undoable_for', 'PT24'];
        yield 'bytes no row names removed after five hours' => ['app.files.unnamed_removed_after', 'PT5H'];
        yield 'bytes no row names removed after 31 days' => ['app.files.unnamed_removed_after', 'P31D'];
        yield 'bytes no row names removed after no duration' => ['app.files.unnamed_removed_after', 'a day'];
        yield 'import jobs kept 59 minutes' => ['app.imports.jobs_kept_for', 'PT59M'];
        yield 'import jobs kept 31 days' => ['app.imports.jobs_kept_for', 'P31D'];
        yield 'import jobs kept no duration' => ['app.imports.jobs_kept_for', 'a day'];
        yield 'a session idle for 299 seconds' => ['app.session.idle_ttl', 299];
        yield 'a session idle for 1,801 seconds' => ['app.session.idle_ttl', 1_801];
        yield 'a session idle as text' => ['app.session.idle_ttl', '1800'];
        yield 'a session of 3,599 seconds in all' => ['app.session.absolute_ttl', 3_599];
        yield 'a session of 43,201 seconds in all' => ['app.session.absolute_ttl', 43_201];
        yield 'a session in all as no number' => ['app.session.absolute_ttl', 'PT12H'];
        yield 'a lock of none' => ['app.auth.lock_duration', 'PT0S'];
        yield 'a lock of 4 minutes' => ['app.auth.lock_duration', 'PT4M'];
        yield 'a lock of 25 hours' => ['app.auth.lock_duration', 'PT25H'];
        yield 'a lock by no duration' => ['app.auth.lock_duration', '15 minutes'];
        yield 'a second factor awaited 59 seconds' => ['app.mfa.pending_ttl', 'PT59S'];
        yield 'a second factor awaited 16 minutes' => ['app.mfa.pending_ttl', 'PT16M'];
        yield 'a second factor awaited by no duration' => ['app.mfa.pending_ttl', 'PT5'];
        yield 'a company proof idle for 4 minutes' => ['app.company_proof.idle', 'PT4M'];
        yield 'a company proof idle for 31 minutes' => ['app.company_proof.idle', 'PT31M'];
        yield 'a company proof idle by no duration' => ['app.company_proof.idle', 1_800];
        yield 'a company proof of 59 minutes' => ['app.company_proof.lifetime', 'PT59M'];
        yield 'a company proof of 13 hours' => ['app.company_proof.lifetime', 'PT13H'];
        yield 'a company proof by no duration' => ['app.company_proof.lifetime', 'twelve hours'];
        yield 'a realtime token of 59 seconds' => ['app.realtime.token_lifetime', 59];
        yield 'a realtime token of 301 seconds' => ['app.realtime.token_lifetime', 301];
        yield 'a realtime token as text' => ['app.realtime.token_lifetime', '120'];
        yield 'an expired invitation shown 23 hours' => ['app.invitation.expired_shown_for', 'PT23H'];
        yield 'an expired invitation shown 91 days' => ['app.invitation.expired_shown_for', 'P91D'];
        yield 'an expired invitation shown by no duration' => ['app.invitation.expired_shown_for', '30 days'];
        yield 'a demo visitor away 1,799 seconds' => ['app.demo.idle_ttl', 1_799];
        yield 'a demo visitor away 43,201 seconds' => ['app.demo.idle_ttl', 43_201];
        yield 'a demo visitor away as text' => ['app.demo.idle_ttl', '7200'];
        // SessionTimeoutListener ends every session past app.session.absolute_ttl, a demo's too: a longer stay would never be.
        yield 'a demo visitor away longer than a session lasts' => ['app.demo.idle_ttl', 7_200, ['app.session.absolute_ttl' => 3_600]];
        yield 'a demo build given 9 minutes' => ['app.demo.build_gives_up_after', 'PT9M'];
        yield 'a demo build given 7 hours' => ['app.demo.build_gives_up_after', 'PT7H'];
        yield 'a demo build by no duration' => ['app.demo.build_gives_up_after', 'an hour'];
        yield 'a long request of 59 seconds' => ['app.long_request.max_seconds', 59];
        yield 'a long request of 901 seconds' => ['app.long_request.max_seconds', 901];
        yield 'a long request as text' => ['app.long_request.max_seconds', '240'];
        yield 'a job waiting its turn 599 seconds' => ['app.health.behind_a_job_seconds', 599];
        yield 'a job waiting its turn 86,401 seconds' => ['app.health.behind_a_job_seconds', 86_401];
        yield 'a message waiting 59 seconds' => ['app.health.oldest_waiting_seconds', 59];
        yield 'a message waiting 3,601 seconds' => ['app.health.oldest_waiting_seconds', 3_601];
        yield 'a message waiting as text' => ['app.health.oldest_waiting_seconds', '600'];
        yield 'a draft watched at once' => ['app.watch.drafts_to_validate_after_hours', 0];
        yield 'a draft watched after 73 hours' => ['app.watch.drafts_to_validate_after_hours', 73];
        yield 'a draft watched as text' => ['app.watch.drafts_to_validate_after_hours', '2'];
        yield 'no recurring invoice a pass' => ['app.recurring.invoices_per_pass', 0];
        yield 'more recurring invoices a pass than a year of days' => ['app.recurring.invoices_per_pass', 367];
        yield 'no recurring expense a pass' => ['app.recurring.expenses_per_pass', 0];
        yield 'more recurring expenses a pass than a year of days' => ['app.recurring.expenses_per_pass', 367];
        yield 'photos blurred past reading' => ['app.files.photo_quality', 49];
        yield 'photos above full quality' => ['app.files.photo_quality', 101];
        yield 'no cost change shown' => ['app.products.cost_history_shown', 9];
        yield 'more cost changes than a page reads' => ['app.products.cost_history_shown', 1_001];
        yield 'a cost history as text' => ['app.products.cost_history_shown', '200'];
        yield 'a report row listing too few documents to check' => ['app.reports.documents_shown', 9];
        yield 'a report row listing more than a page reads' => ['app.reports.documents_shown', 1_001];
        yield 'a report row\'s documents as text' => ['app.reports.documents_shown', '200'];
        yield 'a report too short for a month' => ['app.reports.longest_days', 30];
        yield 'a report longer than ten years' => ['app.reports.longest_days', 3_661];
        yield 'a report\'s days as text' => ['app.reports.longest_days', '366'];
        yield 'an accountant\'s file shorter than a year' => ['app.accounting_export.longest_days', 365];
        yield 'an accountant\'s file longer than ten years' => ['app.accounting_export.longest_days', 3_661];
        yield 'an accountant\'s file\'s days as text' => ['app.accounting_export.longest_days', '366'];
        yield 'a role refusal naming nobody' => ['app.roles.named_holders', 0];
        yield 'a role refusal naming a directory' => ['app.roles.named_holders', 51];
        yield 'a role refusal\'s holders as text' => ['app.roles.named_holders', '5'];
        yield 'a picker too short to tell neighbours apart' => ['app.pickers.shown', 4];
        yield 'a picker answering a list' => ['app.pickers.shown', 101];
        yield 'a picker\'s count as text' => ['app.pickers.shown', '20'];
        yield 'a customer screen listing nothing' => ['app.customer_screen.shown', 0];
        yield 'a customer screen listing more than one lookup names' => ['app.customer_screen.shown', 101];
        yield 'a customer screen\'s count as text' => ['app.customer_screen.shown', '8'];
        yield 'no past payment shown' => ['app.subscription.history_shown', 0];
        yield 'more past payments than ten years of months' => ['app.subscription.history_shown', 121];
        yield 'a payment history as text' => ['app.subscription.history_shown', '10'];
        yield 'fewer companies read than an accountant keeps' => ['app.companies.per_person', 9];
        yield 'more companies read than a menu holds' => ['app.companies.per_person', 1_001];
        yield 'a person\'s companies as text' => ['app.companies.per_person', '200'];
        yield 'a removal told 6 days before' => ['app.company.removal_notice_days', 6];
        yield 'a removal told 91 days before' => ['app.company.removal_notice_days', 91];
        yield 'a removal told as text' => ['app.company.removal_notice_days', '30'];
        yield 'a lapse told the day it lapses' => ['app.subscription.lapse_notice_days', 0];
        yield 'a lapse told 31 days before' => ['app.subscription.lapse_notice_days', 31];
        yield 'a lapse told as text' => ['app.subscription.lapse_notice_days', '7'];
        yield 'earlier days for no hour' => ['app.numbering.earlier_days_hours_max', 0];
        yield 'earlier days for 73 hours' => ['app.numbering.earlier_days_hours_max', 73];
        yield 'earlier days as text' => ['app.numbering.earlier_days_hours_max', '72'];
        // The window is held below what the API keeps, so what the API keeps must be a number to compare with.
        yield 'keys kept for no hour' => ['app.submissions.kept_hours', 0];
        yield 'keys kept as text' => ['app.submissions.kept_hours', '24'];
        yield 'failed sign-ins kept eleven months' => ['app.audit.failed_sign_in_months', 11];
        yield 'failed sign-ins kept 61 months' => ['app.audit.failed_sign_in_months', 61];
        yield 'the purge at an hour no clock shows' => ['app.audit.purge_at', '25:99'];
        yield 'the purge at 24:00' => ['app.audit.purge_at', '24:00'];
        yield 'the data checks at an hour alone' => ['app.data_check.at', '2'];
        yield 'the data checks at an hour on two lines' => ['app.data_check.at', "02:30\n"];
        yield 'the deletion of accounts at 02:60' => ['app.account.deletion_at', '02:60'];
        yield 'the deletion of accounts at noon in words' => ['app.account.deletion_at', 'noon'];
        yield 'the removal of companies at no hour' => ['app.company.removal_at', ''];
        yield 'the removal of companies as minutes' => ['app.company.removal_at', 210];
        yield 'no missing PDF a pass' => ['app.documents.pdf_catch_up_batch', 0];
        yield 'five hundred and one missing PDFs a pass' => ['app.documents.pdf_catch_up_batch', 501];
        yield 'more than the whole disk asked free' => ['app.health.disk_free_minimum', 1.5];
        yield 'less than nothing asked free' => ['app.health.disk_free_minimum', -0.1];
        yield 'a share of the disk as text' => ['app.health.disk_free_minimum', '20%'];
        yield 'a share of the disk that is no number' => ['app.health.disk_free_minimum', \NAN];
        yield 'a disk never read as full' => ['app.files.scratch_room_minimum', 0];
        yield 'a disk of a gigabyte and more read as full' => ['app.files.scratch_room_minimum', 1_073_741_825];
        yield 'an attachment of no byte' => ['app.files.upload_max_bytes', 0];
        yield 'an attachment the web server refuses first' => ['app.files.upload_max_bytes', 12_582_912];
        yield 'no attachment on a record' => ['app.files.attachments_per_subject', 0];
        yield 'a hundred and one attachments on a record' => ['app.files.attachments_per_subject', 101];
        yield 'no photo on a product' => ['app.products.photos_per_product', 0];
        yield 'fifty-one photos on a product' => ['app.products.photos_per_product', 51];
        yield 'a photo of no byte' => ['app.products.photo_max_bytes', 0];
        yield 'a photo the web server refuses first' => ['app.products.photo_max_bytes', 12_582_912];
        yield 'a photo of no megapixel' => ['app.products.photo_max_megapixels', 0];
        yield 'a photo a worker cannot decode' => ['app.products.photo_max_megapixels', 25];
        yield 'a small copy of no side' => ['app.products.photo_small_side', 0];
        yield 'a small copy as large as the large one' => ['app.products.photo_small_side', 481];
        yield 'a large copy as small as the small one' => ['app.products.photo_large_side', 480];
        yield 'a large copy of 4,097 pixels' => ['app.products.photo_large_side', 4_097];
        yield 'a workbook of no byte' => ['app.import.max_inflated_bytes', 0];
        yield 'a workbook past 512 MiB' => ['app.import.max_inflated_bytes', 536_870_913];
        yield 'a text shorter than the longest shipped' => ['app.texts.max_length', 999];
        yield 'a text of 10,001 characters' => ['app.texts.max_length', 10_001];
        yield 'a page of no text' => ['app.texts.catalogue_page_size', 0];
        yield 'a page of texts past its most' => ['app.texts.catalogue_page_size', 201];
        yield 'fewer texts a page than the list asks' => ['app.texts.catalogue_page_max', 199];
        yield 'a thousand and one texts a page' => ['app.texts.catalogue_page_max', 1_001];
        yield 'nine notifications at once' => ['app.inbox.page_size', 9];
        yield 'two hundred and one notifications at once' => ['app.inbox.page_size', 201];
        yield 'ninety-nine queries kept' => ['app.debug.queries_kept', 99];
        yield 'every query kept' => ['app.debug.queries_kept', 20_001];
        yield 'ninety-nine log records kept' => ['app.debug.logs_kept', 99];
        yield 'every log record kept' => ['app.debug.logs_kept', 20_001];
        yield 'the breach check switched off in words' => ['app.password.breach_check_enabled', 'no'];
        yield 'the live changes switched off in words' => ['app.realtime.push_enabled', 'off'];
        yield 'lists\' limits as a number' => ['app.list_limits', 1_000];
        yield 'no list\'s limit' => ['app.list_limits', []];
    }

    /**
     * @param array<mixed>|float|int|string          $value
     * @param array<string, array<mixed>|int|string> $beside other parameters a bound is measured against, set first
     */
    #[DataProvider('outOfBounds')]
    public function testAValueOutOfItsBoundsStopsTheContainer(string $parameter, array|float|int|string $value, array $beside = []): void
    {
        $container = $this->withShipped($parameter, $value, $beside);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/'.preg_quote($parameter, '/').'/');

        foreach (self::passes() as $pass) {
            $pass->process($container);
        }
    }

    /**
     * A number, a switch, a length of time or an hour of services.yaml is held by a pass the kernel adds, whichever it
     * is: one added later is held the day it comes, or an operator's slip in it shows only where it bites.
     */
    public function testEveryNumberSwitchLengthAndHourIsHeld(): void
    {
        $container = new ContainerBuilder();
        (new \ReflectionMethod(Kernel::class, 'build'))->invoke(new Kernel('test', false), $container);
        $bounds = array_filter($container->getCompilerPassConfig()->getPasses(), static fn (CompilerPassInterface $pass): bool => str_starts_with($pass::class, 'App\\') && str_ends_with($pass::class, 'Bounds'));

        $measured = 0;
        $free = [];
        foreach ($this->shipped() as $name => $value) {
            $isMeasure = \is_int($value) || \is_float($value) || \is_bool($value)
                || (\is_string($value) && 1 === preg_match('/^(P[0-9T][0-9A-Z]*|\d{1,2}:\d{2}|\d+ (second|minute|hour|day)s?)$/D', $value));
            if (!$isMeasure) {
                continue;
            }
            ++$measured;
            $slipped = $this->withShipped($name, 'a slip');
            try {
                foreach ($bounds as $pass) {
                    $pass->process($slipped);
                }
                $free[] = $name;
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString($name, $refused->getMessage());
            }
        }
        self::assertSame([], $free, 'held by no pass');
        self::assertGreaterThan(110, $measured);
    }

    /** Every limiter services.yaml declares is held, not only those named above: one added later is held the day it comes. */
    public function testEveryLimitersBudgetIsHeld(): void
    {
        $held = 0;
        foreach (array_keys($this->shipped()) as $name) {
            if (!str_starts_with($name, 'app.rate_limit.')) {
                continue;
            }
            $container = $this->withShipped($name, str_ends_with($name, '.limit') ? 0 : '0 minutes');
            try {
                foreach (self::passes() as $pass) {
                    $pass->process($container);
                }
                self::fail($name.' is not held');
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString($name, $refused->getMessage());
            }
            ++$held;
        }
        self::assertSame(20 * 2, $held);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> the shipped limits changed so, and what is said */
    public static function listLimitsOutOfBounds(): iterable
    {
        yield 'a lookup below the questions the web asks' => [['lookup.ids' => 99], 'app.list_limits: lookup.ids is a whole number of at least 100; 99 is not.'];
        yield 'a selection below a whole list page' => [['bulk.selection' => 99], 'app.list_limits: bulk.selection is a whole number of at least 100; 99 is not.'];
        yield 'a document of no line' => [['document.lines' => 0], 'app.list_limits: document.lines is a whole number of at least 1; 0 is not.'];
        yield 'a limit as text' => [['document.lines' => '1000'], 'app.list_limits: document.lines is a whole number of at least 1; "1000" is not.'];
        yield 'a list left out' => [['role.permissions' => null], 'app.list_limits: role.permissions is a whole number of at least 1; null is not.'];
        yield 'a list no code reads' => [['document.line' => 1000], 'app.list_limits names a list nothing reads, document.line; those read are '];
    }

    /**
     * Each list's limit is held on its own, and the one out of its bounds is named: a list left out, misspelt or given a
     * limit the screens' own questions pass would answer the first request writing it with an error.
     *
     * @param array<string, mixed> $changed
     */
    #[DataProvider('listLimitsOutOfBounds')]
    public function testAListsLimitOutOfItsBoundsStopsTheContainerNamingIt(array $changed, string $said): void
    {
        $shipped = $this->shipped()['app.list_limits'];
        self::assertIsArray($shipped);
        $container = $this->withShipped('app.list_limits', array_filter([...$shipped, ...$changed], static fn (mixed $most): bool => null !== $most));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($said);

        foreach (self::passes() as $pass) {
            $pass->process($container);
        }
    }

    /** @return iterable<string, array{string, int, array<string, int>, string}> */
    public static function boundByAnother(): iterable
    {
        yield 'a password locked everywhere by two addresses' => ['app.auth.account_lock_after_failures', 30, ['app.auth.lock_after_failures' => 20], 'app.auth.account_lock_after_failures is a whole number from 40 to 1000 (at least twice app.auth.lock_after_failures); 30 is not.'];
        yield 'a demo visitor away longer than a session lasts' => ['app.demo.idle_ttl', 7_200, ['app.session.absolute_ttl' => 3_600], 'app.demo.idle_ttl is a whole number from 1800 to 3600 (at most app.session.absolute_ttl); 7200 is not.'];
        yield 'a lost write retried longer than the API keeps it' => ['app.submissions.retry_minutes', 2_000, [], 'app.submissions.retry_minutes is a whole number from 1 to 1439 (less than app.submissions.kept_hours in minutes); 2000 is not.'];
    }

    /**
     * A ceiling read from another parameter says which: an operator who shortened that one is refused a value they did
     * not touch, and reads where the ceiling came from.
     *
     * @param array<string, int> $beside
     */
    #[DataProvider('boundByAnother')]
    public function testACeilingTakenFromAnotherParameterNamesIt(string $parameter, int $value, array $beside, string $said): void
    {
        $container = $this->withShipped($parameter, $value, $beside);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($said);

        foreach (self::passes() as $pass) {
            $pass->process($container);
        }
    }

    /** @return list<CompilerPassInterface> */
    private static function passes(): array
    {
        return [new SessionBounds(), new SupportVisitBounds(), new RecoveryCodeBounds(), new PasswordResetBounds(), new EmailChangeBounds(), new PasswordLengthBounds(), new MailStopKeysBounds(), new SupportWindowBounds(), new InvitationBounds(), new ErrorReportingMasksBounds(), new RestoreStepUpBounds(), new ClientErrorBounds(), new SubmissionRetryBounds(), new SignupBounds(), new RecordUndoBounds(), new ErasureUndoBounds(), new LockoutBounds(), new PendingSecondFactorBounds(), new CompanyProofBounds(), new RealtimeTokenBounds(), new DemoBounds(), new LongRequestBounds(), new HealthBounds(), new DraftWatchBounds(), new RecurringPassBounds(), new RecurringExpensePassBounds(), new PhotoQualityBounds(), new CostHistoryBounds(), new ReportDocumentsBounds(), new ReportPeriodBounds(), new JournalPeriodBounds(), new RoleHoldersBounds(), new PickerBounds(), new CustomerScreenBounds(), new SubscriptionHistoryBounds(), new CompaniesPerPersonBounds(), new RemovalNoticeBounds(), new LapseNoticeBounds(), new UnnamedBytesBounds(), new ImportJobBounds(), new RemovedPhotosBounds(), new PhotoCacheBounds(), new EarlierNumberingDaysBounds(), new RateLimitBounds(), new FailedSignInPurgeBounds(), new DataCheckBounds(), new AttachmentBounds(), new AccountDeletionBounds(), new InboxPageBounds(), new ProductPhotoBounds(), new UploadWeightBounds(), new DebugRecordsBounds(), new PdfCatchUpBounds(), new InflatedWorkbookBounds(), new ScratchRoomBounds(), new TextCatalogueBounds(), new ListLimitsBounds()];
    }

    /**
     * @param array<mixed>|bool|float|int|string|null $value
     * @param array<string, array<mixed>|int|string>  $beside
     */
    private function withShipped(string $parameter, mixed $value, array $beside = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach ($this->shipped() as $name => $shipped) {
            $container->setParameter($name, $shipped);
        }
        foreach ($beside as $name => $besideValue) {
            $container->setParameter($name, $besideValue);
        }
        $container->setParameter($parameter, $value);

        return $container;
    }

    /** @return array<string, array<mixed>|bool|float|int|string|null> the operator parameters as services.yaml ships them */
    private function shipped(): array
    {
        $file = Yaml::parseFile(__DIR__.'/../../../../../config/services.yaml', Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($file);
        self::assertIsArray($file['parameters'] ?? null);
        $names = array_values(array_filter(\array_map('strval', array_keys($file['parameters'])), static fn (string $name): bool => str_starts_with($name, 'app.')));
        $shipped = [];
        foreach ($names as $name) {
            self::assertArrayHasKey($name, $file['parameters']);
            $value = $file['parameters'][$name];
            self::assertTrue(\is_array($value) || \is_scalar($value) || null === $value, $name.' is a value a container holds');
            $shipped[$name] = $value;
        }

        return $shipped;
    }
}
