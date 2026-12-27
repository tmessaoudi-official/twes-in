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
use ApiPlatform\Metadata\Put;
use App\Shared\Infrastructure\ApiPlatform\Payload\RecordVersion;
use App\Shared\Infrastructure\Intl\GroupedPhones;
use App\Shared\Infrastructure\Validation\ContactRule;
use App\Tenancy\Application\Establishment\EstablishmentDetails;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Infrastructure\ApiPlatform\State\Processor\CreateEstablishmentProcessor;
use App\Tenancy\Infrastructure\ApiPlatform\State\Processor\ReviseEstablishmentProcessor;
use App\Tenancy\Infrastructure\ApiPlatform\State\Provider\EstablishmentCollectionProvider;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A company's establishments. Read with company.read, added, switched off and revised with company.settings; every row carries the
 * shape its company's fiscal preset gives a code, so a form can check it before sending.
 */
#[ApiResource(
    shortName: 'Establishment',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/establishments',
            provider: EstablishmentCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/establishments',
            processor: CreateEstablishmentProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
        new Put(
            uriTemplate: '/companies/{companyId}/establishments/{establishmentId}',
            processor: ReviseEstablishmentProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
            validationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
        ),
    ],
)]
final class EstablishmentResource
{
    public const string READ = 'establishment:read';
    public const string WRITE = 'establishment:write';

    /** Deleting an establishment, apart from changing the company's settings as every family keeps its removing apart. */
    public const string REMOVE_PERMISSION = 'company.remove';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Regex(pattern: Establishment::CODE, groups: [self::WRITE], payload: ['reason' => 'invalid_establishment_code'])]
    #[Groups([self::READ, self::WRITE])]
    public string $code = '';

    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Length(max: 120, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 120]])]
    #[Groups([self::READ, self::WRITE])]
    public string $name = '';

    #[Assert\Length(max: 200, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 200]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $addressLine1 = null;

    #[Assert\Length(max: 200, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 200]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $addressLine2 = null;

    #[Assert\Length(max: 20, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 20]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $postalCode = null;

    #[Assert\Length(max: 120, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 120]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $city = null;

    #[Assert\Length(max: 40, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 40]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $phone = null;

    #[ContactRule(ContactRule::EMAIL, groups: [self::WRITE], onceChanged: true)]
    #[Assert\Length(max: 254, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => 254]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $email = null;

    /** Setting it hands the role over from the current default; a default is never simply unset. */
    #[Groups([self::READ, self::WRITE])]
    public bool $isDefault = false;

    /** Off, it is in no choice any more, and what names it goes on with it. The default one is always in use. */
    #[Groups([self::READ, self::WRITE])]
    public bool $isActive = true;

    /** A regular expression, without delimiters, a code matches whole. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $codePattern = '';

    /** Whether numbered documents carry the code, which then no longer changes. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $codeLocked = false;

    /**
     * The contact fields today's rules refuse, kept from before a rule, and `phone_outside_ranges` for a phone the platform
     * keeps outside its country's ranges: « À vérifier » on the establishment until changed.
     *
     * @var list<'email'|'phone'|'phone_outside_ranges'>
     */
    #[ApiProperty(writable: false, required: true)]
    #[Groups([self::READ])]
    public array $contactsToCheck = [];

    /** The version read; a revision sends back the one it was opened at, and one saved since answers 409. */
    #[Assert\NotNull(groups: [RecordVersion::REVISE], payload: ['reason' => 'value_required'])]
    #[Assert\Positive(groups: [RecordVersion::REVISE])]
    #[Groups([self::READ, RecordVersion::REVISE])]
    public ?int $version = null;

    /** @param list<'email'|'phone'|'phone_outside_ranges'> $contactsToCheck */
    public static function of(Establishment $establishment, string $codePattern, bool $codeLocked, array $contactsToCheck): self
    {
        $resource = new self();
        $resource->id = $establishment->getId()->toRfc4122();
        $resource->version = $establishment->getVersion();
        $resource->code = $establishment->getCode();
        $resource->name = $establishment->getName();
        $resource->addressLine1 = $establishment->getAddressLine1();
        $resource->addressLine2 = $establishment->getAddressLine2();
        $resource->postalCode = $establishment->getPostalCode();
        $resource->city = $establishment->getCity();
        $resource->phone = GroupedPhones::of($establishment->getPhone());
        $resource->email = $establishment->getEmail();
        $resource->isDefault = $establishment->isDefault();
        $resource->isActive = $establishment->isActive();
        $resource->codePattern = $codePattern;
        $resource->codeLocked = $codeLocked;
        $resource->contactsToCheck = $contactsToCheck;

        return $resource;
    }

    public function details(): EstablishmentDetails
    {
        return new EstablishmentDetails($this->code, $this->name, $this->addressLine1, $this->addressLine2, $this->postalCode, $this->city, $this->phone, $this->email, $this->isDefault, $this->isActive);
    }
}
