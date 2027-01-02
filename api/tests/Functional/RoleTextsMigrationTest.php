<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Texts\Domain\Model\TextOverride;
use App\Texts\Domain\ValueObject\TextAddress;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261222013600;
use DoctrineMigrations\Version20261223220000;
use Psr\Log\NullLogger;

/**
 * The roles' names the invitation read moved among the mails' texts: what was worded over one of them follows it, the
 * installation's as a company's, and a name already worded there keeps the wording it has.
 */
final class RoleTextsMigrationTest extends ApiTestCase
{
    public function testAWordingOfARolesNameFollowsItAmongTheMails(): void
    {
        $company = $this->createCompany('Acme');
        $now = new \DateTimeImmutable('2026-12-02 10:00:00');
        $this->em()->persist(new TextOverride(null, new TextAddress('fr', 'roles', 'owner'), 'patron', 'propriétaire', $now));
        $this->em()->persist(new TextOverride($company, new TextAddress('fr', 'roles', 'admin'), 'gérant', 'administrateur', $now));
        $this->em()->persist(new TextOverride($company, new TextAddress('fr', 'roles', 'member'), 'ancien mot', 'membre', $now));
        $this->em()->persist(new TextOverride($company, new TextAddress('fr', 'emails', 'roles.member'), 'équipier', 'membre', $now));
        $this->em()->flush();

        $this->migrate(up: true);
        $this->migrate(up: true);

        self::assertSame([
            'emails roles.admin gérant',
            'emails roles.member équipier',
            'emails roles.owner patron',
            'roles admin gérant',
            'roles member ancien mot',
            'roles owner patron',
        ], $this->wordings(), 'each follows its text but where one is already in force, a second run changing nothing, and stays where the release before reads it');

        // Its column is there already, as the next migration leaves it.
        require_once \dirname(__DIR__, 2).'/migrations/Version20261223220000.php';
        $marking = new Version20261223220000($this->em()->getConnection(), new NullLogger());
        $marking->up(new Schema());
        $this->em()->getConnection()->executeStatement($marking->getSql()[1]->getStatement());
        self::assertSame(
            ['emails roles.admin', 'emails roles.owner'],
            $this->em()->getConnection()->fetchFirstColumn("SELECT domain || ' ' || text_key FROM text_override WHERE copied_from = 'roles' ORDER BY text_key"),
            'the copies say so, and the name worded among the mails stays its own',
        );

        $this->migrate(up: false);

        self::assertSame(['emails roles.member équipier', 'roles admin gérant', 'roles member ancien mot', 'roles owner patron'], $this->wordings(), 'down() leaves the release before what it reads, and no copy');
    }

    /** @return list<string> */
    private function wordings(): array
    {
        $rows = $this->em()->getConnection()->fetchFirstColumn("SELECT domain || ' ' || text_key || ' ' || value FROM text_override WHERE domain IN ('roles', 'emails') ORDER BY domain, text_key");

        return \array_map(static fn (mixed $row): string => \is_string($row) ? $row : self::fail('a wording is a text'), $rows);
    }

    private function migrate(bool $up): void
    {
        // Doctrine loads migrations from their directory, not the autoloader.
        require_once \dirname(__DIR__, 2).'/migrations/Version20261222013600.php';
        $connection = $this->em()->getConnection();
        $migration = new Version20261222013600($connection, new NullLogger());
        if ($up) {
            $migration->up(new Schema());
        } else {
            $migration->down(new Schema());
        }
        foreach ($migration->getSql() as $query) {
            self::assertSame([], $query->getParameters());
            $connection->executeStatement($query->getStatement());
        }
    }
}
