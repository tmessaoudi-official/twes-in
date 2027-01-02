<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Infrastructure\Mail\SecurityNoticeToMail;
use App\Inbox\Infrastructure\Mail\NotificationToMail;
use App\Tenancy\Infrastructure\Mail\CompanyDecisionToMail;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * A mail to an account the worker gave up sending: the operators, who can mend the mail server and send it again, are
 * told whose it was and what it said, in their notifications, since a mail about it would meet the same server.
 */
final class UnsentMailToldTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    public function testTheOperatorsAreToldWhoseMailNeverLeftOnceUntilTheyReadIt(): void
    {
        $company = $this->createCompany('Acme');
        $owner = $this->createUser('owner@twes.local', self::PASSWORD, $company)->getId()->toRfc4122();
        $operator = $this->createUser('op@twes.local', self::PASSWORD, operator: true)->getId()->toRfc4122();
        $this->login('op@twes.local', self::PASSWORD);
        $security = new SecurityNoticeToMail($owner, 'password_changed');
        $decision = new CompanyDecisionToMail($company->getId()->toRfc4122(), $owner, 'approved', null);

        $this->failed($security, 1);
        self::assertSame([], $this->told(), 'a mail the worker will try again is not given up');

        $this->failed($security, 3);
        $this->failed($security, 3);
        $this->failed($decision, 3);
        $this->failed(new NotificationToMail($owner, $company->getId()->toRfc4122(), 'stock.low', []), 3);
        $person = ['person' => 'Owner', 'person_id' => $owner];
        self::assertEqualsCanonicalizing([
            [$operator, ['mail' => 'security_notice', ...$person]],
            [$operator, ['mail' => 'company_decision', ...$person]],
            [$operator, ['mail' => 'notification', ...$person]],
        ], $this->told(), 'each kind of mail of a person once, however many of it failed');
        self::assertSame([], array_filter($this->queued(), static fn (object $message): bool => $message instanceof NotificationToMail), 'told by the bell alone');

        $this->postJson('/api/me/notifications/read-all', null);
        self::assertResponseIsSuccessful();
        $this->failed($security, 3);
        self::assertCount(4, $this->told(), 'one read is told again when it happens again');
    }

    public function testAMailToAnAccountGoneSinceTellsNobody(): void
    {
        $this->createUser('op@twes.local', self::PASSWORD, operator: true);
        $this->login('op@twes.local', self::PASSWORD);

        $this->failed(new SecurityNoticeToMail('0199a1b2-0000-7000-8000-000000000001', 'password_changed'), 3);

        self::assertSame([], $this->told());
    }

    /** What the worker says when a message fails: its retry listener decides from the envelope's redelivery count. */
    private function failed(object $message, int $retries): void
    {
        static::getContainer()->get(EventDispatcherInterface::class)->dispatch(new WorkerMessageFailedEvent(
            new Envelope($message, [new ReceivedStamp('async'), new RedeliveryStamp($retries)]),
            'async',
            new \RuntimeException('The mail server is unreachable.'),
        ));
        $this->deliverQueued();
    }

    /** @return list<array{string, array<mixed>}> */
    private function told(): array
    {
        return \array_map(static function (array $row): array {
            self::assertIsString($row['recipient_id']);
            self::assertIsString($row['payload']);
            $payload = json_decode($row['payload'], true);
            self::assertIsArray($payload);
            ksort($payload);

            return [$row['recipient_id'], $payload];
        }, $this->em()->getConnection()->fetchAllAssociative("SELECT recipient_id, payload FROM inbox_item WHERE type = 'mail.not_sent'"));
    }
}
