<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\Records;

use App\Module\Customers\Application\CustomerMergeSettings;
use App\Records\Application\Merge\MergeActor;
use App\Records\Application\Merge\MergeChanges;
use App\Records\Application\Merge\MergeEffects;
use App\Records\Application\Merge\MergeRefused;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * A customer has one main contact at most, so the contacts that move to the customer kept bring no second one: the
 * kept customer's own stays the main one, or, where it has none, the first merged away customer's, in the order chosen.
 * The others are noted under the merge, so undoing it makes each the main contact of its customer again; where that takes
 * the kept customer's away, the next merge's takes its place, as if the one undone had never been. Where the
 * company chose `customer.merge_main_contact` « refuse », customers of which more than one has a main contact are not
 * merged at all, until one main contact is left among them.
 */
final readonly class CustomerMerges implements MergeEffects
{
    /** More than one of the customers holds a main contact, which the company chose to refuse a merge over. */
    public const string MAIN_CONTACTS = 'main_contacts';

    public function __construct(private Connection $connection, private MergeChanges $changes, private ReadSetting $settings, private CompanyRepository $companies)
    {
    }

    public function subject(): string
    {
        return 'customer';
    }

    /**
     * Which main contact stays depends on the customer kept, said once merged; whether the company refuses the merge
     * does not: each customer holding a main contact says it, whichever is kept.
     */
    public function previewing(Uuid $companyId, array $ids, MergeActor $actor): array
    {
        $main = $this->mainContacts($companyId, $ids);
        if (\count($main) < 2 || !$this->refusedWhileBothHaveOne($companyId)) {
            return [];
        }

        return \array_map(static fn (): array => [['kind' => self::MAIN_CONTACTS, 'params' => []]], $main);
    }

    public function refusing(Uuid $companyId, Uuid $keptId, array $mergedIds, MergeActor $actor): void
    {
        $this->refuseWhileBothHaveOne($companyId, $this->mainContacts($companyId, [$keptId, ...$mergedIds]));
    }

    public function holding(Uuid $companyId, Uuid $keptId, array $mergedIds): void
    {
        // A contact is written under its customer's row, which the merge holds: nothing comes before it.
    }

    public function merging(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, MergeActor $actor, \DateTimeImmutable $at): void
    {
        $main = $this->mainContacts($companyId, [$keptId, ...$mergedIds]);
        $this->refuseWhileBothHaveOne($companyId, $main);
        $staying = $main[$keptId->toRfc4122()] ?? null;
        $demoted = [];
        foreach ($mergedIds as $mergedId) {
            $contact = $main[$mergedId->toRfc4122()] ?? null;
            if (null === $contact) {
                continue;
            }
            if (null === $staying) {
                $staying = $contact;
                continue;
            }
            $demoted[] = Uuid::fromString($contact);
        }
        $this->changes->set($companyId, $mergeId, 'contact', 'is_primary', $demoted, 'false');
    }

    /**
     * A contact that takes back the role the merge took from it finds nobody holding it at its customer: one that came
     * from the same customer and was made the kept one's main contact since steps down first, or the unique index would
     * refuse the whole undo. Where the main contact of the customer kept goes back with this merge, the first of those the
     * other merges made step down is the main one there.
     */
    public function beforeUnmerging(Uuid $companyId, Uuid $mergeId, Uuid $keptId): void
    {
        $homes = \array_map(static fn (array $change): ?string => $change['from'], $this->changes->noted($companyId, $mergeId, 'contact', 'customer_id'));
        $leaving = $this->mainContacts($companyId, [$keptId])[$keptId->toRfc4122()] ?? null;
        foreach (array_keys($this->changes->noted($companyId, $mergeId, 'contact', 'is_primary')) as $main) {
            $beside = array_keys(array_filter($homes, static fn (?string $home, string $contact): bool => $contact !== $main && $home === ($homes[$main] ?? null), \ARRAY_FILTER_USE_BOTH));
            // Only where the main one is still there to take the role back, not deleted nor made the main one again since.
            $this->connection->executeStatement(
                'UPDATE contact c SET is_primary = false, version = c.version + 1 WHERE c.company_id = :company AND c.customer_id = :kept AND c.id = ANY(CAST(:beside AS uuid[])) AND c.is_primary AND EXISTS (SELECT 1 FROM contact m WHERE m.id = CAST(:main AS uuid) AND m.company_id = c.company_id AND m.customer_id = c.customer_id AND NOT m.is_primary)',
                ['company' => $companyId->toRfc4122(), 'kept' => $keptId->toRfc4122(), 'beside' => '{'.implode(',', $beside).'}', 'main' => $main],
            );
        }
        $next = null === $leaving || !isset($homes[$leaving]) ? null : $this->changes->takenByOthers($companyId, $mergeId, $keptId, 'contact', 'customer_id', 'is_primary', 'true')[0] ?? null;
        if (null !== $next) {
            // One main contact at a time: the one leaving steps down here, noted, and is its own customer's once it is back.
            $this->changes->set($companyId, $mergeId, 'contact', 'is_primary', [Uuid::fromString((string) $leaving)], 'false');
            $this->connection->executeStatement(
                'UPDATE contact SET is_primary = true, version = version + 1 WHERE company_id = :company AND id = CAST(:next AS uuid)',
                ['company' => $companyId->toRfc4122(), 'next' => $next],
            );
        }
    }

    public function unmerging(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, ?Uuid $actorUserId, \DateTimeImmutable $at): void
    {
        // Undoing the merge puts each contact back, main or not, with every link it noted.
    }

    /**
     * @param array<string, string> $main each customer's main contact
     *
     * @throws MergeRefused
     */
    private function refuseWhileBothHaveOne(Uuid $companyId, array $main): void
    {
        if (\count($main) > 1 && $this->refusedWhileBothHaveOne($companyId)) {
            throw new MergeRefused(self::MAIN_CONTACTS, 'More than one of these customers has a main contact, and the company chose not to merge them so: leave one main contact among them first.');
        }
    }

    private function refusedWhileBothHaveOne(Uuid $companyId): bool
    {
        $company = $this->companies->ofId($companyId) ?? throw new \LogicException('A merge acts for a company that exists.');

        return CustomerMergeSettings::REFUSE_WHILE_BOTH_HAVE_ONE === $this->settings->text(new SettingContext($company), CustomerMergeSettings::MAIN_CONTACT);
    }

    /**
     * @param list<Uuid> $customerIds
     *
     * @return array<string, string> each customer's main contact, by customer
     */
    private function mainContacts(Uuid $companyId, array $customerIds): array
    {
        $main = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT customer_id::text AS customer, id::text AS contact FROM contact WHERE company_id = :company AND customer_id = ANY(CAST(:customers AS uuid[])) AND is_primary',
            ['company' => $companyId->toRfc4122(), 'customers' => '{'.implode(',', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $customerIds)).'}'],
        ) as $row) {
            if (!\is_string($row['customer']) || !\is_string($row['contact'])) {
                throw new \LogicException('A contact and its customer read as ids.');
            }
            $main[$row['customer']] = $row['contact'];
        }

        return $main;
    }
}
