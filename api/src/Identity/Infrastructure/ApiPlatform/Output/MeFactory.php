<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\ApiPlatform\Output;

use App\Fiscal\Application\Preset\FiscalPresets;
use App\Identity\Application\Account\DemoAccounts;
use App\Identity\Application\CompanyProof\EntryProof;
use App\Identity\Application\CustomerScreen\CustomerScreenLock;
use App\Identity\Application\Login\PasskeySignInSettings;
use App\Identity\Application\Mfa\Passkey\PasskeyHost;
use App\Identity\Application\StepUp\ScreenProofs;
use App\Identity\Domain\Model\Passkey;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\PasskeyRepository;
use App\Identity\Domain\Repository\RecoveryCodeRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Infrastructure\ApiPlatform\Resource\Me;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Licensing\Application\CompanyStandings;
use App\ModuleRegistry\Application\ModuleCatalog;
use App\ModuleRegistry\Application\ModuleManifest;
use App\ModuleRegistry\Application\ModuleStates;
use App\Records\Application\RecordsUndoWindow;
use App\Settings\Application\PhoneSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Application\SupportSettings;
use App\Shared\Application\Phones\PhoneNumbers;
use App\Shared\Application\Phones\PhonePolicy;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Infrastructure\Http\PhoneAddresses;
use App\Tenancy\Application\Mfa\MfaRequirement;
use App\Tenancy\Application\Session\CompanyEntry;
use App\Tenancy\Application\Session\DescribeWorkingContext;
use App\Tenancy\Application\Session\WorkingContext;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Symfony\Component\Uid\Uuid;

/** The signed-in state of the authenticated account: the user row, the Tenancy working context and its modules. */
final readonly class MeFactory
{
    /**
     * The kinds of change whose writes move what this answers: a company's status, closing, logo or required second
     * factor, a membership or role and its permissions, a module switched, a subscription's standing and the payments
     * declared towards it, a support grant, the platform's own settings (its phone policy) and a company's (how long a
     * delete stays undoable, which every screen says). The shell reads the session
     * again on each (`SESSION_KINDS`, web/src/app/shared/session/session-kinds.ts, which `SessionKindsTest` holds to
     * this list): a field added here names the kind its writer says.
     */
    public const array CHANGED_BY = ['company', 'membership', 'module', 'payment_declaration', 'company_setting', 'platform_setting', 'role', 'subscription', 'support_grant'];

    public function __construct(
        private UserRepository $users,
        private DescribeWorkingContext $describeWorkingContext,
        private MfaRequirement $mfaRequirement,
        private ModuleStates $modules,
        private PasskeyRepository $passkeys,
        private PasskeyHost $passkeyHost,
        private CompanyStandings $standings,
        private ModuleCatalog $catalog,
        private CustomerScreenLock $customerScreen,
        private ReadSetting $settings,
        private DemoAccounts $demoAccounts,
        private RecoveryCodeRepository $recoveryCodes,
        private PhoneNumbers $phones,
        private CompanyEntry $entry,
        private ScreenProofs $screenProofs,
        private CompanyRepository $companies,
        private RecordsUndoWindow $windows,
        private PhonePolicy $phonePolicy,
        private FiscalPresets $presets,
        private PhoneAddresses $phoneAddresses,
    ) {
    }

    public function for(SecurityUser $account): Me
    {
        $user = $this->users->ofId($account->getId()) ?? throw new \LogicException('An authenticated account always has a user row.');
        $context = $this->describeWorkingContext->for($user->getId());
        $modules = null === $context ? [] : $this->modules->enabledKeys(Uuid::fromString($context->companyId));

        // A company closed down pays for nothing: kept for its records, its subscription is no longer judged.
        $standing = null === $context || Company::STATUS_CLOSED === $context->status ? null : $this->standings->of(Uuid::fromString($context->companyId));

        $planned = array_values(\array_map(
            static fn (ModuleManifest $manifest) => new MePlannedModule($manifest->key, (string) $manifest->planned),
            array_filter($this->catalog->all(), static fn (ModuleManifest $manifest) => null !== $manifest->planned),
        ));

        return Me::of($user, $context, $this->mfaRequirement->appliesTo($user), $modules, \count($passkeys = $this->passkeys->ofUser($user)), $standing, $planned, $this->customerScreen->lockedFor($user->getId())?->toRfc4122(), $this->support(), $this->demoAccounts->isDemo($user->getId()), $this->recoveryCodes->countFor($user), true === $this->settings->value(new SettingContext(), PasskeySignInSettings::ALLOWED), $this->proofAsked($user, $context), $this->phonePolicy->keepsOutsideRanges() ? PhoneSettings::KEEP : PhoneSettings::REFUSE, $this->screenProofs->ofStepUp($user), \count(array_filter($passkeys, fn (Passkey $passkey): bool => $this->passkeyHost->madeHere($passkey->getHost()))), \count(array_filter($passkeys, fn (Passkey $passkey): bool => null === $this->passkeyHost->addressOf($passkey->getHost()))), $this->recordsUndoableSeconds($context), $this->eInvoicingFormats($context), $this->phoneAddresses->printed());
    }

    /**
     * Which e-invoice formats the working company's invoices are written in: its country's law, so its preset's.
     *
     * @return list<string>
     */
    private function eInvoicingFormats(?WorkingContext $context): array
    {
        $company = null === $context ? null : $this->companies->ofId(Uuid::fromString($context->companyId));

        return null === $company ? [] : $this->presets->get($company->getFiscalPreset())->eInvoicingFormats;
    }

    /** What every screen says of how long a delete stays undoable: the company's window, none without a company. */
    private function recordsUndoableSeconds(?WorkingContext $context): int
    {
        $company = null === $context ? null : $this->companies->ofId(Uuid::fromString($context->companyId));

        return null === $company ? 0 : $this->windows->seconds($company);
    }

    private function proofAsked(User $user, ?WorkingContext $context): ?EntryProof
    {
        if (null === $context || !$this->entry->wouldAwaitProof($user->getId(), Uuid::fromString($context->companyId))) {
            return null;
        }
        $company = $this->companies->ofId(Uuid::fromString($context->companyId));

        return null === $company ? null : $this->screenProofs->ofEntry($user, $company);
    }

    private function support(): MeSupport
    {
        $channel = function (string $key): ?string {
            $value = $this->settings->value(new SettingContext(), $key);

            return \is_string($value) && '' !== TypedText::trimmed($value) ? TypedText::trimmed($value) : null;
        };

        // Both numbers are kept as E.164 and shown grouped as their country writes them; a link dials the digits.
        $grouped = fn (?string $number): ?string => null === $number ? null : $this->phones->grouped($number);

        return new MeSupport($grouped($channel(SupportSettings::PHONE)), $grouped($channel(SupportSettings::WHATSAPP)), $channel(SupportSettings::EMAIL));
    }
}
