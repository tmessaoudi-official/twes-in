<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application;

use App\Identity\Domain\Repository\UserRepository;
use App\Inbox\Domain\Model\InboxItem;
use App\Inbox\Domain\Repository\InboxRepository;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The notification centre behind the `Notifications` port (docs/SPEC.md § 7, 2026-09-13). A `user:` channel keeps
 * one row for that user; a `company:` channel keeps one row for each member of that company at this moment. The
 * rows are written first and the bell rings once the unit writing them commits (`NotificationSignals`), so a page that
 * was closed, or a ring that never arrived, still finds the notification in the centre, and a screen hearing it reads
 * rows that are there. What happens to the company itself goes to the members its reach takes in, as the company
 * chose (`NotificationReaches`), and rings each of them alone unless every member is told, so no other member's page
 * hears it; such a kind is published to its company, never to a member of it one by one, so that choice is the only
 * one deciding. A `user:` notification about one of the user's companies keeps that company,
 * which is where its kind is counted and chosen; a type no context declared is refused before anything is written.
 * Each row's reader is then queued its mail, unless the kind is mailed on its own by its context. A person whose
 * account was deleted after the notification was raised is told nothing; any other unknown recipient is a contradiction.
 */
final readonly class InboxNotifications implements Notifications
{
    private const string CHANNEL = '/^(user|company):([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/D';

    public function __construct(
        private UserRepository $users,
        private CompanyRepository $companies,
        private MembershipRepository $memberships,
        private InboxRepository $inbox,
        private NotificationSignals $signals,
        private ClockInterface $clock,
        private NotificationKinds $kinds,
        private NotificationMailQueue $mails,
        private DeletedAccounts $deleted,
        private NotificationReaches $reaches,
    ) {
    }

    public function publish(Notification $notification): void
    {
        if (1 !== preg_match(self::CHANNEL, $notification->channel, $match)) {
            throw new \InvalidArgumentException(\sprintf('A notification channel is "user:<uuid>" or "company:<uuid>", "%s" given.', $notification->channel));
        }

        $kind = $this->kinds->get($notification->type);
        if (null === $kind) {
            throw new \LogicException(\sprintf('No context declares the notification kind %s: declare it with DeclaresNotificationKinds.', $notification->type));
        }

        $id = Uuid::fromString($match[2]);
        $now = $this->clock->now();

        $reach = null;
        if ('user' === $match[1]) {
            if (null !== $kind->reach && null !== $notification->companyId) {
                throw new \LogicException(\sprintf('The notification kind %s is told to whom its company chose: publish it to the company, not to its members one by one.', $notification->type));
            }
            $user = $this->users->ofId($id);
            if (null === $user && $this->deleted->wasDeleted($id)) {
                return;
            }
            $user ??= throw new \LogicException(\sprintf('A notification was published to user %s, who does not exist.', $id->toRfc4122()));
            $about = null === $notification->companyId ? null : ($this->companies->ofId(Uuid::fromString($notification->companyId))
                ?? throw new \LogicException(\sprintf('A notification was about company %s, which does not exist.', $notification->companyId)));
            $items = [new InboxItem($user, $about, $notification->type, $notification->payload, $now)];
        } else {
            $company = $this->companies->ofId($id)
                ?? throw new \LogicException(\sprintf('A notification was published to company %s, which does not exist.', $id->toRfc4122()));
            $reach = null === $kind->reach ? null : $this->reaches->of($company)($kind);
            // The member whose act this tells of already knows it: a bell and a mail about it would be noise to them.
            $told = array_filter(
                $this->memberships->ofCompany($id),
                static fn (Membership $membership): bool => $membership->getUser()->getId()->toRfc4122() !== $notification->actorId
                    && (null === $reach || $reach->reaches($membership->getRole()->getName())),
            );
            $items = array_map(
                static fn (Membership $membership) => new InboxItem($membership->getUser(), $company, $notification->type, $notification->payload, $now),
                array_values($told),
            );
        }

        $this->inbox->add(...$items);

        $ring = ['type' => $notification->type, 'payload' => $notification->payload];
        if (null !== $reach && NotificationReach::Everyone !== $reach) {
            // The company's channel reaches every member with the company open: only those told hear it.
            foreach ($items as $item) {
                $this->signals->ring('user:'.$item->getRecipient()->getId()->toRfc4122(), $ring);
            }
        } else {
            $this->signals->ring($notification->channel, $ring);
        }

        if ($kind->mailed) {
            foreach ($items as $item) {
                $this->mails->queue($item->getRecipient()->getId(), $item->getCompany()?->getId(), $notification->type, $notification->payload);
            }
        }
    }
}
