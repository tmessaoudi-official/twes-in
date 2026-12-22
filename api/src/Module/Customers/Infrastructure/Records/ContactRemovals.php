<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\Records;

use App\Records\Application\Merge\HolderMergedSince;
use App\Records\Application\Merge\MergeChanges;
use App\Records\Application\RemovalEffects;
use App\Records\Application\RemovalRestored;
use App\Records\Domain\Model\RecordRemoval;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * A customer has one main contact at most, which a unique index holds. Deleting it hands the role to the customer's next
 * contact, in the order the contacts are listed in (the main one, then by when each was added), one not deleted with
 * it; the contact deleted is copied as not the main one, so putting it back never meets the index. Both changes are
 * noted under the removal. Put back, the contact takes the role again where the one it went to still holds it, or where
 * the customer has none; one made the main contact since keeps it, and the answer says how many came back beside it.
 * A contact whose customer was merged into another since is not put back: the merge is undone first.
 */
final readonly class ContactRemovals implements RemovalEffects, RemovalRestored
{
    /** Contacts put back that were their customer's main one, and are not again: another was made the main one since. */
    public const string MAIN_CONTACT_KEPT = 'customers.main_contact_kept';

    private const string TABLE = 'contact';
    private const string COLUMN = 'is_primary';

    public function __construct(private Connection $connection, private MergeChanges $changes, private Effects $effects)
    {
    }

    public function subject(): string
    {
        return self::TABLE;
    }

    public function removing(Uuid $companyId, Uuid $removalId, array $ids): void
    {
        $going = array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids);
        $mains = [];
        $next = [];
        foreach ($this->lockedOfCustomers($companyId, 'SELECT customer_id FROM contact WHERE company_id = :company AND id = ANY(CAST(:ids AS uuid[])) AND is_primary', $going) as $customer => $contacts) {
            $staying = array_values(array_filter($contacts, static fn (array $contact): bool => !\in_array($contact['id'], $going, true)));
            foreach ($contacts as $contact) {
                if ($contact['main'] && \in_array($contact['id'], $going, true)) {
                    $mains[] = Uuid::fromString($contact['id']);
                }
            }
            if ([] !== $staying) {
                $next[$customer] = Uuid::fromString($staying[0]['id']);
            }
        }
        // The main one steps down first: the index never sees two.
        $this->changes->set($companyId, $removalId, self::TABLE, self::COLUMN, $mains, 'false');
        $this->changes->set($companyId, $removalId, self::TABLE, self::COLUMN, array_values($next), 'true');
    }

    public function restored(Company $company, RecordRemoval $removal, ?Uuid $actorUserId): void
    {
        if (RemovalKind::Delete !== $removal->getKind() || self::TABLE !== $removal->getSubject()) {
            return;
        }
        $companyId = $company->getId();
        $back = array_map(static fn (Uuid $id): string => $id->toRfc4122(), $removal->recordIds());
        if (false !== $this->connection->fetchOne(
            'SELECT 1 FROM contact c JOIN customer u ON u.id = c.customer_id AND u.company_id = c.company_id WHERE c.company_id = :company AND c.id = ANY(CAST(:ids AS uuid[])) AND u.merged_into_id IS NOT NULL LIMIT 1',
            ['company' => $companyId->toRfc4122(), 'ids' => self::array($back)],
        )) {
            throw new HolderMergedSince('customer');
        }
        $noted = $this->changes->noted($companyId, $removal->getId(), self::TABLE, self::COLUMN);
        $wereMain = array_keys(array_filter($noted, static fn (array $change, string $id): bool => 'true' === $change['from'] && 'false' === $change['to'] && \in_array($id, $back, true), \ARRAY_FILTER_USE_BOTH));
        if ([] === $wereMain) {
            return;
        }
        $handedTo = array_keys(array_filter($noted, static fn (array $change): bool => 'false' === $change['from'] && 'true' === $change['to']));
        $kept = 0;
        foreach ($this->lockedOfCustomers($companyId, 'SELECT customer_id FROM contact WHERE company_id = :company AND id = ANY(CAST(:ids AS uuid[]))', $wereMain) as $contacts) {
            $main = null;
            foreach ($contacts as $contact) {
                if ($contact['main']) {
                    $main = $contact['id'];
                }
            }
            foreach ($contacts as $contact) {
                if (!\in_array($contact['id'], $wereMain, true)) {
                    continue;
                }
                if (null !== $main && !\in_array($main, $handedTo, true)) {
                    ++$kept;
                    continue;
                }
                if (null !== $main) {
                    $this->mark($companyId, $main, false);
                }
                $this->mark($companyId, $contact['id'], true);
                $main = $contact['id'];
            }
        }
        if ($kept > 0) {
            $this->effects->said(new Effect(self::MAIN_CONTACT_KEPT, $removal->getId(), ['count' => $kept]));
        }
    }

    /**
     * The contacts of the customers the query names, locked in the order of their ids, so two restores never wait on each
     * other crosswise, then listed by customer in the order the screens list them: the main one first, then by when each
     * was added. A delete holds the contacts chosen before it comes here, so it can meet another writer crosswise: the
     * database then stops one of the two, which is answered as busy with nothing done.
     *
     * @param list<string> $ids
     *
     * @return array<string, list<array{id: string, main: bool}>> by customer
     */
    private function lockedOfCustomers(Uuid $companyId, string $customers, array $ids): array
    {
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT id::text AS id, customer_id::text AS customer, is_primary FROM contact WHERE company_id = :company AND customer_id IN (%s) ORDER BY id FOR UPDATE', $customers),
            ['company' => $companyId->toRfc4122(), 'ids' => self::array($ids)],
        );
        $listed = [];
        foreach ($rows as $row) {
            $listed[Rows::text($row['customer'])][] = ['id' => Rows::text($row['id']), 'main' => Rows::bool($row['is_primary'])];
        }
        foreach ($listed as &$contacts) {
            usort($contacts, static fn (array $one, array $other): int => [$other['main'], $one['id']] <=> [$one['main'], $other['id']]);
        }

        return $listed;
    }

    private function mark(Uuid $companyId, string $contactId, bool $main): void
    {
        // Versioned as any save is, so a form opened before answers as changed rather than saving over.
        $this->connection->executeStatement(
            'UPDATE contact SET is_primary = :main, version = version + 1 WHERE company_id = :company AND id = CAST(:id AS uuid)',
            ['company' => $companyId->toRfc4122(), 'id' => $contactId, 'main' => $main ? 'true' : 'false'],
        );
    }

    /** @param list<string> $ids */
    private static function array(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
