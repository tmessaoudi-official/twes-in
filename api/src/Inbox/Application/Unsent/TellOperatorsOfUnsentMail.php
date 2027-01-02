<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application\Unsent;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Telling\AccountMail;
use App\Shared\Application\Telling\NotificationsTold;
use App\Shared\Application\Transactions;
use Symfony\Component\Uid\Uuid;

/**
 * Tells the operators, who can mend the mail server and send it again, that a mail to a person never left. A server
 * down fails every mail of the hour, so an operator is told each kind of mail of a person once until they read it.
 */
final readonly class TellOperatorsOfUnsentMail
{
    public const string MAIL_NOT_SENT = 'mail.not_sent';

    public function __construct(
        private UserRepository $users,
        private Notifications $notifications,
        private NotificationsTold $told,
        private Transactions $transactions,
    ) {
    }

    public function tell(Uuid $accountId, AccountMail $mail): void
    {
        $this->transactions->run(function () use ($accountId, $mail): void {
            // An account deleted since waits for no mail.
            $person = $this->users->ofId($accountId);
            if (null === $person) {
                return;
            }
            $about = ['person_id' => $accountId->toRfc4122(), 'mail' => $mail->value];
            $unread = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $this->told->toldOf(self::MAIL_NOT_SENT, null, $about, unread: true));
            foreach ($this->users->platformOperators() as $operator) {
                if (!\in_array($operator->getId()->toRfc4122(), $unread, true)) {
                    $this->notifications->publish(self::notice($operator, $person, $about));
                }
            }
        });
    }

    /** @param array<string, string> $about */
    private static function notice(User $operator, User $person, array $about): Notification
    {
        return new Notification('user:'.$operator->getId()->toRfc4122(), self::MAIL_NOT_SENT, [...$about, 'person' => $person->getDisplayName()]);
    }
}
