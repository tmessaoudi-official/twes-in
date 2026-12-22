<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Inbox;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\ValueObject\Email;
use App\Inbox\Domain\Repository\InboxRepository;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\RealtimePublisher;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Member\RemoveMember;
use App\Tests\Support\RecordingRealtimePublisher;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The real transaction, the real notification centre and the real stage together: a notification said inside a unit
 * of work rings its bell once the outermost unit commits, so a screen hearing it reads rows that are there; one rolled
 * back rings nothing; one said outside any unit, as the scheduled runs and the worker say theirs, rings at once.
 */
final class NotificationSignalsAfterCommitTest extends KernelTestCase
{
    private RecordingRealtimePublisher $publisher;
    private Transactions $transactions;
    private Notifications $notifications;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->publisher = new RecordingRealtimePublisher();
        static::getContainer()->set(RealtimePublisher::class, $this->publisher);
        $this->transactions = static::getContainer()->get(Transactions::class);
        $this->notifications = static::getContainer()->get(Notifications::class);
        $this->user = new User(Email::fromString('rung@twes.test'), 'Rung', 'fr', new \DateTimeImmutable());
        static::getContainer()->get(UserRepository::class)->save($this->user);
    }

    public function testANotificationRolledBackWithItsUnitRingsNothingAndKeepsNoRow(): void
    {
        try {
            $this->transactions->run(function (): never {
                $this->notifications->publish($this->removed());
                throw new \DomainException('refused');
            });
        } catch (\DomainException) {
            // the refusal is the point
        }

        self::assertSame([], $this->publisher->pushed);
        self::assertSame(0, static::getContainer()->get(InboxRepository::class)->unreadCountFor($this->user->getId()));
    }

    public function testANotificationRingsOnceTheOutermostUnitCommits(): void
    {
        $this->transactions->run(function (): void {
            $this->transactions->run(fn () => $this->notifications->publish($this->removed()));
            self::assertSame([], $this->publisher->pushed, 'the inner unit is not the commit');
            $this->notifications->publish($this->removed());
            self::assertSame([], $this->publisher->pushed, 'nothing rings before the commit');
        });

        self::assertSame(['membership.removed', 'membership.removed'], array_column(array_column($this->publisher->pushed, 'data'), 'type'));
        self::assertSame('user:'.$this->user->getId()->toRfc4122(), $this->publisher->last()['channel']);
    }

    /** The bell of a notification whose row an inner unit took back with it stays silent, the outer unit's rings. */
    public function testAnInnerUnitRolledBackRingsNothingWhileTheOuterOneDoes(): void
    {
        $this->transactions->run(function (): void {
            $this->notifications->publish($this->removed());
            try {
                $this->transactions->run(function (): never {
                    $this->notifications->publish($this->removed());
                    throw new \DomainException('refused');
                });
            } catch (\DomainException) {
                // the outer unit goes on without it
            }
        });

        self::assertCount(1, $this->publisher->pushed);
        self::assertSame(1, static::getContainer()->get(InboxRepository::class)->unreadCountFor($this->user->getId()));
    }

    public function testANotificationSaidOutsideAnyUnitRingsAtOnce(): void
    {
        $this->notifications->publish($this->removed());

        self::assertCount(1, $this->publisher->pushed);
    }

    public function testAUnitAfterAFailedOneStillRings(): void
    {
        try {
            $this->transactions->run(function (): never {
                $this->notifications->publish($this->removed());
                throw new \DomainException('refused');
            });
        } catch (\DomainException) {
            // the refusal is the point
        }
        $this->transactions->run(fn () => $this->notifications->publish($this->removed()));

        self::assertCount(1, $this->publisher->pushed);
    }

    private function removed(): Notification
    {
        return new Notification('user:'.$this->user->getId()->toRfc4122(), RemoveMember::REMOVED, ['company' => 'Acme']);
    }
}
