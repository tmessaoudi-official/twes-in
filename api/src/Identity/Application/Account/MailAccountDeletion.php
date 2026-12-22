<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account;

use App\Identity\Domain\Repository\UserRepository;
use App\Settings\Application\ReaderFormats;
use Symfony\Component\Uid\Uuid;

/**
 * The worker's part of a deletion's mails: written to the account's address and in its language and formats as they are
 * when they are sent. An account whose deletion was taken back meanwhile, or that is already gone, is not told it goes;
 * one asked for again since the nightly run withdrew it is not told it stays.
 */
final readonly class MailAccountDeletion
{
    public function __construct(
        private UserRepository $users,
        private ReaderFormats $formats,
        private AccountDeletionMailer $mailer,
    ) {
    }

    public function handle(Uuid $userId, int $days, \DateTimeImmutable $finalAt): void
    {
        $user = $this->users->ofId($userId);
        if (null === $user || !$user->isDeletionPending()) {
            return;
        }
        $this->mailer->send(new AccountDeletionMail($user->getEmail()->value, $user->getLocale(), $days, $finalAt, $this->formats->of($userId, null)['dateFormat']));
    }

    /** @param list<string> $companies */
    public function kept(Uuid $userId, array $companies): void
    {
        $user = $this->users->ofId($userId);
        if (null === $user || $user->isDeletionPending()) {
            return;
        }
        $this->mailer->kept(new AccountDeletionKeptMail($user->getEmail()->value, $user->getLocale(), $companies));
    }
}
