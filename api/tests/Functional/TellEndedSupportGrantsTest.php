<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\Model\User;
use App\Tenancy\Application\Support\ManageSupportAccess;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Model\SupportGrant;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A support grant the installation ended on its way back to an older release (scripts/onprem/lib/end-named-grants.sql) is
 * told to the company's owners at the next start of a release that has the words, once, with why.
 */
final class TellEndedSupportGrantsTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';

    public function testTheOwnersAreToldOnceOfEachGrantTheInstallationEnded(): void
    {
        $company = $this->createCompany('Acme');
        $owner = $this->createUser('owner@twes.local', self::PASSWORD, $company, ['*'], Role::OWNER);
        $partner = $this->createUser('partner@twes.local', self::PASSWORD);
        $role = $this->em()->getRepository(Role::class)->findOneBy(['company' => $company, 'name' => Role::OWNER]);
        self::assertNotNull($role);
        $this->em()->persist(new Membership($partner, $company, $role, self::heldNow()));
        $this->createUser('clerk@twes.local', self::PASSWORD, $company, ['company.read'], Role::MEMBER);
        $operator = $this->createUser('named@twes.local', self::PASSWORD, operator: true);
        $deleted = $this->createUser('gone@twes.local', self::PASSWORD, operator: true);
        $now = self::heldNow();
        $live = new SupportGrant($company, $owner, 24, $now, operator: $operator);
        $forgotten = new SupportGrant($company, $owner, 72, $now, operator: $deleted);
        $byTheOwner = new SupportGrant($company, $owner, 24, $now, operator: $operator);
        foreach ([$live, $forgotten, $byTheOwner] as $grant) {
            $this->em()->persist($grant);
        }
        $this->em()->flush();
        $this->login('owner@twes.local', self::PASSWORD);
        $db = $this->em()->getConnection();
        $db->executeStatement('UPDATE support_grant SET ended_at = ?, ended_by_id = ? WHERE id = ?', [$now->format('Y-m-d H:i:s'), $owner->getId()->toRfc4122(), $byTheOwner->getId()->toRfc4122()]);
        $db->executeStatement('DELETE FROM "user" WHERE id = ?', [$deleted->getId()->toRfc4122()]);

        self::assertSame('', $this->told(), 'nothing the installation ended: nobody is told');

        $statement = file_get_contents(\dirname(__DIR__, 3).'/scripts/onprem/lib/end-named-grants.sql');
        self::assertIsString($statement);
        self::assertEquals(2, $db->fetchOne($statement));

        self::assertStringContainsString('2 support grants', $this->told());
        self::assertSame('', $this->told(), 'every start runs it: nobody is told twice');

        $until = static fn (SupportGrant $grant): string => $grant->getEndsAt()->setTimezone(new \DateTimeZone('Africa/Tunis'))->format('Y-m-d H:i');
        $said = [
            ['company' => 'Acme', 'cause' => 'installation', 'operator' => $operator->getDisplayName(), 'until' => $until($live)],
            ['company' => 'Acme', 'cause' => 'installation_unnamed', 'operator' => null, 'until' => $until($forgotten)],
        ];
        self::assertEqualsCanonicalizing([[$owner->getId()->toRfc4122(), $said], [$partner->getId()->toRfc4122(), $said]], $this->inboxes($owner, $partner));
        self::assertSame(4, $db->fetchOne('SELECT count(*) FROM inbox_item WHERE type = ?', [ManageSupportAccess::ENDED]), 'the owners alone, as the company chose');
    }

    /** What the command printed, run as every start of the release runs it. */
    private function told(): string
    {
        self::assertNotNull(static::$kernel);
        $tester = new CommandTester(new Application(static::$kernel)->find('app:support-access:tell-ended'));
        self::assertSame(0, $tester->execute([]));

        return trim($tester->getDisplay());
    }

    /** @return list<array{string, list<mixed>}> each person's notices, in the order their grants were made */
    private function inboxes(User ...$people): array
    {
        return \array_map(function (User $person): array {
            $rows = $this->em()->getConnection()->fetchFirstColumn("SELECT payload FROM inbox_item WHERE type = ? AND recipient_id = ? ORDER BY payload->>'until'", [ManageSupportAccess::ENDED, $person->getId()->toRfc4122()]);

            return [$person->getId()->toRfc4122(), \array_map(static fn (mixed $row): mixed => json_decode(\is_string($row) ? $row : '', true), $rows)];
        }, array_values($people));
    }
}
