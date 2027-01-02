<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Role;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Application\Member\MembershipChanges;
use App\Tenancy\Application\Member\RoleBounds;
use App\Tenancy\Application\Permission\KnownPermissions;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\InvitationRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use App\Tenancy\Domain\Repository\RoleRepository;
use App\Tenancy\Domain\ValueObject\Permission;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A company's own roles (docs/SPEC.md § 7, 2026-09-20 11:30, row 104): listing what it may use, and creating,
 * revising and deleting the ones it made for itself.
 *
 * Two rules sit here rather than on the screen, because the API is what enforces them. A role may hold only
 * permissions the **collected** catalogue knows, so a string no module declares — a typo, or a permission a later
 * release dropped — cannot sit in a role for ever granting nothing and showing nowhere. And a role somebody still
 * holds is refused rather than deleted, naming who holds it: `membership.role_id` is NOT NULL with no ON DELETE,
 * so the alternative is a foreign-key error, and the alternative to *that* is quietly moving people to another
 * role, which is a demotion or a promotion nobody would notice (developer ruling, 2026-09-20).
 *
 * Every write is audited, and the row carries the name and the permissions rather than just the verb: a role is
 * what decides who may do what, so "revised" alone cannot answer the question an audit is read to answer. The audit
 * row is also how an open screen hears the change — `DoctrineAuditTrail` stages each entry as a live change whose
 * kind is the entity type, which is the `role` the roles page listens for (docs/SPEC.md § 7, 2026-09-17).
 */
final readonly class ManageRoles implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'role';
    public const string CREATED = 'role.created';
    public const string REVISED = 'role.revised';
    public const string DELETED = 'role.deleted';

    /**
     * @param int $namedHolders how many holders a refusal to delete a role names (app.roles.named_holders): enough for it
     *                          to be useful without becoming a directory of the company
     */
    public function __construct(
        private RoleRepository $roles,
        private MembershipRepository $memberships,
        private KnownPermissions $permissions,
        private InvitationRepository $invitations,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        private RecordVersions $versions,
        private RoleBounds $bounds,
        private MembershipChanges $changes,
        private int $namedHolders,
    ) {
    }

    /** @return list<RoleView> */
    public function list(Company $company, ?Uuid $readerUserId): array
    {
        $counts = $this->memberships->countByRole($company->getId());

        return \array_map(
            fn (Role $role): RoleView => new RoleView(
                $role->getId()->toRfc4122(),
                $role->getName(),
                $role->isBuiltIn(),
                array_values(array_filter($role->getPermissions(), static fn (string $p): bool => Permission::WILDCARD !== $p)),
                \in_array(Permission::WILDCARD, $role->getPermissions(), true),
                $counts[$role->getId()->toRfc4122()] ?? 0,
                $role->getVersion(),
                $this->bounds->mayGrant($company->getId(), $readerUserId, $role),
            ),
            $this->roles->forCompany($company->getId()),
        );
    }

    /**
     * @param list<string>           $permissions
     * @param \Closure(string): bool $actorMay    whether the person editing holds a permission in this company
     *
     * @throws RoleNameRequired
     * @throws RoleNameTaken
     * @throws UnknownPermission
     * @throws PermissionNotHeld
     */
    public function create(Company $company, string $name, array $permissions, ?Uuid $actorUserId, \Closure $actorMay): RoleView
    {
        return $this->transactions->run(function () use ($company, $name, $permissions, $actorUserId, $actorMay): RoleView {
            $name = $this->creatable($company, $name, $permissions, $actorMay);

            $role = new Role($name, $permissions, $company, $this->clock->now());
            $this->roles->save($role);
            $this->record($company, $role, self::CREATED, $actorUserId);

            return new RoleView($role->getId()->toRfc4122(), $role->getName(), false, $role->getPermissions(), false, 0, $role->getVersion(), $this->bounds->mayGrant($company->getId(), $actorUserId, $role));
        });
    }

    /**
     * @param list<string>           $permissions
     * @param \Closure(string): bool $actorMay    whether the person editing holds a permission in this company
     *
     * @throws RoleNotFound
     * @throws RoleNotEditable
     * @throws RoleNameRequired
     * @throws RoleNameTaken
     * @throws UnknownPermission
     * @throws PermissionNotHeld
     * @throws RecordChanged
     */
    public function revise(Company $company, Uuid $roleId, string $name, array $permissions, ?Uuid $actorUserId, \Closure $actorMay, ?int $version = null): RoleView
    {
        return $this->transactions->run(function () use ($company, $roleId, $name, $permissions, $actorUserId, $actorMay, $version): RoleView {
            [$role, $name] = $this->revisable($company, $roleId, $name, $permissions, $actorMay, $version);

            $renamed = $role->rename($name);
            // A revision that changes nothing is not one: no row tells anyone the role was revised.
            if ($role->redefine($permissions) || $renamed) {
                $this->roles->save($role);
                $this->record($company, $role, self::REVISED, $actorUserId);
                if ($renamed) {
                    $this->sayToItsHolders($company, $role);
                }
            }

            return new RoleView(
                $role->getId()->toRfc4122(),
                $role->getName(),
                false,
                $role->getPermissions(),
                false,
                $this->memberships->countByRole($company->getId())[$role->getId()->toRfc4122()] ?? 0,
                $role->getVersion(),
                $this->bounds->mayGrant($company->getId(), $actorUserId, $role),
            );
        });
    }

    /**
     * @throws RoleNotFound
     * @throws RoleNotEditable
     * @throws RoleInUse
     * @throws RecordChanged
     */
    public function delete(Company $company, Uuid $roleId, ?Uuid $actorUserId, int $version): void
    {
        $this->transactions->run(function () use ($company, $roleId, $actorUserId, $version): void {
            // Held before its holders are read: whoever is being given it, or invited at it, holds the row they name.
            $this->roles->lockedOfIdForCompany($roleId, $company->getId());
            $role = $this->deletable($company, $roleId, $version);

            // Recorded before the row goes: afterwards the name and the permissions exist nowhere else, and they are
            // the whole content of the question "what could somebody with this role do?".
            $this->record($company, $role, self::DELETED, $actorUserId);
            $this->roles->remove($role);
        });
    }

    /**
     * What `create` refuses, read before the person is asked to prove who they are (nobody proves it only to be told
     * no); `create` decides it again in its transaction.
     *
     * @param list<string>           $permissions
     * @param \Closure(string): bool $actorMay
     *
     * @throws RoleNameRequired
     * @throws RoleNameTaken
     * @throws UnknownPermission
     * @throws PermissionNotHeld
     */
    public function assertMayCreate(Company $company, string $name, array $permissions, \Closure $actorMay): void
    {
        $this->creatable($company, $name, $permissions, $actorMay);
    }

    /**
     * What `revise` refuses, read before the proof; decided again in its transaction.
     *
     * @param list<string>           $permissions
     * @param \Closure(string): bool $actorMay
     *
     * @throws RoleNotFound
     * @throws RoleNotEditable
     * @throws RoleNameRequired
     * @throws RoleNameTaken
     * @throws UnknownPermission
     * @throws PermissionNotHeld
     * @throws RecordChanged
     */
    public function assertMayRevise(Company $company, Uuid $roleId, string $name, array $permissions, \Closure $actorMay, ?int $version = null): void
    {
        $this->revisable($company, $roleId, $name, $permissions, $actorMay, $version);
    }

    /**
     * What `delete` refuses, read before the proof; decided again in its transaction.
     *
     * @throws RoleNotFound
     * @throws RoleNotEditable
     * @throws RoleInUse
     * @throws RecordChanged
     */
    public function assertMayDelete(Company $company, Uuid $roleId, int $version): void
    {
        $this->deletable($company, $roleId, $version);
    }

    /**
     * @param list<string>           $permissions
     * @param \Closure(string): bool $actorMay
     *
     * @return string the name as kept
     *
     * @throws RoleNameRequired
     * @throws RoleNameTaken
     * @throws UnknownPermission
     * @throws PermissionNotHeld
     */
    private function creatable(Company $company, string $name, array $permissions, \Closure $actorMay): string
    {
        $name = $this->cleanName($company, $name);
        $this->assertKnown($permissions);
        $this->assertHeld($permissions, $actorMay);

        return $name;
    }

    /**
     * @param list<string>           $permissions
     * @param \Closure(string): bool $actorMay
     *
     * @return array{Role, string} the role and the name as kept
     *
     * @throws RoleNotFound
     * @throws RoleNotEditable
     * @throws RoleNameRequired
     * @throws RoleNameTaken
     * @throws UnknownPermission
     * @throws PermissionNotHeld
     * @throws RecordChanged
     */
    private function revisable(Company $company, Uuid $roleId, string $name, array $permissions, \Closure $actorMay, ?int $version): array
    {
        $role = $this->editable($company, $roleId);
        if (null !== $version) {
            $this->versions->expect($role, $version);
        }
        $name = $this->cleanName($company, $name, $roleId);
        $this->assertKnown($permissions);
        // Only what is being ADDED must be held: a role may already carry what its editor lacks, and keeping it is not granting it.
        $this->assertHeld(array_values(array_diff($permissions, $role->getPermissions())), $actorMay);

        return [$role, $name];
    }

    /**
     * @throws RoleNotFound
     * @throws RoleNotEditable
     * @throws RoleInUse
     * @throws RecordChanged
     */
    private function deletable(Company $company, Uuid $roleId, int $version): Role
    {
        $role = $this->editable($company, $roleId);
        // What it permits goes with it: a role revised since the screen read it is not erased unseen.
        $this->versions->expect($role, $version);

        // Members first, then the addresses invited AT this role and not yet joined. The database lets the delete
        // through (an invitation's role is set to null, so accepted ones stay as history), and the person would
        // only find out at the link that it can no longer be used.
        $holders = $this->memberships->holdersOfRole($company->getId(), $roleId, $this->namedHolders + 1);
        $holders = array_merge($holders, $this->invitedToRole($company, $role));
        if ([] !== $holders) {
            throw new RoleInUse($role->getName(), \array_slice($holders, 0, $this->namedHolders), \count($holders) > $this->namedHolders);
        }

        return $role;
    }

    /**
     * The addresses an open invitation names this role for.
     *
     * @return list<string>
     */
    private function invitedToRole(Company $company, Role $role): array
    {
        $invited = [];
        foreach ($this->invitations->openOfCompany($company->getId(), $this->clock->now()) as $invitation) {
            if (true === $invitation->getRole()?->getId()->equals($role->getId())) {
                $invited[] = $invitation->getEmail()->value;
            }
            if (\count($invited) > $this->namedHolders) {
                break;
            }
        }

        return $invited;
    }

    /** The switcher names each of a person's companies with their role there, whichever company they work in. */
    private function sayToItsHolders(Company $company, Role $role): void
    {
        foreach ($this->memberships->ofCompany($company->getId()) as $membership) {
            if ($membership->getRole()->getId()->equals($role->getId())) {
                $this->changes->said($membership, self::REVISED);
            }
        }
    }

    private function record(Company $company, Role $role, string $action, ?Uuid $actorUserId): void
    {
        $this->audit->record(new AuditEntry(
            self::ENTITY_TYPE,
            $role->getId(),
            $action,
            $actorUserId,
            ['name' => $role->getName(), 'permissions' => $role->getPermissions()],
            $company->getId(),
        ));
    }

    /**
     * @throws RoleNotFound
     * @throws RoleNotEditable
     */
    private function editable(Company $company, Uuid $roleId): Role
    {
        $role = $this->roles->ofIdForCompany($roleId, $company->getId());
        if (null === $role) {
            throw new RoleNotFound('No such role.');
        }
        if ($role->isBuiltIn()) {
            throw new RoleNotEditable(\sprintf('The %s role is defined by the release and cannot be changed.', $role->getName()));
        }

        return $role;
    }

    /** @throws RoleNameRequired|RoleNameTaken */
    private function cleanName(Company $company, string $name, ?Uuid $except = null): string
    {
        $name = TypedText::trimmed($name);
        if ('' === $name) {
            throw new RoleNameRequired('A role is named.');
        }
        if ($this->roles->nameIsTaken($company->getId(), $name, $except)) {
            throw new RoleNameTaken(\sprintf('This company already has a role named "%s".', $name));
        }

        return $name;
    }

    /**
     * @param list<string> $permissions
     *
     * @throws UnknownPermission
     */
    private function assertHeld(array $permissions, \Closure $actorMay): void
    {
        foreach ($permissions as $permission) {
            if (!$actorMay($permission)) {
                throw new PermissionNotHeld(\sprintf('"%s" cannot be given to a role by someone who does not hold it.', $permission));
            }
        }
    }

    /** @param list<string> $permissions */
    private function assertKnown(array $permissions): void
    {
        foreach ($permissions as $permission) {
            if (!$this->permissions->knows($permission)) {
                throw new UnknownPermission(\sprintf('"%s" is not a permission a role may be given.', $permission));
            }
        }
    }

    public function auditActions(): array
    {
        return [
            self::CREATED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::DELETED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::REVISED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
