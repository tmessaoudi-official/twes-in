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
 * The worker's part of a deletion's mail: written to the account's address and in its language and formats as they are
 * when it is sent. An account whose deletion was taken back meanwhile, or that is already gone, is mailed nothing.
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
}
