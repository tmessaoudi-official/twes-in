<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Inbox\Application;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Inbox\Application\DeclaresNotificationKinds;
use App\Inbox\Application\DeletedAccounts;
use App\Inbox\Application\InboxNotifications;
use App\Inbox\Application\MailedApart;
use App\Inbox\Application\NotificationAudience;
use App\Inbox\Application\NotificationKind;
use App\Inbox\Application\NotificationKinds;
use App\Inbox\Application\NotificationReach;
use App\Inbox\Application\NotificationReaches;
use App\Inbox\Application\NotificationReachSettings;
use App\Inbox\Infrastructure\Realtime\StagedNotificationSignals;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Application\Notification;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tests\Support\InMemoryCompanies;
use App\Tests\Support\InMemoryInbox;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\InMemoryUsers;
use App\Tests\Support\RecordingNotificationMailQueue;
use App\Tests\Support\RecordingRealtimePublisher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

/**
 * Publishing keeps one row per recipient and then pushes (docs/SPEC.md § 7, 2026-09-13): the row is the truth,
 * the push is how an open page hears about it without asking.
 */
#[CoversClass(InboxNotifications::class)]
final class InboxNotificationsTest extends TestCase
{
    private InMemoryUsers $users;
    private InMemoryCompanies $companies;
    private InMemoryMemberships $memberships;
    private InMemoryInbox $inbox;
    private RecordingRealtimePublisher $realtime;
    private RecordingNotificationMailQueue $mails;
    private InMemorySettings $settings;

    /** @var list<string> the accounts the journal says were deleted */
    private array $deleted = [];

    protected function setUp(): void
    {
        $this->users = new InMemoryUsers();
        $this->companies = new InMemoryCompanies();
        $this->memberships = new InMemoryMemberships();
        $this->inbox = new InMemoryInbox();
        $this->realtime = new RecordingRealtimePublisher();
        $this->mails = new RecordingNotificationMailQueue();
        $this->settings = new InMemorySettings();
    }

    public function testAPersonalChannelKeepsOneRowForThatUser(): void
    {
        $user = $this->user('amel@twes.local');

        $this->notifications()->publish(new Notification('user:'.$user->getId()->toRfc4122(), 'membership.added', ['company' => 'Acme']));

        self::assertCount(1, $this->inbox->items);
        $item = $this->inbox->items[0];
        self::assertSame($user, $item->getRecipient());
        self::assertNull($item->getCompany());
        self::assertSame('membership.added', $item->getType());
        self::assertSame(['company' => 'Acme'], $item->getPayload());
        self::assertEquals(new \DateTimeImmutable('2026-09-13 10:00:00'), $item->getCreatedAt());
        self::assertFalse($item->isRead());
    }

    public function testACompanyChannelKeepsOneRowPerMemberOfThatCompanyOnly(): void
    {
        $acme = $this->company('Acme');
        $other = $this->company('Other');
        $amel = $this->member('amel@twes.local', $acme);
        $sami = $this->member('sami@twes.local', $acme);
        $this->member('outsider@twes.local', $other);

        $this->notifications()->publish(new Notification('company:'.$acme->getId()->toRfc4122(), 'invitation.accepted', ['display_name' => 'Nour']));

        $recipients = \array_map(static fn ($item) => $item->getRecipient(), $this->inbox->items);
        self::assertSame([$amel, $sami], $recipients);
        self::assertSame(\array_map(static fn (User $member): string => 'user:'.$member->getId()->toRfc4122(), [$amel, $sami]), array_column($this->realtime->pushed, 'channel'), 'each member told, wherever they work');
        foreach ($this->inbox->items as $item) {
            self::assertSame($acme, $item->getCompany());
        }
    }

    public function testAKindToldToTheOwnersAtItsDefaultReachesThemAloneAndRingsEachOne(): void
    {
        $acme = $this->company('Acme');
        $owner = $this->member('owner@twes.local', $acme, Role::OWNER);
        $this->member('admin@twes.local', $acme, Role::ADMIN);
        $this->member('clerk@twes.local', $acme);

        $this->notifications()->publish(new Notification('company:'.$acme->getId()->toRfc4122(), 'subscription.set', ['company' => 'Acme']));

        self::assertSame([$owner], \array_map(static fn ($item) => $item->getRecipient(), $this->inbox->items));
        // The company's channel would ring every member's bell for a row only the owners have.
        self::assertSame(['user:'.$owner->getId()->toRfc4122()], array_column($this->realtime->pushed, 'channel'));
    }

    public function testTheCompanyWidensWhoIsToldOfAKind(): void
    {
        $acme = $this->company('Acme');
        $owner = $this->member('owner@twes.local', $acme, Role::OWNER);
        $admin = $this->member('admin@twes.local', $acme, Role::ADMIN);
        $clerk = $this->member('clerk@twes.local', $acme);
        $this->settings->save(new Setting(SettingAddress::company($acme), NotificationReachSettings::PREFIX.'subscription.set', NotificationReach::OwnersAndAdmins->value, new \DateTimeImmutable()));

        $this->notifications()->publish(new Notification('company:'.$acme->getId()->toRfc4122(), 'subscription.set', ['company' => 'Acme']));
        self::assertSame([$owner, $admin], \array_map(static fn ($item) => $item->getRecipient(), $this->inbox->items));

        $this->settings->save(new Setting(SettingAddress::company($acme), NotificationReachSettings::PREFIX.'subscription.set', NotificationReach::Everyone->value, new \DateTimeImmutable()));
        $this->inbox->items = [];
        $this->realtime->pushed = [];
        $this->notifications()->publish(new Notification('company:'.$acme->getId()->toRfc4122(), 'subscription.set', ['company' => 'Acme']));
        self::assertSame([$owner, $admin, $clerk], \array_map(static fn ($item) => $item->getRecipient(), $this->inbox->items));
        // A member working in another company hears no channel of this one, and their switcher counts it all the same.
        self::assertSame(\array_map(static fn (User $member): string => 'user:'.$member->getId()->toRfc4122(), [$owner, $admin, $clerk]), array_column($this->realtime->pushed, 'channel'));
    }

    public function testTheCompanyNarrowsAKindToldToEveryone(): void
    {
        $acme = $this->company('Acme');
        $owner = $this->member('owner@twes.local', $acme, Role::OWNER);
        $this->member('clerk@twes.local', $acme);
        $this->settings->save(new Setting(SettingAddress::company($acme), NotificationReachSettings::PREFIX.'invitation.accepted', NotificationReach::Owners->value, new \DateTimeImmutable()));

        $this->notifications()->publish(new Notification('company:'.$acme->getId()->toRfc4122(), 'invitation.accepted', ['display_name' => 'Nour']));

        self::assertSame([$owner], \array_map(static fn ($item) => $item->getRecipient(), $this->inbox->items));
    }

    public function testAKindWithAReachIsNeverPublishedToItsMembersOneByOne(): void
    {
        $acme = $this->company('Acme');
        $clerk = $this->member('clerk@twes.local', $acme);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('subscription.set');
        $this->notifications()->publish(new Notification('user:'.$clerk->getId()->toRfc4122(), 'subscription.set', ['company' => 'Acme'], $acme->getId()->toRfc4122()));
    }

    public function testThePushCarriesTheTypeAndPayloadOnTheSameChannelAfterTheRowsAreWritten(): void
    {
        $user = $this->user('amel@twes.local');
        $channel = 'user:'.$user->getId()->toRfc4122();
        $rowsAtPush = null;
        $this->realtime->onPush = function () use (&$rowsAtPush): void {
            $rowsAtPush = \count($this->inbox->items);
        };

        $this->notifications()->publish(new Notification($channel, 'membership.added', ['company' => 'Acme']));

        self::assertSame([['channel' => $channel, 'data' => ['type' => 'membership.added', 'payload' => ['company' => 'Acme']]]], $this->realtime->pushed);
        self::assertSame(1, $rowsAtPush, 'the row exists before anybody is told about it');
    }

    /** @return iterable<string, array{string}> */
    public static function malformedChannels(): iterable
    {
        yield 'no kind' => [Uuid::v7()->toRfc4122()];
        yield 'unknown kind' => ['team:'.Uuid::v7()->toRfc4122()];
        yield 'not a uuid' => ['user:42'];
        yield 'trailing text' => ['user:'.Uuid::v7()->toRfc4122().':x'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedChannels')]
    public function testAChannelOfNeitherShapeIsAProgrammingErrorAndNothingIsWritten(string $channel): void
    {
        try {
            $this->notifications()->publish(new Notification($channel, 'membership.added'));
            self::fail('a malformed channel is refused');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame([], $this->inbox->items);
        self::assertSame([], $this->realtime->pushed);
    }

    public function testAPersonalChannelNamingItsCompanyKeepsItOnTheRow(): void
    {
        $acme = $this->company('Acme');
        $amel = $this->member('amel@twes.local', $acme);

        $this->notifications()->publish(new Notification('user:'.$amel->getId()->toRfc4122(), 'stock.low', ['product' => 'Vis'], $acme->getId()->toRfc4122()));

        self::assertSame($acme, $this->inbox->items[0]->getCompany(), 'the news is about that company, so it is counted and chosen there');
    }

    public function testATypeNoContextDeclaredIsAProgrammingErrorAndNothingIsWritten(): void
    {
        $user = $this->user('amel@twes.local');

        try {
            $this->notifications()->publish(new Notification('user:'.$user->getId()->toRfc4122(), 'membership.removed'));
            self::fail('an undeclared type is refused');
        } catch (\LogicException $refused) {
            self::assertStringContainsString('membership.removed', $refused->getMessage());
        }

        self::assertSame([], $this->inbox->items);
        self::assertSame([], $this->realtime->pushed);
    }

    public function testEveryoneAMailedKindIsToldIsQueuedItsMailAboutThatCompany(): void
    {
        $acme = $this->company('Acme');
        $amel = $this->member('amel@twes.local', $acme);
        $sami = $this->member('sami@twes.local', $acme);
        $acmeId = $acme->getId()->toRfc4122();

        $this->notifications()->publish(new Notification('company:'.$acmeId, 'invitation.accepted', ['display_name' => 'Nour']));
        $this->notifications()->publish(new Notification('user:'.$amel->getId()->toRfc4122(), 'stock.low', ['product' => 'Vis'], $acmeId));

        self::assertSame([
            [$amel->getId()->toRfc4122(), $acmeId, 'invitation.accepted', ['display_name' => 'Nour']],
            [$sami->getId()->toRfc4122(), $acmeId, 'invitation.accepted', ['display_name' => 'Nour']],
            [$amel->getId()->toRfc4122(), $acmeId, 'stock.low', ['product' => 'Vis']],
        ], $this->mails->queued);
    }

    public function testAKindMailedApartQueuesNoMail(): void
    {
        $user = $this->user('amel@twes.local');

        $this->notifications()->publish(new Notification('user:'.$user->getId()->toRfc4122(), 'membership.added', ['company' => 'Acme']));

        self::assertCount(1, $this->inbox->items, 'it is still told in the centre');
        self::assertSame([], $this->mails->queued);
    }

    public function testAnUnknownRecipientIsAContradictionNotASilentDrop(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('who does not exist');

        $this->notifications()->publish(new Notification('user:'.Uuid::v7()->toRfc4122(), 'membership.added'));
    }

    public function testAPersonWhoseAccountWasDeletedSinceIsToldNothing(): void
    {
        $gone = Uuid::v7();
        $this->deleted[] = $gone->toRfc4122();

        $this->notifications()->publish(new Notification('user:'.$gone->toRfc4122(), 'membership.added'));

        self::assertSame([], $this->inbox->items);
        self::assertSame([], $this->realtime->pushed);
        self::assertSame([], $this->mails->queued);
    }

    public function testAnUnknownCompanyIsAContradictionNotASilentDrop(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('was published to company');

        $this->notifications()->publish(new Notification('company:'.Uuid::v7()->toRfc4122(), 'invitation.accepted'));
    }

    private function notifications(): InboxNotifications
    {
        $kinds = new NotificationKinds([new readonly class implements DeclaresNotificationKinds {
            public function notificationKinds(): array
            {
                return [
                    new NotificationKind('membership.added', NotificationAudience::Personal, mailed: false, apart: MailedApart::OwnMail),
                    new NotificationKind('invitation.accepted', NotificationAudience::Company, reach: NotificationReach::Everyone),
                    new NotificationKind('subscription.set', NotificationAudience::Company, reach: NotificationReach::Owners),
                    new NotificationKind('stock.low', NotificationAudience::Company),
                ];
            }
        }]);

        $deleted = new readonly class($this->deleted) implements DeletedAccounts {
            /** @param list<string> $ids */
            public function __construct(private array $ids)
            {
            }

            public function wasDeleted(Uuid $userId): bool
            {
                return \in_array($userId->toRfc4122(), $this->ids, true);
            }
        };

        $reaches = new NotificationReaches(new ReadSetting(new ResolveSettings(new SettingCatalog([new NotificationReachSettings()]), $this->settings)), $kinds);

        return new InboxNotifications($this->users, $this->companies, $this->memberships, $this->inbox, new StagedNotificationSignals($this->realtime), new MockClock('2026-09-13 10:00:00'), $kinds, $this->mails, $deleted, $reaches);
    }

    private function user(string $email): User
    {
        $user = new User(Email::fromString($email), ucfirst(strtok($email, '@') ?: 'User'), 'fr', new \DateTimeImmutable());
        $this->users->save($user);

        return $user;
    }

    private function company(string $name): Company
    {
        $company = new Company($name, 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->companies->save($company);

        return $company;
    }

    private function member(string $email, Company $company, string $role = Role::MEMBER): User
    {
        $user = $this->user($email);
        $this->memberships->save(new Membership($user, $company, new Role($role, ['company.read'], $company, new \DateTimeImmutable()), new \DateTimeImmutable()));

        return $user;
    }
}
