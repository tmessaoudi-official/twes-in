<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use Symfony\Component\Validator\Constraints\Uuid;

/**
 * The id of a record where naming one is optional: null names none, and anything else is a UUID as RFC 9562 writes it.
 * An entry of a list of ids names one always, so there it is `nullable: false`. Symfony's own `Uuid` lets an empty string through for `NotBlank` to refuse, which an
 * optional field never carries, so the processor was left to read it as an id.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Identifier extends Uuid
{
    /**
     * @param list<string>|null         $groups
     * @param array<string, mixed>|null $payload
     */
    public function __construct(?array $groups = null, ?array $payload = null, public readonly bool $nullable = true)
    {
        parent::__construct(groups: $groups, payload: $payload);
    }
}
