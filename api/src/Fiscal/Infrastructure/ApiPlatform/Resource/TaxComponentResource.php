<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Fiscal\Application\Preset\PresetInvoiceFields;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Fiscal\Infrastructure\ApiPlatform\State\Processor\CreateTaxComponentProcessor;
use App\Fiscal\Infrastructure\ApiPlatform\State\Processor\ReviseTaxComponentProcessor;
use App\Fiscal\Infrastructure\ApiPlatform\State\Provider\TaxComponentCollectionProvider;
use App\Shared\Application\ListLimits;
use App\Shared\Domain\Service\ListPosition;
use App\Shared\Infrastructure\ApiPlatform\Payload\RecordVersion;
use App\Shared\Infrastructure\Validation\ListLimit;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A company's own tax components (docs/SPEC.md § 3 Fiscal presets). The code and the family are chosen once, at
 * creation; everything else is revised with a PUT. The shape is checked here, the fiscal rules by the entity.
 */
#[ApiResource(
    shortName: 'TaxComponent',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/tax-components',
            provider: TaxComponentCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: self::NORMALIZATION,
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/tax-components',
            processor: CreateTaxComponentProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::CREATE, self::WRITE]],
            validationContext: ['groups' => [self::CREATE, self::WRITE]],
        ),
        new Put(
            uriTemplate: '/companies/{companyId}/tax-components/{componentId}',
            processor: ReviseTaxComponentProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::WRITE, self::REVISE, RecordVersion::REVISE]],
            validationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
        ),
    ],
)]
final class TaxComponentResource
{
    public const string READ = 'tax_component:read';
    public const string WRITE = 'tax_component:write';
    public const string CREATE = 'tax_component:create';
    public const string REVISE = 'tax_component:revise';

    /** A PHP array without entries serializes as `[]`; the names are a JSON object even when there are none. */
    private const array NORMALIZATION = [
        'groups' => [self::READ],
        AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true,
        AbstractNormalizer::CALLBACKS => ['names' => [self::class, 'asObject']],
    ];

    // Not an API Platform identifier: every route is an explicit uriTemplate, and an identifier would publish an
    // item route no provider answers.
    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    #[Assert\NotBlank(groups: [self::CREATE])]
    #[Assert\Regex(pattern: TaxComponent::CODE, groups: [self::CREATE], payload: ['reason' => 'invalid_tax_code'])]
    #[Groups([self::READ, self::CREATE])]
    public string $code = '';

    #[Assert\NotBlank(groups: [self::WRITE])]
    #[Assert\Length(max: 120, groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public string $name = '';

    /**
     * The name in other languages documents print in, by language; a document in a language it lacks prints the name.
     * A revision leaving it out keeps them.
     *
     * @var array<array-key, mixed>|null
     */
    #[ApiProperty(schema: ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'string', 'maxLength' => 120]])]
    #[Groups([self::READ, self::WRITE])]
    #[ListLimit(ListLimits::RECORD_NAMES, groups: [self::WRITE])]
    public ?array $names = null;

    #[ApiProperty(writable: false, schema: ['type' => 'string', 'enum' => [TaxKind::PercentageLine->value, TaxKind::FixedDocument->value, TaxKind::WithholdingTotal->value]])]
    #[Groups([self::READ])]
    public ?string $kind = null;

    #[Assert\NotBlank(groups: [self::CREATE])]
    #[Assert\Choice(callback: [self::class, 'families'], groups: [self::CREATE])]
    #[ApiProperty(schema: ['type' => 'string', 'enum' => ['vat', 'levy', 'stamp', 'withholding']])]
    #[Groups([self::READ, self::CREATE])]
    public string $family = '';

    /** A percentage, "19" or "5.5", for the percentage and withholding kinds. */
    #[Groups([self::READ, self::WRITE])]
    public ?string $rate = null;

    /** In the company's currency, for a fixed charge. */
    #[Groups([self::READ, self::WRITE])]
    public ?string $amount = null;

    /** In the company's currency, for a withholding: it applies from this total on. */
    #[Groups([self::READ, self::WRITE])]
    public ?string $threshold = null;

    #[Groups([self::READ, self::WRITE])]
    public bool $entersVatBase = false;

    #[Groups([self::READ, self::WRITE])]
    public bool $isDefault = false;

    /** An inactive tax stays on the documents that carry it and is no longer offered for new ones. */
    #[Groups([self::READ, self::REVISE])]
    public bool $isActive = true;

    /** The provision exempting a sale, as the company words it; printed only where `exemptionMentionPrinted` says so. */
    #[Assert\Length(max: 500, groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $exemptionMention = null;

    /** Whether an invoice carrying this tax at 0 % prints its exemption mention: on a VAT, where the country's law asks for it. */
    #[Groups([self::READ])]
    public bool $exemptionMentionPrinted = false;

    /** The domain holds it, once it changes, so a position kept from before the range never refuses another change. */
    #[ApiProperty(schema: ['type' => 'integer', 'minimum' => 0, 'maximum' => ListPosition::MAX])]
    #[Groups([self::READ, self::WRITE])]
    public int $sortOrder = 0;

    /** The account this tax is posted to on a sale, as the company's chart writes it; a revision naming none keeps it, an empty one takes it away. */
    #[Assert\Length(max: 20, groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $salesAccount = null;

    /** The account this tax is posted to on a purchase; kept and taken away as the sales account is. */
    #[Assert\Length(max: 20, groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $purchasesAccount = null;

    /** @return list<string> */
    public static function families(): array
    {
        return \array_map(static fn (TaxFamily $family) => $family->value, TaxFamily::cases());
    }

    /** The version read; a revision sends back the one it was opened at, and one saved since answers 409. */
    #[Assert\NotNull(groups: [RecordVersion::REVISE], payload: ['reason' => 'value_required'])]
    #[Assert\Positive(groups: [RecordVersion::REVISE])]
    #[Groups([self::READ, RecordVersion::REVISE])]
    public ?int $version = null;

    public static function of(TaxComponent $component, PresetInvoiceFields $printed): self
    {
        $resource = new self();
        $resource->id = $component->getId()->toRfc4122();
        $resource->version = $component->getVersion();
        $resource->code = $component->getCode();
        $resource->name = $component->getName();
        $resource->names = $component->getNames();
        $resource->kind = $component->getKind()->value;
        $resource->family = $component->getFamily()->value;
        $resource->rate = $component->getRate();
        $resource->amount = $component->getAmount();
        $resource->threshold = $component->getThreshold();
        $resource->entersVatBase = $component->entersVatBase();
        $resource->isDefault = $component->isDefault();
        $resource->isActive = $component->isActive();
        $resource->exemptionMention = $component->getExemptionMention();
        $resource->exemptionMentionPrinted = $printed->exemptionMentions && TaxFamily::Vat === $component->getFamily();
        $resource->sortOrder = $component->getSortOrder();
        $resource->salesAccount = $component->getSalesAccount();
        $resource->purchasesAccount = $component->getPurchasesAccount();

        return $resource;
    }

    /**
     * @param array<array-key, mixed>|null $values
     *
     * @return \ArrayObject<array-key, mixed>
     */
    public static function asObject(?array $values): \ArrayObject
    {
        return new \ArrayObject($values ?? []);
    }
}
