<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter;
use App\Settings\Application\ResolvedSetting;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Infrastructure\ApiPlatform\Output\SettingLevelValue;
use App\Settings\Infrastructure\ApiPlatform\State\Processor\ChangePlatformSettingProcessor;
use App\Settings\Infrastructure\ApiPlatform\State\Processor\ChangeSettingProcessor;
use App\Settings\Infrastructure\ApiPlatform\State\Processor\ResetPlatformSettingProcessor;
use App\Settings\Infrastructure\ApiPlatform\State\Processor\ResetSettingProcessor;
use App\Settings\Infrastructure\ApiPlatform\State\Provider\PlatformSettingCollectionProvider;
use App\Settings\Infrastructure\ApiPlatform\State\Provider\SettingCollectionProvider;
use App\Shared\Infrastructure\ApiPlatform\Payload\DeleteVersion;
use App\Shared\Infrastructure\Intl\GroupedPhones;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The settings of a company as the caller sees them: each definition with the value in force, where it comes
 * from, what each level holds and where the caller may change it. One endpoint reads a chain; a PUT stores a
 * value at one level, a DELETE forgets it there (docs/SPEC.md § 3 Settings).
 */
#[ApiResource(
    shortName: 'Setting',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/settings',
            provider: SettingCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: self::NORMALIZATION,
            openapi: new OpenApiOperation(parameters: [
                new Parameter('chain', 'query', 'One chain; every chain when absent', false, schema: ['type' => 'string', 'enum' => self::CHAINS]),
                new Parameter('customerId', 'query', 'Read the chain as this customer sees it, its group included', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('customerGroupId', 'query', 'Read the chain as this customer group sees it', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('productId', 'query', 'Read the chain as this product sees it, its category included', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('productCategoryId', 'query', 'Read the chain as this product category sees it', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('establishmentId', 'query', 'Read the chain as this establishment sees it', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('roleId', 'query', 'Read the chain as this role sees it, with company.settings', false, schema: ['type' => 'string', 'format' => 'uuid']),
            ]),
        ),
        new Put(
            uriTemplate: '/companies/{companyId}/settings/{key}',
            requirements: ['key' => self::KEY],
            processor: ChangeSettingProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
        new Delete(
            uriTemplate: '/companies/{companyId}/settings/{key}',
            requirements: ['key' => self::KEY],
            processor: ResetSettingProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            openapi: new OpenApiOperation(parameters: [
                new Parameter('level', 'query', 'The level to forget the value at', true, schema: ['type' => 'string']),
                new Parameter('roleId', 'query', 'The role, at the role level', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('customerId', 'query', 'The customer, at the customer level', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('customerGroupId', 'query', 'The customer group, at the customer group level', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('productId', 'query', 'The product, at the product level', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('productCategoryId', 'query', 'The product category, at the product category level', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('establishmentId', 'query', 'The establishment, at the establishment level', false, schema: ['type' => 'string', 'format' => 'uuid']),
            ]),
        ),
        // The platform chain, which belongs to the platform's operators (docs/SPEC.md § 3 Settings).
        new GetCollection(
            uriTemplate: '/platform/settings',
            name: 'platform_settings',
            provider: PlatformSettingCollectionProvider::class,
            security: 'is_granted("platform.settings")',
            normalizationContext: self::NORMALIZATION,
        ),
        new Put(
            uriTemplate: '/platform/settings/{key}',
            name: 'platform_setting_change',
            requirements: ['key' => self::KEY],
            processor: ChangePlatformSettingProcessor::class,
            security: 'is_granted("platform.settings")',
            read: false,
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::PLATFORM_WRITE]],
        ),
        new Delete(
            uriTemplate: '/platform/settings/{key}',
            name: 'platform_setting_reset',
            requirements: ['key' => self::KEY],
            processor: ResetPlatformSettingProcessor::class,
            security: 'is_granted("platform.settings")',
            read: false,
            parameters: [
                'version' => new QueryParameter(schema: DeleteVersion::SCHEMA, required: true, description: 'The version the value was read at; one set or forgotten since answers 409.', constraints: []),
            ],
        ),
    ],
)]
final class SettingResource
{
    public const string READ = 'setting:read';
    public const string WRITE = 'setting:write';
    /** A platform value names no level: the platform is the only one there is. */
    public const string PLATFORM_WRITE = 'setting:platform_write';
    /** `SettingChain::ofCompanies()`, spelled out: an attribute calls no method, and `OpenApiTest` holds the two equal. */
    public const array CHAINS = [SettingChain::Parties->value, SettingChain::Articles->value, SettingChain::Presentation->value, SettingChain::Venue->value];
    private const array NORMALIZATION = [
        'groups' => [self::READ],
        AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true,
        AbstractNormalizer::CALLBACKS => ['versions' => [self::class, 'asObject']],
    ];
    public const string KEY = '[a-z][a-z0-9_.-]*';
    /** A setting's value is any JSON value its type allows; the contract says so rather than "string". */
    public const array ANY_VALUE = ['anyOf' => [['type' => 'string'], ['type' => 'number'], ['type' => 'boolean'], ['type' => 'array'], ['type' => 'object', 'additionalProperties' => true], ['type' => 'null']]];

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public string $key = '';

    #[Groups([self::READ])]
    public string $chain = '';

    #[Groups([self::READ])]
    public string $type = '';

    #[Groups([self::READ])]
    public string $labelKey = '';

    #[Groups([self::READ])]
    public string $module = '';

    #[ApiProperty(schema: self::ANY_VALUE)]
    #[Groups([self::READ])]
    public mixed $default = null;

    /** The value in force when read; the value to store when written. */
    #[ApiProperty(schema: self::ANY_VALUE)]
    #[Groups([self::READ, self::WRITE])]
    public mixed $value = null;

    /** The level the value in force comes from; null while the declared default is in force. */
    #[Groups([self::READ])]
    public ?string $source = null;

    /** @var list<SettingLevelValue> what each level of the caller's chain holds, most general first */
    #[ApiProperty(schema: ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['level', 'value'], 'properties' => ['level' => ['type' => 'string'], 'value' => self::ANY_VALUE]]])]
    #[Groups([self::READ])]
    public array $levels = [];

    /**
     * @var array<string, int> the version of each row stored along the caller's chain, by level, a value no longer
     *                         applying included; a level absent holds no row, which a save names as version 0
     */
    #[ApiProperty(schema: ['type' => 'object', 'additionalProperties' => ['type' => 'integer']])]
    #[Groups([self::READ])]
    public array $versions = [];

    /** @var list<string> */
    #[Groups([self::READ])]
    public array $overridableLevels = [];

    /** @var list<string> the levels the caller may change */
    #[Groups([self::READ])]
    public array $writableLevels = [];

    /** @var list<string> */
    #[Groups([self::READ])]
    public array $choices = [];

    #[Groups([self::READ])]
    public int|string|null $min = null;

    #[Groups([self::READ])]
    public int|string|null $max = null;

    #[Groups([self::READ])]
    public ?int $maxLength = null;

    /** A regular expression a text value must match, in PHP's delimited form. */
    #[Groups([self::READ])]
    public ?string $pattern = null;

    /** The reason a value outside the pattern is refused with: a screen says the same sentence before it saves. */
    #[Groups([self::READ])]
    public ?string $patternReason = null;

    #[Assert\NotBlank(groups: [self::WRITE])]
    #[Groups([self::WRITE])]
    public string $level = '';

    /** At the role level, the role whose default this is. */
    #[Groups([self::WRITE])]
    public ?string $roleId = null;

    /** At the customer level, the customer whose own value this is. */
    #[Groups([self::WRITE])]
    public ?string $customerId = null;

    /** At the customer group level, the group whose default this is. */
    #[Groups([self::WRITE])]
    public ?string $customerGroupId = null;

    /** At the product level, the product whose own value this is. */
    #[Groups([self::WRITE])]
    public ?string $productId = null;

    /** At the product category level, the category whose default this is. */
    #[Groups([self::WRITE])]
    public ?string $productCategoryId = null;

    /** At the establishment level, the establishment whose own value this is. */
    #[Groups([self::WRITE])]
    public ?string $establishmentId = null;

    /** @param list<string> $writableLevels */
    public static function of(ResolvedSetting $setting, array $writableLevels): self
    {
        $definition = $setting->definition;
        $resource = new self();
        $resource->key = $setting->key;
        $resource->chain = $definition->chain->value;
        $resource->type = $definition->type->value;
        $resource->labelKey = $definition->labelKey;
        $resource->module = $definition->module;
        $resource->default = $setting->default;
        // A phone kept as E.164 is answered grouped, as its country writes it; sent back so, it names the same number.
        $shown = static fn (mixed $value): mixed => $definition->phone && \is_string($value) ? GroupedPhones::of($value) : $value;
        $resource->value = $shown($setting->value);
        $resource->source = $setting->source?->value;
        foreach ($setting->explicit as $level => $value) {
            $resource->levels[] = new SettingLevelValue($level, $shown($value));
        }
        $resource->versions = $setting->versions;
        foreach ($definition->chain->levels() as $level) {
            if ($definition->allows($level)) {
                $resource->overridableLevels[] = $level->value;
            }
        }
        $resource->writableLevels = $writableLevels;
        $resource->choices = $definition->choices;
        $resource->min = $definition->min;
        $resource->max = $definition->max;
        $resource->maxLength = $definition->maxLength;
        $resource->pattern = $definition->pattern;
        $resource->patternReason = $definition->patternReason;

        return $resource;
    }

    /**
     * An object even when empty, never a JSON list (`preserve_empty_objects`).
     *
     * @param array<string, int> $values
     *
     * @return \ArrayObject<string, int>
     */
    public static function asObject(array $values): \ArrayObject
    {
        return new \ArrayObject($values);
    }
}
