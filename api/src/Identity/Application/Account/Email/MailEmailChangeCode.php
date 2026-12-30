<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account\Email;

use App\Identity\Application\PasswordHasher;
use App\Identity\Domain\Repository\EmailChangeRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The worker's half of a change of address: the code made there and then, so it is written nowhere but the mail, and the
 * new address written to. Tried again after a mail server that did not answer, it makes another: the last one mailed is
 * the one that works.
 */
final readonly class MailEmailChangeCode
{
    public const int DIGITS = 6;

    public function __construct(
        private UserRepository $users,
        private EmailChangeRepository $changes,
        private EmailChangeMailer $mailer,
        private PasswordHasher $hasher,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    public function handle(Uuid $changeId): void
    {
        $change = $this->changes->ofId($changeId);
        $now = $this->clock->now();
        if (null === $change || !$change->isOpenAt($now)) {
            return;
        }
        $to = $change->getNewEmail();
        $holder = $this->users->ofEmail($to);
        // Of an address that has an account the code is mailed to nobody, but it is made and kept all the same: a wrong
        // one typed where the change was asked is then compared, and takes as long, whether the address is known or not.
        $code = str_pad((string) random_int(0, 10 ** self::DIGITS - 1), self::DIGITS, '0', \STR_PAD_LEFT);
        $change->sendCode($this->hasher->hash($code));
        $this->transactions->run(fn () => $this->changes->save($change));
        if (null !== $holder) {
            $this->mailer->sendTaken($to->value, $holder->getLocale());

            return;
        }
        $this->mailer->sendCode(new EmailChangeCodeMail(
            $to->value,
            $code,
            $change->getUser()->getLocale(),
            max(1, intdiv($change->getExpiresAt()->getTimestamp() - $now->getTimestamp(), 60)),
        ));
    }
}
