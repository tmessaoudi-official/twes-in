<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Uuid;
use Symfony\Component\Validator\Constraints\UuidValidator;

/** Symfony's own check of a UUID, the empty string, and an entry of a list that is no id, refused as too short instead of skipped. */
final class IdentifierValidator extends UuidValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if ($constraint instanceof Identifier && ('' === $value || null === $value && !$constraint->nullable)) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ value }}', $this->formatValue($value))
                ->setCode(Uuid::TOO_SHORT_ERROR)
                ->addViolation();

            return;
        }

        parent::validate($value, $constraint);
    }
}
