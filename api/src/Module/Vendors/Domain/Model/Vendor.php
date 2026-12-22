<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Vendors\Domain\Model;

use App\Module\Vendors\Domain\Exception\InvalidVendor;
use App\Module\Vendors\Domain\ValueObject\VendorCheckReason;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\CheckMark;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Someone a company buys from (docs/SPEC.md § 4 vendor). Its number is the company's to choose and unique in it.
 * Once anything names it, an expense, an order or a movement, it is deactivated, or merged into another vendor, rather
 * than deleted; nothing naming it, it is deleted and may be put back.
 */
#[ORM\Entity]
#[ORM\Table(name: 'vendor')]
#[ORM\Index(name: 'idx_vendor_company', columns: ['company_id'])]
#[ORM\UniqueConstraint(name: 'uniq_vendor_company_number', columns: ['company_id', 'number'])]
class Vendor implements CompanyOwned
{
    public const string NUMBER = '/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,31}$/D';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column(length: 32)]
    private string $number;

    #[ORM\Column(length: VendorProfile::NAME_MAX)]
    private string $name;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $legalName = null;

    /** @var array<string, string> registration numbers by the preset's identifier key */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '{}'])]
    private array $identifiers = [];

    #[ORM\Column(length: 254, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $phone = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $website = null;

    #[ORM\Embedded(class: PostalAddress::class, columnPrefix: 'address_')]
    private PostalAddress $address;

    #[ORM\Column(length: 34, nullable: true)]
    private ?string $iban = null;

    #[ORM\Column(length: 11, nullable: true)]
    private ?string $bic = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $paymentTermsDays = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notes = null;

    /** An id rather than an association: vendors work without the expenses module, which depends on them. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $defaultExpenseCategoryId = null;

    #[ORM\Column]
    private bool $isActive = true;

    /** « À vérifier » as a person set it, on the form or through a file's row. */
    #[ORM\Column(options: ['default' => false])]
    private bool $toCheck = false;

    /** What to look at, kept while the mark is on. */
    #[ORM\Column(length: CheckMark::NOTE_MAX, nullable: true)]
    private ?string $checkNote = null;

    /** « Nom douteux »: a name a file could not vouch for, until the vendor is renamed or a person says it is right. */
    #[ORM\Column(options: ['default' => false])]
    private bool $nameDoubtful = false;

    /**
     * The vendor this one was merged into, which lists, pickers and reports show in its place; written by the records
     * engine, which also switches it off, and emptied again by « Annuler la fusion ».
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'merged_into_id', nullable: true)]
    private ?Vendor $mergedInto = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** Doctrine counts each save, so an editor of an older version is told rather than overwriting it. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    private function __construct(Company $company, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /** @throws InvalidVendor */
    public static function create(Company $company, string $number, VendorProfile $profile, \DateTimeImmutable $now): self
    {
        $vendor = new self($company, $now);
        $vendor->number = self::number($number);
        $vendor->apply($profile);

        return $vendor;
    }

    /**
     * @return list<string> the fields that changed, none when the revision says what the vendor already says
     *
     * @throws InvalidVendor
     */
    public function revise(string $number, VendorProfile $profile, bool $isActive, \DateTimeImmutable $now): array
    {
        $number = self::number($number);

        $changed = $number === $this->number ? [] : ['number'];
        $changed = [...$changed, ...$profile->differencesFrom($this->getProfile())];
        // A rename is the owner settling the name a file was unsure of.
        if ($this->nameDoubtful && $profile->name !== $this->name) {
            $this->nameDoubtful = false;
            $changed[] = 'nameDoubtful';
        }
        if ($isActive !== $this->isActive) {
            $changed[] = 'isActive';
        }
        if ([] === $changed) {
            return [];
        }

        $this->number = $number;
        $this->apply($profile);
        $this->isActive = $isActive;
        $this->updatedAt = $now;

        return $changed;
    }

    /**
     * The mark and its note as a person writes them, and whether the name is still in doubt: a person may say it is
     * right, never put a doubt back, which only a file's row does.
     *
     * @return list<string> the fields that changed
     *
     * @throws InvalidVendor
     */
    public function reviseCheck(CheckMark $mark, bool $nameDoubtful, \DateTimeImmutable $now): array
    {
        $refusal = CheckMark::noteRefusal($mark->note);
        if (null !== $refusal) {
            throw new InvalidVendor('checkNote', $refusal->message, $refusal->reason, $refusal->params);
        }
        $nameDoubtful = $nameDoubtful && $this->nameDoubtful;
        $changed = [];
        if ($mark->marked !== $this->toCheck) {
            $changed[] = 'toCheck';
        }
        if ($mark->note !== $this->checkNote) {
            $changed[] = 'checkNote';
        }
        if ($nameDoubtful !== $this->nameDoubtful) {
            $changed[] = 'nameDoubtful';
        }
        if ([] !== $changed) {
            $this->toCheck = $mark->marked;
            $this->checkNote = $mark->note;
            $this->nameDoubtful = $nameDoubtful;
            $this->updatedAt = $now;
        }

        return $changed;
    }

    /** A file's row naming a vendor it cannot vouch for; the owner renames, merges or confirms it. */
    public function markNameDoubtful(\DateTimeImmutable $now): void
    {
        if (!$this->nameDoubtful) {
            $this->nameDoubtful = true;
            $this->updatedAt = $now;
        }
    }

    public function getCheckMark(): CheckMark
    {
        return new CheckMark($this->toCheck, $this->checkNote);
    }

    public function isNameDoubtful(): bool
    {
        return $this->nameDoubtful;
    }

    /** @return list<VendorCheckReason> what the vendor lacks, in the order a screen lists it */
    public function checkReasons(): array
    {
        return $this->nameDoubtful ? [VendorCheckReason::NameDoubtful] : [];
    }

    public function getProfile(): VendorProfile
    {
        return new VendorProfile(
            $this->name,
            $this->legalName,
            $this->identifiers,
            $this->email,
            $this->phone,
            $this->website,
            $this->address,
            $this->iban,
            $this->bic,
            $this->paymentTermsDays,
            $this->notes,
            $this->defaultExpenseCategoryId,
        );
    }

    private function apply(VendorProfile $profile): void
    {
        // Held to the form's rules as it is written; read back from a stored row, it is not held again.
        $profile->check(['email' => $this->email, 'phone' => $this->phone]);
        $this->name = $profile->name;
        $this->legalName = $profile->legalName;
        $this->identifiers = $profile->identifiers;
        $this->email = $profile->email;
        $this->phone = $profile->phone;
        $this->website = $profile->website;
        $this->address = $profile->address;
        $this->iban = $profile->iban;
        $this->bic = $profile->bic;
        $this->paymentTermsDays = $profile->paymentTermsDays;
        $this->notes = $profile->notes;
        $this->defaultExpenseCategoryId = $profile->defaultExpenseCategoryId;
    }

    private static function number(string $number): string
    {
        $number = TypedText::trimmed($number);
        if (1 !== preg_match(self::NUMBER, $number)) {
            throw new InvalidVendor('number', \sprintf('"%s" is not a vendor number: 1 to 32 letters, digits, dots, dashes, slashes or underscores.', $number), 'invalid_number', ['max' => 32]);
        }

        return $number;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getMergedInto(): ?self
    {
        return $this->mergedInto;
    }

    /** Merged into another: issued documents and movements still name it, nothing new does. */
    public function isMergedAway(): bool
    {
        return null !== $this->mergedInto;
    }

    /** The vendor this one stands for: the vendor kept when it was merged away, itself otherwise. */
    public function standingFor(): self
    {
        return $this->mergedInto ?? $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
