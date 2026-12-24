<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use ApiPlatform\Validator\ValidatorInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Lets a request pass the checks of its body's fields, which API Platform runs before the use case asks who is calling.
 * A sweep of the routes sends each an empty body: checked, it is refused for its fields whoever sends it, and the
 * sweep reads nothing of who may. Declared in the test container only, and asked for by the request itself.
 */
final readonly class UnvalidatedRequests implements ValidatorInterface
{
    /** The server parameter of a request whose body is not checked. */
    public const string ASKED = 'HTTP_X_TEST_UNVALIDATED';

    public function __construct(private ValidatorInterface $inner, private RequestStack $requests)
    {
    }

    public function validate(object $data, array $context = []): void
    {
        if (null === $this->requests->getMainRequest()?->server->get(self::ASKED)) {
            $this->inner->validate($data, $context);
        }
    }
}
