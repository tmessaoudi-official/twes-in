<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Session;

use App\Identity\Application\Session\SessionChanges;
use App\Identity\Domain\Model\Passkey;
use App\Identity\Domain\Model\RecoveryCodeEntry;
use App\Identity\Domain\Model\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Uid\Uuid;

/**
 * Says to a person's open screens that their second factors moved: an authenticator put in force, replaced or taken
 * away, a passkey added, removed or renamed, the sign-in by passkey alone switched, a recovery code spent or the set
 * written again. « Mon compte » counts them and warns before the last one goes, so a tab left open on the old ones
 * warned of nothing. Read from what is flushed, so a new way of changing one is said with no call to remember; a key's
 * use at a sign-in and a secret sealed again under another key change nothing a screen shows.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final readonly class FactorsSaid
{
    private const array OF_THE_ACCOUNT = ['totpConfirmedAt', 'passkeySignIn'];
    private const array OF_A_PASSKEY = ['name', 'discoverable', 'host'];

    public function __construct(private SessionChanges $session)
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $work = $event->getObjectManager()->getUnitOfWork();
        $moved = [];
        foreach ([...$work->getScheduledEntityInsertions(), ...$work->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof Passkey || $entity instanceof RecoveryCodeEntry) {
                $moved[] = $entity->getUser();
            }
        }
        foreach ($work->getScheduledEntityUpdates() as $entity) {
            $fields = array_keys($work->getEntityChangeSet($entity));
            if ($entity instanceof User && [] !== array_intersect(self::OF_THE_ACCOUNT, $fields)) {
                $moved[] = $entity;
            } elseif ($entity instanceof Passkey && [] !== array_intersect(self::OF_A_PASSKEY, $fields)) {
                $moved[] = $entity->getUser();
            }
        }
        foreach (array_unique(\array_map(static fn (User $user): string => $user->getId()->toRfc4122(), $moved)) as $id) {
            $this->session->said(Uuid::fromString($id), SessionChanges::FACTORS);
        }
    }
}
