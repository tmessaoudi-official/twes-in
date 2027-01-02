<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Invitation;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Member\RoleBounds;
use App\Tenancy\Application\Member\RoleNotManageable;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\InvitationRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Takes back an invitation nobody has accepted, sent to a mistyped address or no longer wanted: its link stops working
 * at once. Whoever may not give its role may not take it back either.
 */
final readonly class WithdrawInvitation implements DeclaresAuditActions
{
    public const string WITHDRAWN = 'invitation.withdrawn';

    public function __construct(
        private InvitationRepository $invitations,
        private MembershipRepository $memberships,
        private RoleBounds $bounds,
        private AuditTrail $audit,
        private Transactions $transactions,
    ) {
    }

    /**
     * What the actor's role refuses, said before the proof of who is at the screen is asked: nobody proves themselves
     * only to be told no.
     *
     * @throws InvitationNotFound
     * @throws RoleNotManageable
     */
    public function assertMayWithdraw(Uuid $companyId, Uuid $invitationId, ?Uuid $actorUserId): void
    {
        $this->bounded($companyId, $this->invitations->ofId($invitationId), $invitationId, $actorUserId);
    }

    /** @throws InvitationNotFound|RoleNotManageable */
    public function handle(Uuid $companyId, Uuid $invitationId, ?Uuid $actorUserId): void
    {
        $this->withdraw($companyId, $invitationId, $actorUserId, false);
    }

    /**
     * The platform's withdrawal of an owner's invitation, which an operator sent to a mistyped address: the platform
     * invites nobody but owners, so another role's invitation is the company's to withdraw and reads as none here.
     *
     * @throws InvitationNotFound
     * @throws RoleNotManageable
     */
    public function handleOwnerInvitation(Uuid $companyId, Uuid $invitationId, Uuid $operatorUserId): void
    {
        $this->withdraw($companyId, $invitationId, $operatorUserId, true);
    }

    /** @throws InvitationNotFound|RoleNotManageable */
    private function withdraw(Uuid $companyId, Uuid $invitationId, ?Uuid $actorUserId, bool $forPlatform): void
    {
        $this->transactions->run(function () use ($companyId, $invitationId, $actorUserId, $forPlatform): void {
            // Held first, so that whoever acts is what they still are once a change of the members under way is over.
            $this->memberships->lockedOfCompany($companyId);
            // The invitation too: one accepted meanwhile is a member now, removed as one, and nothing is left to take back.
            $invitation = $this->bounded($companyId, $this->invitations->lockedOfId($invitationId), $invitationId, $actorUserId, $forPlatform);

            $this->invitations->remove($invitation);

            $this->audit->record(new AuditEntry(
                InviteToCompany::ENTITY_TYPE,
                $invitation->getId(),
                self::WITHDRAWN,
                $actorUserId,
                ['role' => $invitation->getRoleName()],
                $companyId,
            ));
        });
    }

    /**
     * The open invitation, once the actor's role may give the role it offers: whoever may not give a role may not take
     * back the invitation to it either.
     *
     * @throws InvitationNotFound
     * @throws RoleNotManageable
     */
    private function bounded(Uuid $companyId, ?Invitation $invitation, Uuid $invitationId, ?Uuid $actorUserId, bool $forPlatform = false): Invitation
    {
        if (null === $invitation || !$invitation->getCompany()->getId()->equals($companyId) || null !== $invitation->getAcceptedAt()
            || ($forPlatform && Role::OWNER !== $invitation->getRoleName())) {
            throw new InvitationNotFound(\sprintf('No open invitation %s here.', $invitationId->toRfc4122()));
        }
        // A role deleted since leaves the invitation its name alone, and nothing to bound.
        $role = $invitation->getRole();
        if (null === $role) {
            return $invitation;
        }
        if ($forPlatform && null !== $actorUserId) {
            $this->bounds->assertPlatformMayGrant($companyId, $actorUserId, $role);
        } else {
            $this->bounds->assertMayGrant($companyId, $actorUserId, $role);
        }

        return $invitation;
    }

    public function auditActions(): array
    {
        return [
            self::WITHDRAWN => new Recorded(InviteToCompany::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
