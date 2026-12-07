<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Module\Quotes\Infrastructure\ApiPlatform\State\Provider\QuoteNextNumberProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The number a draft would carry if it were sent now, which the question before sending says. Nothing is taken: 409
 * when the quote is no longer a draft or its establishment cannot number it today.
 */
#[ApiResource(
    shortName: 'QuoteNextNumber',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/quotes/{quoteId}/next-number',
            provider: QuoteNextNumberProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
    ],
)]
final class QuoteNextNumberResource
{
    public const string READ = 'quote_next_number:read';

    #[ApiProperty(identifier: false, required: true)]
    #[Groups([self::READ])]
    public string $number = '';
}
