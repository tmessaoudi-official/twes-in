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
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Pass\OldestFirst;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Repository\InvitationRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Tells whoever sent an invitation that it ran out unused: nobody watches the members list for a link to lapse, and the
 * person invited may be waiting on a mail they lost. Each is told once, whichever run comes first after it ran out; a
 * sender who left the company, or whose account is gone, is not told, and the invitation is not asked about again.
 * Either way the company hears that it ran out, as a change of the invitation recorded with no actor: nothing else
 * writes it, and a members page left open turns it « expirée » only from that. Each is told in a transaction of its own: one that
 * fails waits for the next run and keeps none of the others waiting.
 */
final readonly class TellRunOutInvitations implements DeclaresAuditActions
{
    public const string EXPIRED = 'invitation.expired';

    /** The invitations one run tells, those that fail aside, so a backlog is told over a few runs rather than in a long one. */
    private const int BATCH = 200;

    public function __construct(
        private InvitationRepository $invitations,
        private MembershipRepository $memberships,
        private Notifications $notifications,
        private PassFailures $failures,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    /** @return int how many senders were told */
    public function handle(): int
    {
        $now = $this->clock->now();
        $told = 0;
        OldestFirst::upTo(
            self::BATCH,
            fn (int $limit, int $past): array => \array_map(static fn (Invitation $invitation): Uuid => $invitation->getId(), $this->invitations->runOutUntold($now, $limit, $past)),
            function (Uuid $id) use ($now, &$told): bool {
                try {
                    $told += $this->transactions->run(fn (): bool => $this->tell($id, $now)) ? 1 : 0;

                    return true;
                } catch (\Throwable $failure) {
                    $this->failures->letGo($failure, 'The invitation {invitation} could not be told to have run out: {reason}', ['invitation' => $id->toRfc4122()]);

                    return false;
                }
            },
        );

        return $told;
    }

    /** Whether its sender was told, the invitation read again and held: it may have been accepted or taken back meanwhile. */
    private function tell(Uuid $id, \DateTimeImmutable $now): bool
    {
        $invitation = $this->invitations->lockedOfId($id);
        if (null === $invitation || null !== $invitation->getAcceptedAt() || null !== $invitation->getRunOutToldAt()) {
            return false;
        }
        $invitation->runOutTold($now);
        $this->invitations->save($invitation);

        $company = $invitation->getCompany();
        $this->audit->record(new AuditEntry(
            InviteToCompany::ENTITY_TYPE,
            $invitation->getId(),
            self::EXPIRED,
            null,
            ['role' => $invitation->getRoleName()],
            $company->getId(),
        ));
        $sender = $invitation->getInvitedBy();
        if (null === $sender || null === $this->memberships->ofUserInCompany($sender->getId(), $company->getId())) {
            return false;
        }
        $this->notifications->publish(new Notification(
            'user:'.$sender->getId()->toRfc4122(),
            self::EXPIRED,
            ['company' => $company->getName(), 'email' => $invitation->getEmail()->value],
            $company->getId()->toRfc4122(),
        ));

        return true;
    }

    public function auditActions(): array
    {
        return [self::EXPIRED => new Recorded(InviteToCompany::ENTITY_TYPE, AuditScope::Company)];
    }
}
