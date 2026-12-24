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
use App\Identity\Application\Password\NewPasswordPolicy;
use App\Identity\Application\Password\NewPasswordRefused;
use App\Identity\Application\PasswordHasher;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Languages;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Application\Member\UnknownRole;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\Repository\InvitationRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use App\Tenancy\Domain\ValueObject\InvitationToken;
use Psr\Clock\ClockInterface;

/**
 * The far end of an invitation link, reached logged out: it makes the account, joins the company and uses
 * the invitation up. Two rules are worth stating because they are security, not behaviour:
 *
 * - a link whose address has an account joins that account, asks for nothing and does NOT touch its password.
 *   A mailed link that could set an existing account's password is an account takeover, not a convenience.
 * - a breached password is refused, and a breach service that cannot be reached accepts the password and
 *   records the skip, so the gap is visible afterwards (docs/SPEC.md § 7, 2026-09-09).
 */
final readonly class AcceptInvitation implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'invitation';
    public const string ACCEPTED = 'invitation.accepted';
    public const string BREACH_CHECK_SKIPPED = 'password.breach_check_skipped';

    public function __construct(
        private InvitationRepository $invitations,
        private UserRepository $users,
        private MembershipRepository $memberships,
        private CompanyRepository $companies,
        private PasswordHasher $hasher,
        private NewPasswordPolicy $passwords,
        private Notifications $notifications,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private Languages $languages,
    ) {
    }

    /** @throws InvitationNotUsable|AccountDetailsRequired|PasswordBreached|UnknownRole */
    public function handle(AcceptRequest $request): AcceptOutcome
    {
        $tokenHash = self::hashOf($request->rawToken);
        $opened = $this->usable($this->invitations->ofTokenHash($tokenHash));
        self::roleOf($opened);
        // Asked before the transaction opens: the breach check is a call to another service, and hashing is slow on
        // purpose, so nobody waits behind either for the invitation.
        $account = null === $this->users->ofEmail($opened->getEmail()) ? $this->newAccount($request) : null;

        return $this->transactions->run(function () use ($tokenHash, $account): AcceptOutcome {
            // Read again and held: whatever became of it since it was opened, taken back, sent again for another role or
            // used, is what this answer is judged on.
            $invitation = $this->usable($this->invitations->lockedOfTokenHash($tokenHash));
            $company = $invitation->getCompany();
            $role = self::roleOf($invitation);
            if (Role::OWNER === $role->getName()) {
                // Written over whatever was saved since the invitation was read: the row is held, never an earlier read.
                $company = $this->companies->lockedOfId($company->getId()) ?? throw new InvitationNotUsable('The company of that invitation is gone.');
                // A company still waiting that has an owner signed up by itself: only its approval opens it, and only
                // its owner's own invitations, once it is open, give it another.
                if (Company::STATUS_PENDING === $company->getStatus() && [] !== $this->memberships->ownersOfCompanies([$company->getId()])) {
                    throw new InvitationNotUsable('That invitation cannot be used.');
                }
            }

            $now = $this->clock->now();
            $user = $this->users->ofEmail($invitation->getEmail());
            $passwordSet = null === $user;

            if (null === $user) {
                if (null === $account) {
                    throw self::detailsRequired();
                }
                if (!$account['breachChecked']) {
                    $this->audit->record(new AuditEntry(
                        self::ENTITY_TYPE,
                        $invitation->getId(),
                        self::BREACH_CHECK_SKIPPED,
                        null,
                        ['reason' => 'the breach service could not be reached'],
                        $company->getId(),
                    ));
                }
                $user = new User($invitation->getEmail(), $account['displayName'], $this->languages->interfaceOr($company->getLocale()), $now);
                $user->setPasswordHash($account['passwordHash'], $now);
                $this->users->save($user);
            }

            if (null === $this->memberships->ofUserInCompany($user->getId(), $company->getId())) {
                $this->memberships->save(new Membership($user, $company, $role, $now));
            }

            // Opens a company still waiting for its owner, never one an operator refused or suspended since the
            // invitation went out: that decision stands, and the new owner reads it at sign-in.
            if (Role::OWNER === $role->getName() && Company::STATUS_PENDING === $company->getStatus()) {
                $company->activate($now);
                $this->companies->save($company);
            }

            $invitation->accept($now);
            $this->invitations->save($invitation);

            $this->audit->record(new AuditEntry(
                self::ENTITY_TYPE,
                $invitation->getId(),
                self::ACCEPTED,
                $user->getId(),
                ['role' => $role->getName(), 'password_set' => $passwordSet],
                $company->getId(),
            ));

            // Told inside the join's own unit: a join rolled back tells nobody, and one made is never answered as failed.
            $this->notifications->publish(new Notification(
                'company:'.$company->getId()->toRfc4122(),
                self::ACCEPTED,
                ['user_id' => $user->getId()->toRfc4122(), 'display_name' => $user->getDisplayName(), 'role' => $role->getName()],
                actorId: $user->getId()->toRfc4122(),
            ));

            return new AcceptOutcome(
                $user->getId()->toRfc4122(),
                $company->getId()->toRfc4122(),
                $company->getName(),
                $role->getName(),
                $passwordSet,
            );
        });
    }

    private static function hashOf(string $rawToken): string
    {
        try {
            return InvitationToken::fromRaw($rawToken)->hash();
        } catch (\InvalidArgumentException $malformed) {
            throw new InvitationNotUsable('That invitation cannot be used.', 0, $malformed);
        }
    }

    private function usable(?Invitation $invitation): Invitation
    {
        if (null === $invitation || !$invitation->isUsableAt($this->clock->now())) {
            throw new InvitationNotUsable('That invitation cannot be used.');
        }

        return $invitation;
    }

    /**
     * The role it was sent for, by identity: whoever sent it was allowed to give that role then, and a rename since, or
     * another role renamed onto its old name, changes nothing about which one it is. A role the company deleted in between
     * leaves nothing, and refusing is the safe answer: joining at some other role would be a silent grant nobody chose.
     *
     * @throws UnknownRole
     */
    private static function roleOf(Invitation $invitation): Role
    {
        return $invitation->getRole()
            ?? throw new UnknownRole(\sprintf('"%s" is no longer a role %s gives.', $invitation->getRoleName(), $invitation->getCompany()->getName()));
    }

    /**
     * What a new account is made of, its password held to the one policy every way of choosing one asks, so the length the
     * operator set holds here too.
     *
     * @return array{displayName: string, passwordHash: string, breachChecked: bool}
     *
     * @throws AccountDetailsRequired|PasswordBreached|NewPasswordRefused
     */
    private function newAccount(AcceptRequest $request): array
    {
        $displayName = TypedText::trimmedOrNull($request->displayName);
        if (null === $displayName || null === $request->plainPassword) {
            throw self::detailsRequired();
        }
        try {
            $breached = $this->passwords->check($request->plainPassword);
        } catch (NewPasswordRefused $refused) {
            throw NewPasswordRefused::BREACHED === $refused->reason ? new PasswordBreached('That password has appeared in a data breach; choose another.', previous: $refused) : $refused;
        }

        return ['displayName' => $displayName, 'passwordHash' => $this->hasher->hash($request->plainPassword), 'breachChecked' => null !== $breached];
    }

    private static function detailsRequired(): AccountDetailsRequired
    {
        return new AccountDetailsRequired('A new account needs a name and a password.');
    }

    public function auditActions(): array
    {
        return [
            self::ACCEPTED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::BREACH_CHECK_SKIPPED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
