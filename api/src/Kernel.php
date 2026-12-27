<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App;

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
use App\Identity\Infrastructure\StepUp\StepUpBounds;
use App\ImportExport\Infrastructure\Scheduler\ImportJobBounds;
use App\Inbox\Infrastructure\InboxPageBounds;
use App\Inbox\Infrastructure\Mail\MailStopKeysBounds;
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
use App\Shared\Infrastructure\DevelopmentKeys;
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
use App\Shared\Infrastructure\Validation\DefaultRefusalReasonsPass;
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
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Before the container is built, not after: a production instance running on the committed development keys
     * is not something to report, it is something to stop (docs/SPEC.md § 8 row 22, review S10). Dotenv has
     * already put the environment in `$_SERVER` by the time anything constructs a kernel.
     */
    public function boot(): void
    {
        DevelopmentKeys::check($this->getEnvironment(), $_SERVER + $_ENV);

        parent::boot();
    }

    /**
     * A deployment whose operator parameters are out of their bounds is refused when its container is built; every
     * constraint written with no reason answers its kind's (`DefaultRefusalReasons`).
     */
    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new DefaultRefusalReasonsPass());
        $container->addCompilerPass(new StepUpBounds());
        $container->addCompilerPass(new SessionBounds());
        $container->addCompilerPass(new SupportVisitBounds());
        $container->addCompilerPass(new RecoveryCodeBounds());
        $container->addCompilerPass(new PasswordResetBounds());
        $container->addCompilerPass(new EmailChangeBounds());
        $container->addCompilerPass(new PasswordLengthBounds());
        $container->addCompilerPass(new MailStopKeysBounds());
        $container->addCompilerPass(new SupportWindowBounds());
        $container->addCompilerPass(new InvitationBounds());
        $container->addCompilerPass(new ErrorReportingMasksBounds());
        $container->addCompilerPass(new RestoreStepUpBounds());
        $container->addCompilerPass(new ClientErrorBounds());
        $container->addCompilerPass(new SubmissionRetryBounds());
        $container->addCompilerPass(new SignupBounds());
        $container->addCompilerPass(new RecordUndoBounds());
        $container->addCompilerPass(new ErasureUndoBounds());
        $container->addCompilerPass(new LockoutBounds());
        $container->addCompilerPass(new PendingSecondFactorBounds());
        $container->addCompilerPass(new CompanyProofBounds());
        $container->addCompilerPass(new RealtimeTokenBounds());
        $container->addCompilerPass(new DemoBounds());
        $container->addCompilerPass(new LongRequestBounds());
        $container->addCompilerPass(new HealthBounds());
        $container->addCompilerPass(new DraftWatchBounds());
        $container->addCompilerPass(new RecurringPassBounds());
        $container->addCompilerPass(new RecurringExpensePassBounds());
        $container->addCompilerPass(new PhotoQualityBounds());
        $container->addCompilerPass(new CostHistoryBounds());
        $container->addCompilerPass(new ReportDocumentsBounds());
        $container->addCompilerPass(new ReportPeriodBounds());
        $container->addCompilerPass(new JournalPeriodBounds());
        $container->addCompilerPass(new RoleHoldersBounds());
        $container->addCompilerPass(new PickerBounds());
        $container->addCompilerPass(new CustomerScreenBounds());
        $container->addCompilerPass(new SubscriptionHistoryBounds());
        $container->addCompilerPass(new CompaniesPerPersonBounds());
        $container->addCompilerPass(new RemovalNoticeBounds());
        $container->addCompilerPass(new LapseNoticeBounds());
        $container->addCompilerPass(new UnnamedBytesBounds());
        $container->addCompilerPass(new ImportJobBounds());
        $container->addCompilerPass(new RemovedPhotosBounds());
        $container->addCompilerPass(new PhotoCacheBounds());
        $container->addCompilerPass(new EarlierNumberingDaysBounds());
        $container->addCompilerPass(new RateLimitBounds());
        $container->addCompilerPass(new FailedSignInPurgeBounds());
        $container->addCompilerPass(new DataCheckBounds());
        $container->addCompilerPass(new AttachmentBounds());
        $container->addCompilerPass(new AccountDeletionBounds());
        $container->addCompilerPass(new InboxPageBounds());
        $container->addCompilerPass(new ProductPhotoBounds());
        $container->addCompilerPass(new UploadWeightBounds());
        $container->addCompilerPass(new DebugRecordsBounds());
        $container->addCompilerPass(new PdfCatchUpBounds());
        $container->addCompilerPass(new InflatedWorkbookBounds());
        $container->addCompilerPass(new ScratchRoomBounds());
        $container->addCompilerPass(new TextCatalogueBounds());
        $container->addCompilerPass(new ListLimitsBounds());
    }

    /**
     * Symfony's documented override of the cache directory: the API suite's parallel workers each compile their own
     * container and keep their own cache pools there, as one worker's clearing a pool must not reach another's test.
     */
    public function getCacheDir(): string
    {
        $directory = $_SERVER['APP_CACHE_DIR'] ?? null;

        return \is_string($directory) && '' !== $directory ? $directory.'/'.$this->environment : parent::getCacheDir();
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    protected function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
