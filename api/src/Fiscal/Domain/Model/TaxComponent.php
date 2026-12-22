<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Domain\Model;

use App\Fiscal\Domain\Exception\InvalidFiscalValue;
use App\Fiscal\Domain\ValueObject\LanguageNames;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\Service\ListPosition;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\Service\WrittenDecimal;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A tax a company charges, copied from its fiscal preset at creation and then the company's own to edit. Its code and
 * family are fixed once created, because documents will refer to them; its rate, amount and threshold may change,
 * and documents keep the snapshot they were issued with. A document in a language the tax names prints that language's
 * name, any other its name.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tax_component')]
#[ORM\UniqueConstraint(name: 'uniq_tax_component_company_code', columns: ['company_id', 'code'])]
class TaxComponent implements CompanyOwned
{
    public const string CODE = '/^[A-Z][A-Z0-9_]{0,31}$/D';
    /** A percentage from 0 to 100 that fits NUMERIC(6,3). */
    private const string RATE = '/^(0|[1-9][0-9]{0,2})(\.[0-9]{1,3})?$/D';
    /** An amount that fits NUMERIC(14,3); the currency may allow fewer decimals. */
    private const string AMOUNT = '/^(0|[1-9][0-9]{0,10})(\.[0-9]{1,3})?$/D';
    /** Digits with a point at most, as BcMath reads them: `is_numeric` also takes « 1e3 », which BcMath refuses. */
    private const string PLAIN_DECIMAL = '/^-?[0-9]+(\.[0-9]+)?$/D';
    private const int NAME_MAX = 120;
    private const int MENTION_MAX = 500;
    private const int ACCOUNT_MAX = 20;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: self::NAME_MAX)]
    private string $name;

    /**
     * Null for a tax created before taxes were named by language, until the next start gives it its preset's names.
     *
     * @var array<string, string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $names = null;

    #[ORM\Column(length: 24, enumType: TaxKind::class)]
    private TaxKind $kind;

    #[ORM\Column(length: 16, enumType: TaxFamily::class)]
    private TaxFamily $family;

    #[ORM\Column(type: Types::DECIMAL, precision: 6, scale: 3, nullable: true)]
    private ?string $rate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $amount = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $threshold = null;

    #[ORM\Column]
    private bool $entersVatBase = false;

    #[ORM\Column]
    private bool $isDefault = false;

    #[ORM\Column]
    private bool $isActive = true;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $exemptionMention = null;

    #[ORM\Column]
    private int $sortOrder = 0;

    /** The account the accountant posts this tax to on a sale, as the company's chart writes it; none by default. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $salesAccount = null;

    /** The account the accountant posts this tax to on a purchase, as the company's chart writes it. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $purchasesAccount = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** Doctrine counts each save, so an editor of an older version is told rather than overwriting it. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    private function __construct(Company $company, string $code, TaxFamily $family, \DateTimeImmutable $now)
    {
        if (1 !== preg_match(self::CODE, $code)) {
            throw new InvalidFiscalValue('code', \sprintf('"%s" is not a tax code: capital letters, digits and underscores, starting with a letter.', $code), 'invalid_tax_code');
        }
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->code = $code;
        $this->family = $family;
        $this->kind = $family->kind();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * @param int                     $currencyScale the company currency's decimals, which an amount or a threshold may not exceed
     * @param array<array-key, mixed> $names         the name in other languages, by language
     */
    public static function create(
        Company $company,
        string $code,
        string $name,
        TaxFamily $family,
        ?string $rate,
        ?string $amount,
        ?string $threshold,
        bool $entersVatBase,
        bool $isDefault,
        ?string $exemptionMention,
        int $sortOrder,
        int $currencyScale,
        \DateTimeImmutable $now,
        array $names = [],
    ): self {
        $component = new self($company, $code, $family, $now);
        $component->apply($name, $names, $rate, $amount, $threshold, $entersVatBase, $isDefault, true, $exemptionMention, $sortOrder, $currencyScale);

        return $component;
    }

    /**
     * @param array<array-key, mixed>|null $names null keeps them as they are
     *
     * @return bool whether anything changed
     */
    public function revise(
        string $name,
        ?string $rate,
        ?string $amount,
        ?string $threshold,
        bool $entersVatBase,
        bool $isDefault,
        bool $isActive,
        ?string $exemptionMention,
        int $sortOrder,
        int $currencyScale,
        \DateTimeImmutable $now,
        ?array $names = null,
    ): bool {
        $before = $this->state();
        $this->apply($name, $names, $rate, $amount, $threshold, $entersVatBase, $isDefault, $isActive, $exemptionMention, $sortOrder, $currencyScale);
        if ($before === $this->state()) {
            return false;
        }
        $this->updatedAt = $now;

        return true;
    }

    /** The name a document in that language prints. */
    public function nameIn(string $language): string
    {
        return $this->getNames()[$language] ?? $this->name;
    }

    /** Whether the tax is from before taxes were named by language and has not been given its names yet. */
    public function awaitsLanguageNames(): bool
    {
        return null === $this->names;
    }

    /**
     * Names a tax from before taxes were named by language, once: what a company wrote since is never overwritten.
     *
     * @param array<array-key, mixed> $names
     *
     * @return bool whether it was given them
     */
    public function giveLanguageNames(array $names): bool
    {
        if (!$this->awaitsLanguageNames()) {
            return false;
        }
        $this->names = LanguageNames::of($names, self::NAME_MAX);

        return true;
    }

    /** @param array<array-key, mixed>|null $names null keeps them as they are */
    private function apply(string $name, ?array $names, ?string $rate, ?string $amount, ?string $threshold, bool $entersVatBase, bool $isDefault, bool $isActive, ?string $exemptionMention, int $sortOrder, int $currencyScale): void
    {
        $name = TypedText::trimmed($name);
        if ('' === $name) {
            throw new InvalidFiscalValue('name', 'A tax is named.', 'value_required');
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            throw new InvalidFiscalValue('name', \sprintf('A tax name has at most %d characters.', self::NAME_MAX), 'invalid_text', ['max' => self::NAME_MAX]);
        }
        $rate = $this->decimal('rate', $rate, TaxKind::FixedDocument !== $this->kind, self::RATE, 3, max: 100);
        $amount = $this->decimal('amount', $amount, TaxKind::FixedDocument === $this->kind, self::AMOUNT, $currencyScale);
        $threshold = $this->decimal('threshold', $threshold, TaxKind::WithholdingTotal === $this->kind, self::AMOUNT, $currencyScale);
        if ($entersVatBase && !$this->family->mayEnterVatBase()) {
            throw new InvalidFiscalValue('entersVatBase', \sprintf('Only a levy enters the VAT base, not a %s tax.', $this->family->value), 'invalid_value');
        }
        $exemptionMention = null === $exemptionMention || '' === TypedText::trimmed($exemptionMention) ? null : TypedText::trimmed($exemptionMention);
        if (null !== $exemptionMention && mb_strlen($exemptionMention) > self::MENTION_MAX) {
            throw new InvalidFiscalValue('exemptionMention', \sprintf('An exemption mention has at most %d characters.', self::MENTION_MAX), 'invalid_text', ['max' => self::MENTION_MAX]);
        }
        $refused = ListPosition::refusal($sortOrder, $this->sortOrder);
        if (null !== $refused) {
            throw new InvalidFiscalValue('sortOrder', $refused->message, $refused->reason, $refused->params);
        }
        $names = null === $names ? $this->names : LanguageNames::of($names, self::NAME_MAX);

        $this->name = $name;
        $this->names = $names;
        $this->rate = $rate;
        $this->amount = $amount;
        $this->threshold = $threshold;
        $this->entersVatBase = $entersVatBase;
        $this->isDefault = $isDefault;
        $this->isActive = $isActive;
        $this->exemptionMention = $exemptionMention;
        $this->sortOrder = $sortOrder;
    }

    /** What a value its shape refuses is refused for: not a number, below zero, or finer than the column's three decimals. */
    private static function malformed(string $field, string $value): InvalidFiscalValue
    {
        $refused = WrittenDecimal::refusal($value, 3, \sprintf('The %s is a non-negative decimal with at most three decimals.', $field));

        return new InvalidFiscalValue($field, $refused->message, $refused->reason, $refused->params);
    }

    /** The value written with its column's three decimals, as the database gives it back, or null when not applicable. */
    private function decimal(string $field, ?string $value, bool $required, string $shape, int $maxDecimals, ?int $max = null): ?string
    {
        $value = null === $value || '' === TypedText::trimmed($value) ? null : TypedText::trimmed($value);
        if (!$required) {
            if (null !== $value) {
                throw new InvalidFiscalValue($field, \sprintf('A %s tax has no %s.', $this->kind->value, $field), 'invalid_value');
            }

            return null;
        }
        if (null === $value) {
            throw new InvalidFiscalValue($field, \sprintf('A %s tax needs a %s.', $this->kind->value, $field), 'value_required');
        }
        // A value past the limit is said with the limit, whatever its digits, before what its shape refuses.
        if (null !== $max && 1 === preg_match(self::PLAIN_DECIMAL, $value) && is_numeric($value) && (new Number($value))->compare($max) > 0) {
            throw new InvalidFiscalValue($field, \sprintf('The %s is at most %d.', $field, $max), 'at_most', ['max' => $max]);
        }
        if (1 !== preg_match($shape, $value) || !is_numeric($value)) {
            throw self::malformed($field, $value);
        }
        $number = new Number($value);
        if (0 !== $number->round($maxDecimals, \RoundingMode::HalfAwayFromZero)->compare($number)) {
            throw new InvalidFiscalValue($field, \sprintf('The %s may carry at most %d decimals, the currency\'s.', $field, $maxDecimals), 'too_many_decimals', ['max' => $maxDecimals]);
        }

        return (string) $number->add(0, 3);
    }

    /** @return list<mixed> every revisable value, to tell whether a revision changed anything */
    private function state(): array
    {
        return [$this->name, $this->getNames(), $this->rate, $this->amount, $this->threshold, $this->entersVatBase, $this->isDefault, $this->isActive, $this->exemptionMention, $this->sortOrder];
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return array<string, string> */
    public function getNames(): array
    {
        $names = $this->names ?? [];
        ksort($names, \SORT_STRING);

        return $names;
    }

    public function getKind(): TaxKind
    {
        return $this->kind;
    }

    public function getFamily(): TaxFamily
    {
        return $this->family;
    }

    public function getRate(): ?string
    {
        return $this->rate;
    }

    public function getAmount(): ?string
    {
        return $this->amount;
    }

    public function getThreshold(): ?string
    {
        return $this->threshold;
    }

    public function entersVatBase(): bool
    {
        return $this->entersVatBase;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    /**
     * Whether a line naming no product, and stating no taxes, is charged this: the company's active default percentage
     * taxes, the VAT a counter sale would carry. One rule for invoices, quotes and delivery notes, and the taxes a new
     * product starts with.
     */
    public function isLineDefault(): bool
    {
        return $this->isActive && $this->isDefault && TaxKind::PercentageLine === $this->kind;
    }

    /**
     * Keeps the accounts this tax is posted to: null keeps that one as it is, an empty one takes it away. Any text the
     * company's chart writes, trimmed, at most 20 characters: no chart is assumed, so no shape is checked.
     *
     * @return bool whether either changed
     */
    public function keepAccounts(?string $sales, ?string $purchases, \DateTimeImmutable $now): bool
    {
        $before = [$this->salesAccount, $this->purchasesAccount];
        $this->salesAccount = self::account('salesAccount', $sales, $this->salesAccount);
        $this->purchasesAccount = self::account('purchasesAccount', $purchases, $this->purchasesAccount);
        if ($before === [$this->salesAccount, $this->purchasesAccount]) {
            return false;
        }
        $this->updatedAt = $now;

        return true;
    }

    public function getSalesAccount(): ?string
    {
        return $this->salesAccount;
    }

    public function getPurchasesAccount(): ?string
    {
        return $this->purchasesAccount;
    }

    private static function account(string $field, ?string $given, ?string $kept): ?string
    {
        if (null === $given) {
            return $kept;
        }
        $given = TypedText::trimmed($given);
        if (mb_strlen($given) > self::ACCOUNT_MAX) {
            throw new InvalidFiscalValue($field, \sprintf('An account has at most %d characters.', self::ACCOUNT_MAX), 'invalid_text', ['max' => self::ACCOUNT_MAX]);
        }

        return '' === $given ? null : $given;
    }

    public function getExemptionMention(): ?string
    {
        return $this->exemptionMention;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
