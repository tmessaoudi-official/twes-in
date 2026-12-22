<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Role;

/** A role is chosen by its name: one made of spaces alone names nothing. */
final class RoleNameRequired extends \DomainException
{
}
