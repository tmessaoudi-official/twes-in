<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Identity\Infrastructure\Account\EmailChangeToMail;
use App\Identity\Infrastructure\Password\PasswordResetAsked;
use App\Inbox\Infrastructure\Mail\UnsentMail;
use App\Shared\Application\Telling\MailsAnAccount;
use App\Tenancy\Infrastructure\Invitation\InvitationToMail;
use App\Tenancy\Infrastructure\Signup\SignupAsked;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A mail the worker gives up on is said to somebody who can act on it. The mails travel on `async`: each message there
 * says whose account it mails, which the operators are told when it never leaves, or is listed here with who learns it.
 */
final class UnsentMailsToldTest extends TestCase
{
    private const array TOLD_OTHERWISE = [
        InvitationToMail::class => 'to an address no account may hold yet: « À surveiller » shows it to whoever may invite',
        EmailChangeToMail::class => 'to an address perhaps no account holds: whoever asked is on the screen waiting for the code, which says to ask again; the operators read its count',
        PasswordResetAsked::class => 'an address typed by anyone: whether an account holds it is said to nobody; the operators read its count',
        SignupAsked::class => 'an address typed by anyone, with no account yet; the operators read its count',
        UnsentMail::class => 'no mail: the notice of one that never left, which the bell alone tells',
    ];

    public function testEveryQueuedMailTheWorkerGivesUpOnIsToldToSomebody(): void
    {
        $told = $otherwise = $silent = [];
        foreach (self::queued() as $message) {
            if (is_a($message, MailsAnAccount::class, true)) {
                $told[] = $message;
            } elseif (isset(self::TOLD_OTHERWISE[$message])) {
                $otherwise[] = $message;
            } else {
                $silent[] = $message;
            }
        }

        self::assertSame([], $silent, 'nobody learns that these never left: implement MailsAnAccount, or list them with who does');
        self::assertGreaterThanOrEqual(5, \count($told), 'the mails to an account were found');
        self::assertEqualsCanonicalizing(array_keys(self::TOLD_OTHERWISE), $otherwise, 'one listed is no longer queued, or now says whose it is: strike it off');
    }

    /** @return list<string> the classes routed to the mails' transport */
    private static function queued(): array
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 2).'/config/packages/messenger.yaml');
        self::assertIsArray($config);
        $framework = $config['framework'] ?? null;
        self::assertIsArray($framework);
        $messenger = $framework['messenger'] ?? null;
        self::assertIsArray($messenger);
        $routing = $messenger['routing'] ?? null;
        self::assertIsArray($routing);
        $queued = [];
        foreach ($routing as $message => $transport) {
            if ('async' === $transport) {
                $queued[] = (string) $message;
            }
        }

        return $queued;
    }
}
