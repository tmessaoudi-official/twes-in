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
use ApiPlatform\Metadata\Post;
use App\Licensing\Domain\ValueObject\Access;
use App\Tenancy\Application\Company\CompanySummary;
use App\Tenancy\Infrastructure\ApiPlatform\State\Processor\SwitchCompanyProcessor;
use App\Tenancy\Infrastructure\ApiPlatform\State\Provider\WorkingCompanyProvider;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The companies the signed-in user may work in, and the one they are working in now. Switching is a write
 * because it changes the session, which decides what every later request may read.
 */
#[ApiResource(
    shortName: 'WorkingCompany',
    operations: [
        new GetCollection(
            uriTemplate: '/me/companies',
            provider: WorkingCompanyProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
        new Post(
            uriTemplate: '/me/company',
            processor: SwitchCompanyProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => ['switch']],
        ),
    ],
)]
final class WorkingCompanyResource
{
    public const string READ = 'working_company:read';
    public const string WRITE = 'working_company:write';

    #[Assert\NotBlank(groups: ['switch'])]
    #[Assert\Uuid(groups: ['switch'])]
    #[Groups([self::READ, self::WRITE])]
    public string $companyId = '';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $name = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $status = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $role = null;

    /** Whether every sign-in opens this company (« Entreprise à l’ouverture »). */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $pinned = false;

    /** The id of the company's stored logo, which changes with the logo. Absent without one. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $logoVersion = null;

    /** Until when the company lets support read it, for a company the operator reads only that way; absent otherwise. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $supportAccessUntil = null;

    /** What its owner said is wrong, for a company the operator reads only through support access; absent otherwise. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $supportAccessReason = null;

    /** What its subscription lets its members do; a closed company, whose subscription is judged no more, has `full`. */
    #[ApiProperty(writable: false, required: true, schema: ['type' => 'string', 'enum' => ['full', 'read_only', 'locked']])]
    #[Groups([self::READ])]
    public string $access = 'full';

    public static function of(CompanySummary $summary, Access $access): self
    {
        $resource = new self();
        $resource->companyId = $summary->companyId;
        $resource->name = $summary->name;
        $resource->status = $summary->status;
        $resource->role = $summary->role;
        $resource->pinned = $summary->pinned;
        $resource->logoVersion = $summary->logoVersion;
        $resource->supportAccessUntil = $summary->supportAccessUntil?->format(\DateTimeInterface::ATOM);
        $resource->supportAccessReason = $summary->supportAccessReason;
        $resource->access = $access->value;

        return $resource;
    }
}
