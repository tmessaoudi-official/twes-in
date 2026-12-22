<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use App\Shared\Domain\Service\WrittenDay;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\DateValidator;

/** Symfony's own check of a day, and the texts it lets through that `WrittenDay` reads no day in: the empty one, a day before the calendar starts. */
final class DayValidator extends DateValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if ($constraint instanceof Day && \is_string($value) && null === WrittenDay::parsed($value)) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ value }}', $this->formatValue($value))
                ->setCode(Date::INVALID_DATE_ERROR)
                ->addViolation();

            return;
        }

        parent::validate($value, $constraint);
    }
}
