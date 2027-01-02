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
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\ValueObject\Email;
use App\Settings\Application\ReadSetting;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Company\CompanyNotFound;
use App\Tenancy\Application\Member\AlreadyAMember;
use App\Tenancy\Application\Member\RoleBounds;
use App\Tenancy\Application\Member\RoleNotManageable;
use App\Tenancy\Application\Member\UnknownRole;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\Repository\InvitationRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use App\Tenancy\Domain\Repository\RoleRepository;
use App\Tenancy\Domain\ValueObject\InvitationToken;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The one way somebody is offered a place in a company: a mailed invitation, whether or not the address already
 * has an account. Nobody is a member of the company, nor held by its MFA requirement, until they accept the link;
 * an address that has an account is also told in the application (docs/SPEC.md § 7, 2026-09-15).
 */
final readonly class InviteToCompany implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'invitation';
    public const string SENT = 'invitation.sent';
    public const string RECEIVED = 'invitation.received';

    public function __construct(
        private CompanyRepository $companies,
        private UserRepository $users,
        private RoleRepository $roles,
        private RoleBounds $bounds,
        private InvitationRepository $invitations,
        private MembershipRepository $memberships,
        private InvitationMailQueue $mailQueue,
        private Notifications $notifications,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private ReadSetting $settings,
        private Transactions $transactions,
    ) {
    }

    /**
     * What the actor's role refuses, said before the proof of who is at the screen is asked: nobody proves themselves
     * only to be told no.
     *
     * @throws CompanyNotFound
     * @throws UnknownRole
     * @throws RoleNotManageable
     */
    public function assertMayInvite(InviteRequest $request, ?Uuid $actorUserId): void
    {
        $this->bounded($request, $actorUserId);
    }

    /** @throws CompanyNotFound|UnknownRole|RoleNotManageable|AlreadyAMember */
    public function handle(InviteRequest $request, ?Uuid $actorUserId): InviteOutcome
    {
        return $this->invite($request, $actorUserId, false);
    }

    /**
     * An invitation the platform sends, by the operator who acts for it and whom the journal names.
     *
     * @throws CompanyNotFound
     * @throws UnknownRole
     * @throws RoleNotManageable
     * @throws AlreadyAMember
     */
    public function handleForPlatform(InviteRequest $request, Uuid $operatorUserId): InviteOutcome
    {
        return $this->invite($request, $operatorUserId, true);
    }

    /** @throws CompanyNotFound|UnknownRole|RoleNotManageable|AlreadyAMember */
    private function invite(InviteRequest $request, ?Uuid $actorUserId, bool $forPlatform): InviteOutcome
    {
        $email = $this->transactions->run(function () use ($request, $actorUserId, $forPlatform): Email {
            // Held first, so that whoever acts is what they still are once a change of the members under way is over;
            // checked before anything is written or sent, so a bad role cannot leave a half-made invitation behind.
            $this->memberships->lockedOfCompany($request->companyId);
            // The invitation this one replaces is held too, before who already belongs is read: accepted meanwhile, its
            // address is a member's.
            [$company, $role, $open] = $this->bounded($request, $actorUserId, $forPlatform, true);

            $email = Email::fromString($request->email);
            $existing = $this->users->ofEmail($email);
            if (null !== $existing && null !== $this->memberships->ofUserInCompany($existing->getId(), $company->getId())) {
                throw new AlreadyAMember(\sprintf('%s already belongs to %s.', $email->value, $company->getName()));
            }
            $now = $this->clock->now();

            // Inviting again replaces the open invitation: two live tokens for one address is one more than anybody needs.
            if (null !== $open) {
                $this->invitations->remove($open);
            }

            // Never written out: the worker makes the link it mails (MailInvitation), and only that one works.
            $invitation = new Invitation(
                $company,
                $email,
                $role,
                InvitationToken::generate(),
                $now,
                InvitationSettings::validFor($this->settings, $company),
                null === $actorUserId ? null : $this->users->ofId($actorUserId),
            );
            $this->invitations->save($invitation);

            // The token is deliberately absent from what is recorded: audit rows are read by people.
            $this->audit->record(new AuditEntry(
                self::ENTITY_TYPE,
                $invitation->getId(),
                self::SENT,
                $actorUserId,
                ['role' => $request->roleName, 'expires_at' => $invitation->getExpiresAt()->format(\DATE_ATOM)],
                $company->getId(),
            ));

            // Queued in the same transaction, so it is mailed if and only if it was committed; the worker makes the
            // link the mail carries, and the one made here is never written out.
            $this->mailQueue->queue($invitation->getId());

            // The link stays in the mail: a notification is stored and shown to whoever holds the session later. Told in
            // the same unit, so an invitation rolled back tells nobody and one made is never answered as failed.
            if (null !== $existing) {
                $this->notifications->publish(new Notification(
                    'user:'.$existing->getId()->toRfc4122(),
                    self::RECEIVED,
                    ['company_id' => $company->getId()->toRfc4122(), 'company' => $company->getName(), 'role' => $request->roleName],
                ));
            }

            return $email;
        });

        return new InviteOutcome($email->value, $request->roleName);
    }

    /**
     * The company and the role asked for, once the actor's role may give it. Resolved against THIS company: the
     * built-in five plus the roles it made for itself; a role belonging to another company is as unknown here as an
     * invented name, and answers the same way. Inviting an address again replaces its open invitation, which takes
     * that one back: it is bounded as withdrawing it is, or an admin re-inviting an owner's address as a member would
     * withdraw what they may not.
     *
     * @param bool $held whether the open invitation is held until the transaction ends, as replacing it needs
     *
     * @return array{Company, Role, ?Invitation} the company, the role, and the open invitation of that address
     *
     * @throws CompanyNotFound
     * @throws UnknownRole
     * @throws RoleNotManageable
     */
    private function bounded(InviteRequest $request, ?Uuid $actorUserId, bool $forPlatform = false, bool $held = false): array
    {
        $company = $this->companies->ofId($request->companyId)
            ?? throw new CompanyNotFound(\sprintf('No company %s.', $request->companyId->toRfc4122()));
        $role = $this->roles->ofNameForCompany($request->roleName, $company->getId())
            ?? throw new UnknownRole(\sprintf('"%s" is not a role %s may give.', $request->roleName, $company->getName()));
        $mayGrant = $forPlatform && null !== $actorUserId
            ? fn (Role $given) => $this->bounds->assertPlatformMayGrant($company->getId(), $actorUserId, $given)
            : fn (Role $given) => $this->bounds->assertMayGrant($company->getId(), $actorUserId, $given);
        $mayGrant($role);
        $email = Email::fromString($request->email)->value;
        $open = $held ? $this->invitations->lockedPendingFor($company->getId(), $email) : $this->invitations->pendingFor($company->getId(), $email);
        $replaced = $open?->getRole();
        if (null !== $replaced) {
            $mayGrant($replaced);
        }

        return [$company, $role, $open];
    }

    public function auditActions(): array
    {
        return [
            self::SENT => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
