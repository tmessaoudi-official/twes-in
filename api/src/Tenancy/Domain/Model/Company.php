<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\Model;

use App\Tenancy\Domain\Exception\CompanyClosedDown;
use App\Tenancy\Domain\Exception\InvalidClosing;
use App\Tenancy\Domain\Exception\PeriodClosed;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tenancy\Domain\ValueObject\Permission;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * The tenant: a company's identity, its fiscal preset and its profile (identifiers, address, banking, terms), what its
 * operator decided of it, and how far its books are closed.
 */
#[ORM\Entity]
#[ORM\Table(name: 'company')]
class Company
{
    public const string STATUS_PENDING = 'pending';
    public const string STATUS_ACTIVE = 'active';
    public const string STATUS_SUSPENDED = 'suspended';
    /** Closed down by its owner: read, never worked in, until its retention ends and it is removed. */
    public const string STATUS_CLOSED = 'closed';

    /** The longest reason an operator may give for a refusal or a suspension, its column's length. */
    public const int SUSPENSION_REASON_MAX = 500;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(length: 160)]
    private string $name;

    #[ORM\Column(length: 2)]
    private string $countryCode;

    /**
     * The fiscal preset (api/config/fiscal/<key>.yaml) the company's taxes were copied from: its country's. A column
     * of its own because a country may come to carry several presets, a free zone or an offshore regime.
     */
    #[ORM\Column(length: 8)]
    private string $fiscalPreset;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(length: 35)]
    private string $locale;

    #[ORM\Column(length: 64)]
    private string $timezone;

    #[ORM\Column(length: 16)]
    private string $status = self::STATUS_ACTIVE;

    /**
     * Whether every member of this company must carry a second factor. A column rather than a setting: it is older than
     * the settings, and moving it there would be a data migration.
     */
    #[ORM\Column]
    private bool $mfaRequired = false;

    /**
     * The last day of the closed period: no document is dated on or before it. Null while nothing is closed. It moves
     * forward only, and never reaches the company's today.
     */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedThrough = null;

    /** Moved by every save: the profile form sends back the one it read, and a save of an older one is refused. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    /**
     * When the company was first opened, by an operator's approval or on its own when nobody had to decide; null while
     * it was never opened. A company suspended without one was refused, and is told so (docs/SPEC.md § 7, 2026-10-27).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $approvedAt = null;

    /** What the operator gave as the reason of a refusal or a suspension; null when none or while it is open. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $suspensionReason = null;

    /** When its owner closed the company down; null while it works. Not the accounting period's closedThrough. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedDownAt = null;

    /** Until when its owner may take the closing back, as every member was told; null for one closed before it was kept. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $reopenUntil = null;

    /** The last day a closed company's records must be kept, fixed when it closed; the day after, it is removed. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $retainUntil = null;

    /**
     * When its owners were told the company is soon removed; null until then, and again once it reopens. Written by the
     * repository alone, outside the version: telling is no change to the company.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $removalToldAt = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $legalName = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $legalForm = null;

    /** @var array<string, string> registration numbers by the preset's identifier key */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '{}'])]
    private array $identifiers = [];

    #[ORM\Column(name: 'address_line1', length: 200, nullable: true)]
    private ?string $addressLine1 = null;

    #[ORM\Column(name: 'address_line2', length: 200, nullable: true)]
    private ?string $addressLine2 = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $postalCode = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $city = null;

    #[ORM\Column(length: 254, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $phone = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $website = null;

    #[ORM\Column(length: 34, nullable: true)]
    private ?string $iban = null;

    #[ORM\Column(length: 11, nullable: true)]
    private ?string $bic = null;

    /**
     * A literal, not CompanyProfile::STANDARD_REGIME: a property default naming another class's constant leaves the
     * class's defaults to be resolved at runtime, which Doctrine's lazy ghosts skip (PHP 8.5 asserts on it in
     * zend_lazy_object_init). CompanyProfileTest pins the two to the same value.
     */
    #[ORM\Column(length: 32, options: ['default' => 'standard'])]
    private string $vatRegime = 'standard';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $invoiceFooterText = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $latePenaltyText = null;

    /** Whether the company opted to pay VAT on the débits, where its preset offers the option. */
    #[ORM\Column(options: ['default' => false])]
    private bool $vatOnDebits = false;

    /** Whether the company pays the invoice stamp on its declaration, where its preset words that mention. */
    #[ORM\Column(options: ['default' => false])]
    private bool $stampOnDeclaration = false;

    /** Its authorization to pay it so, number and date as the company writes them. */
    #[ORM\Column(length: 200, nullable: true)]
    private ?string $stampAuthorization = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $name, string $countryCode, string $currency, string $locale, string $timezone, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->name = $name;
        $this->countryCode = strtoupper($countryCode);
        $this->fiscalPreset = $this->countryCode;
        $this->currency = strtoupper($currency);
        $this->locale = $locale;
        $this->timezone = $timezone;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        // Open from the start, as nobody had to decide.
        $this->approvedAt = $now;
    }

    /**
     * A company an operator creates has no owner yet, so nobody can sign into it: it waits, and its first
     * owner accepting the invitation activates it (docs/SPEC.md § 7, 2026-09-09).
     */
    public static function pending(string $name, string $countryCode, string $currency, string $locale, string $timezone, \DateTimeImmutable $now): self
    {
        $company = new self($name, $countryCode, $currency, $locale, $timezone, $now);
        $company->status = self::STATUS_PENDING;
        $company->approvedAt = null;

        return $company;
    }

    /**
     * Idempotent: a company that is already active stays active, and its timestamp does not move.
     *
     * @throws CompanyClosedDown nothing but its owner's reopening brings a closed company back
     */
    public function activate(\DateTimeImmutable $now): void
    {
        $this->refuseWhenClosedDown();
        $this->changeStatusTo(self::STATUS_ACTIVE, $now);
        $this->approvedAt ??= $this->updatedAt;
        $this->suspensionReason = null;
    }

    /**
     * Closes it to its members, an operator's reason kept for them to read: a company never opened is thereby refused.
     *
     * @throws CompanyClosedDown
     */
    public function suspend(\DateTimeImmutable $now, ?string $reason = null): void
    {
        if (null !== $reason && mb_strlen($reason) > self::SUSPENSION_REASON_MAX) {
            throw new \InvalidArgumentException(\sprintf('A reason holds at most %d characters.', self::SUSPENSION_REASON_MAX));
        }
        $this->refuseWhenClosedDown();
        $this->changeStatusTo(self::STATUS_SUSPENDED, $now);
        $this->suspensionReason = $reason;
    }

    /**
     * Says anew why it is suspended, while it stays suspended: the operator's second « Suspendre » where the operators
     * have it replace the reason.
     */
    public function changeSuspensionReason(?string $reason): void
    {
        if (self::STATUS_SUSPENDED !== $this->status) {
            throw new \LogicException('Only a suspended company has a suspension reason to change.');
        }
        if (null !== $reason && mb_strlen($reason) > self::SUSPENSION_REASON_MAX) {
            throw new \InvalidArgumentException(\sprintf('A reason holds at most %d characters.', self::SUSPENSION_REASON_MAX));
        }
        $this->suspensionReason = $reason;
    }

    /** Whether it was ever opened: its suspension is then a suspension, never a refusal. */
    public function wasOpened(): bool
    {
        return null !== $this->approvedAt;
    }

    public function getApprovedAt(): ?\DateTimeImmutable
    {
        return $this->approvedAt;
    }

    public function getSuspensionReason(): ?string
    {
        return $this->suspensionReason;
    }

    /**
     * Its owner closes the company down: it stops working at once and is kept, read-only, until $retainUntil, and may be
     * taken back until $reopenUntil.
     *
     * @throws CompanyClosedDown when it is already closed
     * @throws \DomainException  when it is not working: a company pending approval or suspended has nothing to close
     */
    public function closeDown(\DateTimeImmutable $now, \DateTimeImmutable $retainUntil, \DateTimeImmutable $reopenUntil): void
    {
        $this->refuseWhenClosedDown();
        if (!$this->isActive()) {
            throw new \DomainException('Only a working company is closed down.');
        }
        $this->changeStatusTo(self::STATUS_CLOSED, $now);
        $this->closedDownAt = $now;
        $this->retainUntil = $retainUntil;
        $this->reopenUntil = $reopenUntil;
    }

    /** Takes a closing back, which its owner may do only within the days the platform sets (CloseDownCompany::reopen). */
    public function reopen(\DateTimeImmutable $now): void
    {
        if (!$this->isClosedDown()) {
            throw new \DomainException('Only a closed company is reopened.');
        }
        $this->changeStatusTo(self::STATUS_ACTIVE, $now);
        $this->closedDownAt = null;
        $this->retainUntil = null;
        $this->reopenUntil = null;
        $this->removalToldAt = null;
    }

    public function isClosedDown(): bool
    {
        return self::STATUS_CLOSED === $this->status;
    }

    /** Whether a member of this company, closed down, may still be granted the permission; a working company grants by role. */
    public function permitsWhileClosedDown(string $permission): bool
    {
        return Permission::reads($permission);
    }

    public function getClosedDownAt(): ?\DateTimeImmutable
    {
        return $this->closedDownAt;
    }

    public function getReopenUntil(): ?\DateTimeImmutable
    {
        return $this->reopenUntil;
    }

    public function getRetainUntil(): ?\DateTimeImmutable
    {
        return $this->retainUntil;
    }

    private function refuseWhenClosedDown(): void
    {
        if ($this->isClosedDown()) {
            throw new CompanyClosedDown('A closed company is reopened by its owner, and only within the days allowed.');
        }
    }

    private function changeStatusTo(string $status, \DateTimeImmutable $now): void
    {
        if ($status === $this->status) {
            return;
        }
        $this->status = $status;
        $this->updatedAt = $now;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCountryCode(): string
    {
        return $this->countryCode;
    }

    public function getFiscalPreset(): string
    {
        return $this->fiscalPreset;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return self::STATUS_ACTIVE === $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getProfile(): CompanyProfile
    {
        return new CompanyProfile(
            $this->legalName,
            $this->legalForm,
            $this->identifiers,
            $this->addressLine1,
            $this->addressLine2,
            $this->postalCode,
            $this->city,
            $this->email,
            $this->phone,
            $this->website,
            $this->iban,
            $this->bic,
            $this->vatRegime,
            $this->invoiceFooterText,
            $this->latePenaltyText,
            $this->vatOnDebits,
            $this->stampOnDeclaration,
            $this->stampAuthorization,
        );
    }

    /**
     * Puts its name right: a document issued or sent keeps the one it was printed with (`SellerSnapshot`).
     *
     * @return bool whether it was another name
     */
    public function rename(string $name, \DateTimeImmutable $now): bool
    {
        if ($name === $this->name) {
            return false;
        }
        $this->name = $name;
        $this->updatedAt = $now;

        return true;
    }

    /** @return bool whether this changed anything, so a caller records a revision only when there was one */
    public function reviseProfile(CompanyProfile $profile, \DateTimeImmutable $now): bool
    {
        if ($this->getProfile()->equals($profile)) {
            return false;
        }

        $this->legalName = $profile->legalName;
        $this->legalForm = $profile->legalForm;
        $this->identifiers = $profile->identifiers;
        $this->addressLine1 = $profile->addressLine1;
        $this->addressLine2 = $profile->addressLine2;
        $this->postalCode = $profile->postalCode;
        $this->city = $profile->city;
        $this->email = $profile->email;
        $this->phone = $profile->phone;
        $this->website = $profile->website;
        $this->iban = $profile->iban;
        $this->bic = $profile->bic;
        $this->vatRegime = $profile->vatRegime;
        $this->invoiceFooterText = $profile->invoiceFooterText;
        $this->latePenaltyText = $profile->latePenaltyText;
        $this->vatOnDebits = $profile->vatOnDebits;
        $this->stampOnDeclaration = $profile->stampOnDeclaration;
        $this->stampAuthorization = $profile->stampAuthorization;
        $this->updatedAt = $now;

        return true;
    }

    public function isMfaRequired(): bool
    {
        return $this->mfaRequired;
    }

    /** @return bool whether this changed anything, so a caller can stay quiet when it did not */
    public function requireMfa(bool $required, \DateTimeImmutable $now): bool
    {
        if ($this->mfaRequired === $required) {
            return false;
        }

        $this->mfaRequired = $required;
        $this->updatedAt = $now;

        return true;
    }

    public function getClosedThrough(): ?\DateTimeImmutable
    {
        return $this->closedThrough;
    }

    /**
     * Closes the books through a day before today, and never opens them again: a day before the one already closed is
     * refused, and the same day changes nothing.
     *
     * @param \DateTimeImmutable $today the company's own day
     *
     * @return bool whether this changed anything
     *
     * @throws InvalidClosing
     */
    public function closeThrough(\DateTimeImmutable $day, \DateTimeImmutable $today, \DateTimeImmutable $now): bool
    {
        $asked = $day->format('Y-m-d');
        if ($asked >= $today->format('Y-m-d')) {
            throw new InvalidClosing(\sprintf('The books close through a day before today, %s, which is still being worked.', $today->format('Y-m-d')), 'on_or_before', $today->modify('-1 day')->format('Y-m-d'));
        }
        $current = $this->closedThrough?->format('Y-m-d');
        if (null !== $current && $asked < $current) {
            throw new InvalidClosing(\sprintf('The books are closed through %s, and a closed period never opens again.', $current), 'on_or_after', $current);
        }
        if ($asked === $current) {
            return false;
        }
        $this->closedThrough = new \DateTimeImmutable($asked, new \DateTimeZone('UTC'));
        $this->updatedAt = $now;

        return true;
    }

    /**
     * Refuses a document dated on or before the last closed day.
     *
     * @throws PeriodClosed
     */
    public function assertOpenOn(\DateTimeImmutable $day): void
    {
        $closed = $this->closedThrough?->format('Y-m-d');
        if (null !== $closed && $day->format('Y-m-d') <= $closed) {
            throw new PeriodClosed(\sprintf('The books are closed through %s, and no document is dated on or before it (%s).', $closed, $day->format('Y-m-d')));
        }
    }
}
