<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Records;

use App\Records\Application\RecordCatalogue;
use App\Tenancy\Application\Permission\KnownPermissions;
use App\Tenancy\Application\Seed\SeedPlatform;
use App\Tenancy\Domain\Model\Role;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Least privilege for every removal: deleting and merging a family's records is its own « remove » permission, never the
 * one that writes them, so an owner can let a clerk write drafts, products or vendors without deleting them. A subject
 * added without its own, a remove permission the roles' list does not offer, or a built-in role writing a family
 * without removing it (today's behaviour is that writing deletes too) reds here, but the one ruled apart.
 */
final class RemovePermissionsTest extends KernelTestCase
{
    public function testEveryDeletableSubjectHasItsFamilysOwnRemovePermissionOfferedToRoles(): void
    {
        $subjects = static::getContainer()->get(RecordCatalogue::class)->subjects();
        $offered = [];
        foreach (static::getContainer()->get(KnownPermissions::class)->groups() as $group) {
            foreach ($group->permissions as $permission) {
                $offered[$permission] = true;
            }
        }

        // Above the families of the vendors and products alone, so a module's declarations lost reds too.
        self::assertGreaterThanOrEqual(15, \count($subjects));
        foreach ($subjects as $table => $subject) {
            self::assertNotSame($subject->writePermission, $subject->removePermission, "$table deletes with its write permission");
            self::assertStringEndsWith('.remove', $subject->removePermission, $table);
            self::assertSame(
                strstr($subject->writePermission, '.', true),
                strstr($subject->removePermission, '.', true),
                "$table removes under another family than the one that writes it",
            );
            self::assertArrayHasKey($subject->removePermission, $offered, "$table: no group a role is given offers {$subject->removePermission}");
        }
    }

    /** The clerk adds customers at the counter while a duplicate it makes is merged by a manager (docs/SPEC.md § 7, 2026-10-21). */
    private const array WRITES_WITHOUT_REMOVING = [Role::CLERK => ['customer.write']];

    public function testABuiltInRoleThatWritesAFamilyRemovesItToo(): void
    {
        $removes = [];
        foreach (static::getContainer()->get(RecordCatalogue::class)->subjects() as $subject) {
            $removes[$subject->writePermission] = $subject->removePermission;
        }

        self::assertNotContains('customer.remove', SeedPlatform::BUILT_IN_ROLES[Role::CLERK], 'the ruled exception still stands');
        foreach (SeedPlatform::BUILT_IN_ROLES as $role => $permissions) {
            foreach ($removes as $write => $remove) {
                if (\in_array($write, $permissions, true) && !\in_array($write, self::WRITES_WITHOUT_REMOVING[$role] ?? [], true)) {
                    self::assertContains($remove, $permissions, "$role writes $write but cannot remove");
                }
            }
        }
    }
}
