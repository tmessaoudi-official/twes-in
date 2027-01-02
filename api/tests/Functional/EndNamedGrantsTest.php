<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tenancy\Application\Support\ManageSupportAccess;
use App\Tenancy\Domain\Model\SupportGrant;

/**
 * The statement `twes` runs before an older release starts again on this schema (scripts/onprem/lib/end-named-grants.sql):
 * that release knows no operator's name, so a grant naming one, or naming one since deleted, would open the company to
 * every operator. It ends each such grant still to come, as its owner would, journalled as the owner's end is, and
 * leaves every other grant as it stands.
 */
final class EndNamedGrantsTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    public function testEveryGrantNamingAnOperatorStillToComeIsEndedAndJournalledTheOthersLeftAsTheyStand(): void
    {
        $company = $this->createCompany('Acme');
        $owner = $this->createUser('owner@twes.local', self::PASSWORD, $company);
        $operator = $this->createUser('named@twes.local', self::PASSWORD, operator: true);
        $deleted = $this->createUser('gone@twes.local', self::PASSWORD, operator: true);
        $now = self::heldNow();

        $live = new SupportGrant($company, $owner, 24, $now, operator: $operator);
        $coming = new SupportGrant($company, $owner, 24, $now, operator: $operator);
        $forgotten = new SupportGrant($company, $owner, 24, $now, operator: $deleted);
        $unnamed = new SupportGrant($company, $owner, 24, $now);
        $ended = new SupportGrant($company, $owner, 24, $now, operator: $operator);
        $ended->end($owner, $now);
        $past = new SupportGrant($company, $owner, 24, $now, operator: $operator);
        foreach ([$live, $coming, $forgotten, $unnamed, $ended, $past] as $grant) {
            $this->em()->persist($grant);
        }
        $this->em()->flush();
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE support_grant SET starts_at = starts_at + interval '2 hours' WHERE id = ?", [$coming->getId()->toRfc4122()]);
        $db->executeStatement('UPDATE support_grant SET starts_at = ?, ends_at = ? WHERE id = ?', [
            $now->modify('-3 days')->format('Y-m-d H:i:s'),
            $now->modify('-1 day')->format('Y-m-d H:i:s'),
            $past->getId()->toRfc4122(),
        ]);
        $db->executeStatement('DELETE FROM "user" WHERE id = ?', [$deleted->getId()->toRfc4122()]);
        $endedAt = $db->fetchOne('SELECT ended_at FROM support_grant WHERE id = ?', [$ended->getId()->toRfc4122()]);
        $journalled = $db->fetchOne('SELECT COUNT(*) FROM audit_log');
        self::assertIsInt($journalled);

        $statement = file_get_contents(\dirname(__DIR__, 3).'/scripts/onprem/lib/end-named-grants.sql');
        self::assertIsString($statement);
        self::assertEquals(3, $db->fetchOne($statement));

        $state = static fn (SupportGrant $grant): mixed => $db->fetchOne('SELECT ended_at FROM support_grant WHERE id = ?', [$grant->getId()->toRfc4122()]);
        $stamp = $db->fetchOne("SELECT to_char(date_trunc('second', now() AT TIME ZONE 'UTC'), 'YYYY-MM-DD HH24:MI:SS') -- test-clock: the statement ends grants on the database's clock, the one twes runs it under, so its moment is read there");
        foreach ([$live, $coming, $forgotten] as $grant) {
            self::assertSame($stamp, $state($grant), 'A grant naming an operator, still to come, is ended now, in UTC.');
        }
        self::assertNull($state($unnamed), 'A grant naming no one reads the same to every release: left open.');
        self::assertSame($endedAt, $state($ended), 'A grant its owner ended keeps the moment it was ended.');
        self::assertNull($state($past), 'A grant past its end opens to no one under any release: left as it stands.');
        self::assertNull($db->fetchOne('SELECT ended_by_id FROM support_grant WHERE id = ?', [$live->getId()->toRfc4122()]), 'Ended by the installation, not a person.');

        $rows = $db->fetchAllAssociative('SELECT company_id, entity_type, entity_id, action, actor_user_id, changes, ip FROM audit_log ORDER BY entity_id');
        self::assertCount($journalled + 3, $rows);
        $written = array_values(array_filter($rows, static fn (array $row): bool => ManageSupportAccess::ENDED === $row['action'] && null === $row['actor_user_id']));
        self::assertCount(3, $written);
        $ids = \array_map(static fn (SupportGrant $grant): string => $grant->getId()->toRfc4122(), [$live, $coming, $forgotten]);
        sort($ids);
        self::assertSame($ids, \array_map(static fn (array $row): mixed => $row['entity_id'], $written));
        foreach ($written as $row) {
            self::assertSame($company->getId()->toRfc4122(), $row['company_id']);
            self::assertSame(ManageSupportAccess::ENTITY_TYPE, $row['entity_type']);
            self::assertIsString($row['changes']);
            self::assertSame(['fields' => ['endsAt']], json_decode($row['changes'], true), 'Field names only, as the owner\'s end writes them.');
            self::assertNull($row['ip']);
        }
    }
}
