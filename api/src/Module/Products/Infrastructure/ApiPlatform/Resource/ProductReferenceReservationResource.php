<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\Module\Products\Infrastructure\ApiPlatform\State\Processor\ReserveProductReferenceProcessor;
use App\Shared\Infrastructure\Submissions\Submissions;
use App\Shared\Infrastructure\Validation\Identifier;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The reference a new product's form takes when it opens, where the company asks for it
 * (article.reference_reserved_on_open), so the reference shown is the one kept. Sent again with the number it gave
 * when the category changes, it writes that number the category's way without taking another, unless a product holds
 * it meanwhile. For whoever may add a product.
 */
#[ApiResource(
    shortName: 'ProductReferenceReservation',
    operations: [
        new Post(
            uriTemplate: '/companies/{companyId}/product-reference-reservations',
            defaults: [Submissions::ROUTE_DEFAULT => true],
            processor: ReserveProductReferenceProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
    ],
)]
final class ProductReferenceReservationResource
{
    public const string READ = 'product_reference_reservation:read';
    public const string WRITE = 'product_reference_reservation:write';

    /** The category the product is filed in, whose own format wins over the company's. */
    #[Identifier(groups: [self::WRITE])]
    #[Groups([self::WRITE])]
    public ?string $categoryId = null;

    /** The number this form reserved already, to write again in another category; none for a first reservation. */
    #[Assert\Positive(groups: [self::WRITE])]
    #[ApiProperty(required: true)]
    #[Groups([self::READ, self::WRITE])]
    public ?int $number = null;

    #[ApiProperty(identifier: false, required: true)]
    #[Groups([self::READ])]
    public string $reference = '';
}
