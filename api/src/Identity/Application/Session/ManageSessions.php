<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Session;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserSession;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\Repository\UserSessionRepository;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * What a person sees of where they are signed in, and what they do about it. A session is recorded the first time a
 * request carries it and touched at most every app.session.touch_every after (five minutes as shipped), so listing costs one read per request and a write
 * only now and then. Ending a session never touches the PHP session itself: the request that brings it back is refused
 * by `RevokedSessionListener`, which reads its record first (`recorded`) and needs no raw session id in this table.
 */
final readonly class ManageSessions implements DeclaresAuditActions
{
    public const string ENDED = 'auth.session_ended';
    public const string OTHERS_ENDED = 'auth.sessions_ended';

    public function __construct(
        private UserSessionRepository $sessions,
        private UserRepository $users,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        #[Autowire(param: 'app.session.absolute_ttl')]
        private int $absoluteTtl,
        /** How often a session's record notes its last use: what reads the record knows that use only this closely. */
        #[Autowire(param: 'app.session.touch_every')]
        private string $touchEvery,
    ) {
    }

    /** The record of a session, or null when none was recorded yet; one read, which the caller may hand on to `seen`. */
    public function recorded(string $sessionId): ?UserSession
    {
        return $this->sessions->ofSessionId($sessionId);
    }

    /**
     * Notes that a request carried this session; one ended is left as it is.
     *
     * @param ?UserSession $known     what `recorded` answered for this session, so a request reads it once
     * @param list<Uuid>   $companies the companies the sign-in holds a proof for, noted on the record as it enters
     *                                each, so a company proved during a request is noted from the next one on
     */
    public function seen(Uuid $userId, string $sessionId, ?UserSession $known, string $device, string $address, array $companies = []): void
    {
        $now = $this->clock->now();
        if (null === $known) {
            // Only a session not yet recorded needs the account itself, so the usual request reads one row and no more.
            $user = $this->users->ofId($userId);
            if (null === $user) {
                return;
            }
            $this->sessions->removeOlderThan($user, $now->sub($this->limit()));
            $session = new UserSession($user, $sessionId, $device, $address, $now);
            $session->entered($companies);
            // Another request of the same page may have recorded it meanwhile: this one then notes what it has to on that
            // record, as any later request does.
            $known = $this->sessions->recordOnce($session);
            if (null === $known) {
                return;
            }
        }
        if ($known->isRevoked()) {
            return;
        }
        // Written only when a company is new to it or its last use is old enough to note, never on every request.
        $new = array_values(array_filter($companies, static fn (Uuid $companyId): bool => !$known->hasEntered($companyId)));
        if ([] !== $new) {
            $this->sessions->enter($known, $new);
        }
        if ($known->getLastSeenAt() <= $now->sub(new \DateInterval($this->touchEvery))) {
            $known->touch($now);
            $this->sessions->save($known);
        }
    }

    /** @return list<SessionEntry> the sessions still within their absolute limit, newest use first */
    public function listFor(User $user, string $currentSessionId): array
    {
        $now = $this->clock->now();
        $live = array_filter(
            $this->sessions->seenSince($user, $now->sub($this->limit())),
            static fn (UserSession $session): bool => !$session->isRevoked(),
        );
        usort($live, static fn (UserSession $a, UserSession $b): int => $b->getLastSeenAt() <=> $a->getLastSeenAt());

        return \array_map(static fn (UserSession $session): SessionEntry => new SessionEntry($session, $session->isFor($currentSessionId)), $live);
    }

    /** The session signed out: its record ends with it, in a unit of its own, so its connections are closed when it is stored. */
    public function signedOut(UserSession $session): void
    {
        $this->transactions->run(function () use ($session): void {
            $session->revoke($this->clock->now());
            $this->sessions->save($session);
        });
    }

    /** Ends one of the person's other sessions; false when there is none such, or it is the one asking. */
    public function end(User $user, Uuid $id, string $currentSessionId): bool
    {
        $session = $this->sessions->ofId($id);
        if (null === $session || !$session->getUser()->getId()->equals($user->getId()) || $session->isFor($currentSessionId) || $session->isRevoked()) {
            return false;
        }
        $this->transactions->run(function () use ($session, $user): void {
            $session->revoke($this->clock->now());
            $this->sessions->save($session);
            $this->audit->record(new AuditEntry('user', $user->getId(), self::ENDED, $user->getId(), ['session' => $session->getId()->toRfc4122()]));
        });

        return true;
    }

    /** Ends every session of the person but the one asking; how many it ended. */
    public function endOthers(User $user, string $currentSessionId): int
    {
        $others = array_values(array_filter(
            $this->listFor($user, $currentSessionId),
            static fn (SessionEntry $entry): bool => !$entry->current,
        ));
        if ([] === $others) {
            return 0;
        }
        $this->transactions->run(function () use ($others, $user): void {
            $now = $this->clock->now();
            foreach ($others as $entry) {
                $entry->session->revoke($now);
                $this->sessions->save($entry->session);
            }
            $this->audit->record(new AuditEntry('user', $user->getId(), self::OTHERS_ENDED, $user->getId(), ['count' => \count($others)]));
        });

        return \count($others);
    }

    private function limit(): \DateInterval
    {
        return new \DateInterval('PT'.$this->absoluteTtl.'S');
    }

    public function auditActions(): array
    {
        return [
            self::ENDED => new Recorded('user', AuditScope::Outside),
            self::OTHERS_ENDED => new Recorded('user', AuditScope::Outside),
        ];
    }
}
