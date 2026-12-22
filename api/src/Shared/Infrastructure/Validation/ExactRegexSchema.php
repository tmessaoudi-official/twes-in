<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Symfony\Validator\Metadata\Property\Restriction\PropertySchemaRestrictionMetadataInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * What the API document says of a pattern held to its very end (`/…$/D`): Symfony answers no pattern for one carrying a
 * flag, so the contract would stop saying the shape. `D` is what `$` means there already, and `u` reads characters as a
 * browser does; a pattern with any other flag stays out of the contract, which cannot say it.
 */
final class ExactRegexSchema implements PropertySchemaRestrictionMetadataInterface
{
    /** @return array<string, string> */
    public function create(Constraint $constraint, ApiProperty $propertyMetadata): array
    {
        if (!$constraint instanceof Regex || null === $constraint->pattern || 1 !== preg_match('/^(.+?)[uD]+$/sD', $constraint->pattern, $parts)) {
            return [];
        }
        $published = new Regex($parts[1])->getHtmlPattern();

        return null === $published ? [] : ['pattern' => '^('.$published.')$'];
    }

    public function supports(Constraint $constraint, ApiProperty $propertyMetadata): bool
    {
        return $constraint instanceof Regex;
    }
}
