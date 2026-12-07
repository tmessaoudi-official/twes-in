<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Provider\DeliveryNoteNextNumberProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The number a draft would carry if it were validated now, which the question before validating says. Nothing is
 * taken: 409 when the note is no longer a draft or its establishment cannot number it today.
 */
#[ApiResource(
    shortName: 'DeliveryNoteNextNumber',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/delivery-notes/{deliveryNoteId}/next-number',
            provider: DeliveryNoteNextNumberProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
    ],
)]
final class DeliveryNoteNextNumberResource
{
    public const string READ = 'delivery_note_next_number:read';

    #[ApiProperty(identifier: false, required: true)]
    #[Groups([self::READ])]
    public string $number = '';
}
