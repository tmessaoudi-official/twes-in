<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Put;
use App\Shared\Infrastructure\ApiPlatform\Payload\RecordVersion;
use App\Tenancy\Application\Numbering\NumberingChanges;
use App\Tenancy\Domain\Model\NumberingSeries;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use App\Tenancy\Domain\ValueObject\ResetPeriod;
use App\Tenancy\Infrastructure\ApiPlatform\State\Processor\ReviseNumberingSeriesProcessor;
use App\Tenancy\Infrastructure\ApiPlatform\State\Provider\NumberingSeriesCollectionProvider;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * How each establishment of a company numbers each document type. Read with company.read, revised with
 * company.settings; every row carries the number the next document would get today, in the company's time zone.
 */
#[ApiResource(
    shortName: 'NumberingSeries',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/numbering-series',
            provider: NumberingSeriesCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
        new Put(
            uriTemplate: '/companies/{companyId}/numbering-series/{seriesId}',
            processor: ReviseNumberingSeriesProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
            validationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
        ),
    ],
)]
final class NumberingSeriesResource
{
    public const string READ = 'numbering_series:read';
    public const string WRITE = 'numbering_series:write';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $establishmentId = '';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $establishmentCode = '';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $documentType = '';

    /** Text around {YYYY}, {YY}, {MM}, {EST} and exactly one {SEQ} or {SEQ:n}. */
    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Length(max: NumberFormat::MAX_LENGTH, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => NumberFormat::MAX_LENGTH]])]
    #[Groups([self::READ, self::WRITE])]
    public string $format = '';

    /** Where the sequence stands today: at one again once a later period began, as the next document would be numbered. The domain holds its maximum, once it changes. */
    #[ApiProperty(schema: ['type' => 'integer', 'minimum' => 1, 'maximum' => NumberingSeries::NEXT_NUMBER_MAX])]
    #[Assert\Positive(groups: [self::WRITE], payload: ['reason' => 'sequence_from', 'params' => ['next' => 1]])]
    #[Groups([self::READ, self::WRITE])]
    public int $nextNumber = 1;

    #[ApiProperty(schema: ['type' => 'string', 'enum' => ['yearly', 'monthly', 'never']])]
    #[Assert\Choice(choices: ['yearly', 'monthly', 'never'], groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Groups([self::READ, self::WRITE])]
    public string $resetPeriod = 'yearly';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $isDefault = false;

    /** Whether documents carry numbers from this series; where it resumes then no longer changes. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $numbered = false;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $preview = '';

    /**
     * Where the sequence would stand today under each way of starting again, so an editor choosing another one says the
     * number it leads to.
     *
     * @var array<string, int>
     */
    #[ApiProperty(writable: false, schema: ['type' => 'object', 'required' => ['yearly', 'monthly', 'never'], 'properties' => ['yearly' => ['type' => 'integer'], 'monthly' => ['type' => 'integer'], 'never' => ['type' => 'integer']]])]
    #[Groups([self::READ])]
    public array $nextByResetPeriod = [];

    /** The version read; a revision sends back the one it was opened at, and one saved since answers 409. */
    #[Assert\NotNull(groups: [RecordVersion::REVISE], payload: ['reason' => 'value_required'])]
    #[Assert\Positive(groups: [RecordVersion::REVISE])]
    #[Groups([self::READ, RecordVersion::REVISE])]
    public ?int $version = null;

    public static function of(NumberingSeries $series, \DateTimeImmutable $today): self
    {
        $resource = new self();
        $resource->id = $series->getId()->toRfc4122();
        $resource->version = $series->getVersion();
        $resource->establishmentId = $series->getEstablishment()->getId()->toRfc4122();
        $resource->establishmentCode = $series->getEstablishment()->getCode();
        $resource->documentType = $series->getDocumentType();
        $resource->format = $series->getFormat();
        $resource->nextNumber = $series->nextOn($today);
        $resource->resetPeriod = $series->getResetPeriod()->value;
        $resource->isDefault = $series->isDefault();
        $resource->numbered = $series->isNumbered();
        $resource->preview = $series->preview($today);
        foreach (ResetPeriod::cases() as $period) {
            $resource->nextByResetPeriod[$period->value] = $series->nextOn($today, $period);
        }

        return $resource;
    }

    public function changes(): NumberingChanges
    {
        return new NumberingChanges($this->format, $this->nextNumber, $this->resetPeriod);
    }
}
