<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Identity\Application\Account\DemoAccounts;
use App\Identity\Application\CompanyProof\EntryProof;
use App\Identity\Domain\Model\User;
use App\Identity\Infrastructure\ApiPlatform\Output\MeClosing;
use App\Identity\Infrastructure\ApiPlatform\Output\MeCompany;
use App\Identity\Infrastructure\ApiPlatform\Output\MeCompanyProof;
use App\Identity\Infrastructure\ApiPlatform\Output\MeMfa;
use App\Identity\Infrastructure\ApiPlatform\Output\MePlannedModule;
use App\Identity\Infrastructure\ApiPlatform\Output\MeSubscription;
use App\Identity\Infrastructure\ApiPlatform\Output\MeSupport;
use App\Identity\Infrastructure\ApiPlatform\Output\MeUser;
use App\Identity\Infrastructure\ApiPlatform\State\Provider\MeProvider;
use App\Licensing\Domain\ValueObject\Access;
use App\Licensing\Domain\ValueObject\Standing;
use App\Settings\Application\PhoneSettings;
use App\Tenancy\Application\Session\WorkingContext;

/**
 * Who am I, where am I working, what may I do. The same shape is returned by a successful login, so the SPA
 * has one type for "the signed-in state".
 */
#[ApiResource(
    shortName: 'Me',
    // skip_null_values off: the login answer is serialized by the plain serializer and this one by API Platform, and the
    // SPA holds one type for both, so a null field is written in both rather than missing from one.
    operations: [new Get(uriTemplate: '/auth/me', provider: MeProvider::class, security: 'is_granted("ROLE_USER")', normalizationContext: ['skip_null_values' => false])],
)]
final readonly class Me
{
    /**
     * @param list<string>          $permissions    permission strings the user holds in the current company; ["*"] for an owner
     * @param list<string>          $modules        keys of the modules the current company has on
     * @param list<MePlannedModule> $plannedModules the modules not built yet, in key order: the menus show them « Bientôt »
     */
    public function __construct(
        #[ApiProperty(required: true)] public MeUser $user,
        #[ApiProperty(required: true)] public ?MeCompany $company,
        #[ApiProperty(required: true, schema: ['type' => 'array', 'items' => ['type' => 'string']])] public array $permissions,
        #[ApiProperty(required: true)] public MeMfa $mfa,
        #[ApiProperty(required: true, schema: ['type' => 'array', 'items' => ['type' => 'string']])] public array $modules = [],
        #[ApiProperty(required: true)] public array $plannedModules = [],
        /** The company whose customer screen holds this sign-in, null while none does: every tab opens on it. */
        #[ApiProperty(required: true)] public ?string $customerScreenCompanyId = null,
        /** How to reach the platform's operators, from the help panel. */
        #[ApiProperty(required: true)] public MeSupport $support = new MeSupport(),
        /** Until when the working company lets the platform's support read it, null while it does not: the banner. */
        #[ApiProperty(required: true)] public ?string $supportAccessUntil = null,
        /** What the owner said is wrong, for the support reading the company; null for a member: the banner. */
        #[ApiProperty(required: true)] public ?string $supportAccessReason = null,
        /** What the working company asks before this sign-in acts in it, null once it has proved itself there. */
        #[ApiProperty(required: true)] public ?MeCompanyProof $companyProof = null,
        /**
         * The platform's policy for a phone outside the ranges its country hands out, « refuse » or « keep »: the phone
         * fields judge a number as the API will (Settings\Application\PhoneSettings).
         */
        #[ApiProperty(required: true, schema: ['type' => 'string', 'enum' => [PhoneSettings::REFUSE, PhoneSettings::KEEP]])] public string $phonesOutsideRanges = PhoneSettings::REFUSE,
        /** What proving this sign-in again asks of it, before an export or a change a stranger at the screen must not make. */
        #[ApiProperty(required: true)] public MeCompanyProof $stepUpProof = new MeCompanyProof(false, false, true),
        /** Where a phone opens this installation, for a code printed from a computer whose own address no phone reaches; null when it names none. */
        #[ApiProperty(required: true)] public ?string $phoneAddress = null,
    ) {
    }

    /**
     * @param list<string>          $modules           keys of the modules the working company has on, none without one
     * @param Standing|null         $standing          where the working company stands in its subscription, null when licensing does not manage it
     * @param list<MePlannedModule> $plannedModules    the modules not built yet, whoever is signed in
     * @param list<string>          $eInvoicingFormats the e-invoice formats the working company's invoices are written in
     */
    public static function of(User $user, ?WorkingContext $context, bool $mfaRequired = false, array $modules = [], int $passkeys = 0, ?Standing $standing = null, array $plannedModules = [], ?string $customerScreenCompanyId = null, MeSupport $support = new MeSupport(), bool $demo = false, int $recoveryCodes = 0, bool $passkeySignInAllowed = false, ?EntryProof $companyProof = null, string $phonesOutsideRanges = PhoneSettings::REFUSE, ?EntryProof $stepUpProof = null, int $passkeysHere = 0, int $passkeysGone = 0, int $recordsUndoableSeconds = 0, array $eInvoicingFormats = [], ?string $phoneAddress = null): self
    {
        return new self(
            new MeUser($user->getId()->toRfc4122(), $demo ? DemoAccounts::SHOWN_AS : $user->getEmail()->value, $user->getDisplayName(), $user->getLocale(), $user->isPlatformOperator(), $demo),
            null === $context ? null : new MeCompany($context->companyId, $context->name, $context->countryCode, $context->currency, $context->locale, $context->timezone, $context->status, $context->role, (null === $standing ? Access::Full : $standing->access)->value, null === $standing ? null : MeSubscription::of($standing), $context->logoVersion, null === $context->closing ? null : MeClosing::of($context->closing), $context->refused, $context->suspensionReason, $recordsUndoableSeconds, $eInvoicingFormats),
            null === $context ? [] : $context->permissions,
            new MeMfa($user->hasTotp() || $passkeys > 0, $mfaRequired, $user->hasTotp(), $passkeys, $recoveryCodes, $user->signsInWithPasskey(), $passkeySignInAllowed, $passkeysHere, $passkeysGone),
            $modules,
            $plannedModules,
            $customerScreenCompanyId,
            $support,
            $context?->supportAccessUntil?->format(\DateTimeInterface::ATOM),
            $context?->supportAccessReason,
            null === $companyProof ? null : MeCompanyProof::of($companyProof),
            $phonesOutsideRanges,
            null === $stepUpProof ? new MeCompanyProof(false, false, true) : MeCompanyProof::of($stepUpProof),
            $phoneAddress,
        );
    }
}
