<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use App\Shared\Application\ListLimits;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/** Counts a list; what is no list is left to `Type('list')`. */
final class ListLimitValidator extends ConstraintValidator
{
    public function __construct(private readonly ListLimits $limits)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ListLimit) {
            throw new UnexpectedTypeException($constraint, ListLimit::class);
        }
        if (!\is_array($value)) {
            return;
        }
        $most = $this->limits->most($constraint->list);
        if (null !== $constraint->reason) {
            if (\count($value) < $constraint->least || \count($value) > $most) {
                $this->said($constraint, $value, $most);
            }

            return;
        }
        if (\count($value) > $most) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ limit }}', (string) $most)
                ->setCode(ListLimit::TOO_MANY)
                ->addViolation();
        }
    }

    /**
     * The refusal said with the limit the operator set: a violation's parameters for the screen are its constraint's
     * payload, so it is given a copy carrying them, the declared constraint left as it is for the next request.
     *
     * @param array<mixed> $value
     */
    private function said(ListLimit $constraint, array $value, int $most): void
    {
        $said = clone $constraint;
        $said->payload = ['reason' => $constraint->reason, 'params' => ['max' => $most]];
        $parameters = ['{{ least }}' => (string) $constraint->least, '{{ limit }}' => (string) $most];
        $this->context->getViolations()->add(new ConstraintViolation(
            strtr($constraint->selectionMessage, $parameters),
            $constraint->selectionMessage,
            $parameters,
            $this->context->getRoot(),
            $this->context->getPropertyPath(),
            $value,
            null,
            ListLimit::TOO_MANY,
            $said,
        ));
    }
}
