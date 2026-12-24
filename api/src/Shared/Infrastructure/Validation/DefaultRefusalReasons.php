<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Composite;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Country;
use Symfony\Component\Validator\Constraints\Currency;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\DateTime;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Timezone;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Constraints\Uuid;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Loader\LoaderInterface;

/**
 * Gives a constraint written with no reason of its own the one its kind says, so a form places what is wrong under the
 * field (« Cette case doit être remplie. ») rather than « Valeur refusée. ». A loader handed to the validator's builder
 * after the attribute loader, so it reads what the attributes declared, and the metadata cache keeps what it wrote. A
 * reason written on the constraint always wins; a kind with no reason true of every use (a pattern) is given none.
 */
final class DefaultRefusalReasons implements LoaderInterface
{
    public function loadClassMetadata(ClassMetadata $metadata): bool
    {
        if (!str_starts_with($metadata->getClassName(), 'App\\')) {
            return false;
        }
        $given = self::give($metadata->getConstraints());
        foreach ($metadata->getConstrainedProperties() as $property) {
            foreach ($metadata->getPropertyMetadata($property) as $member) {
                $given = self::give($member->getConstraints()) || $given;
            }
        }

        return $given;
    }

    /**
     * @param array<Constraint> $constraints
     * @param string|null       $otherwise   the reason of a constraint whose kind has none
     */
    public static function give(array $constraints, ?string $otherwise = null): bool
    {
        $given = false;
        foreach ($constraints as $constraint) {
            if ($constraint instanceof Composite) {
                $given = self::give($constraint->getNestedConstraints(), $otherwise) || $given;
                continue;
            }
            $payload = $constraint->payload;
            if (null !== $payload && !\is_array($payload) || \is_array($payload) && isset($payload['reason'])) {
                continue;
            }
            $reason = self::reasonOf($constraint) ?? (null === $otherwise ? null : ['reason' => $otherwise]);
            if (null === $reason) {
                continue;
            }
            $constraint->payload = [...$payload ?? [], ...$reason];
            $given = true;
        }

        return $given;
    }

    /** @return array{reason: string, params?: array<string, int>}|null */
    private static function reasonOf(Constraint $constraint): ?array
    {
        return match (true) {
            $constraint instanceof NotBlank, $constraint instanceof NotNull => ['reason' => 'value_required'],
            $constraint instanceof Length => self::bounded($constraint->min, $constraint->max, 'text_length', null, 'invalid_text'),
            $constraint instanceof Count => self::bounded($constraint->min, $constraint->max, 'count_between', 'at_least', 'at_most'),
            $constraint instanceof Range => self::bounded($constraint->min, $constraint->max, 'whole_number_between', 'at_least', 'at_most'),
            $constraint instanceof Positive => ['reason' => 'above_zero'],
            $constraint instanceof PositiveOrZero => ['reason' => 'not_negative'],
            $constraint instanceof Choice, $constraint instanceof DocumentLanguage => ['reason' => 'unknown_choice'],
            $constraint instanceof Date => ['reason' => 'not_a_date'],
            $constraint instanceof Country => ['reason' => 'invalid_country'],
            $constraint instanceof Currency => ['reason' => 'unknown_currency'],
            $constraint instanceof Type, $constraint instanceof Uuid,
            $constraint instanceof Timezone, $constraint instanceof DateTime => ['reason' => 'invalid_value'],
            default => null,
        };
    }

    /**
     * A bound that is not a whole number (a date, a decimal string, a property path) is said by no text here.
     *
     * @return array{reason: string, params: array<string, int>}|null
     */
    private static function bounded(mixed $min, mixed $max, string $between, ?string $least, string $most): ?array
    {
        return match (true) {
            \is_int($min) && \is_int($max) => ['reason' => $between, 'params' => ['min' => $min, 'max' => $max]],
            \is_int($min) && null === $max && null !== $least => ['reason' => $least, 'params' => ['min' => $min]],
            null === $min && \is_int($max) => ['reason' => $most, 'params' => ['max' => $max]],
            default => null,
        };
    }
}
