<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\Steps\ExportWhileRecording;
use App\Tests\Functional\ApiTestCase;

/**
 * A list's file is read a page at a time while people go on working: it holds the list as it stood when the file was
 * begun, each row once. The journal is the list anything anyone does adds to; every list's file is made the same way
 * (`OneMoment`, held by RunImportJob::write).
 */
final class ExportRaceTest extends ApiTestCase
{
    private const int ENTRIES = 3000;

    public function testAFileMadeWhilePeopleWorkHoldsEachRowOnce(): void
    {
        $company = $this->createCompany('Quincaillerie');
        $owner = $this->createUser('owner-'.bin2hex(random_bytes(6)).'@twes.local', 'password-1234', $company);
        $this->em()->getConnection()->executeStatement(
            "INSERT INTO audit_log (id, company_id, entity_type, entity_id, action, actor_user_id, changes, at) SELECT gen_random_uuid(), :company, 'customer', gen_random_uuid(), 'customer.created', :actor, '{}', CAST(:at AS timestamp) - n * interval '1 second' FROM generate_series(1, :entries) AS n",
            ['company' => $company->getId()->toRfc4122(), 'actor' => $owner->getId()->toRfc4122(), 'at' => self::apiNow('-1 hour'), 'entries' => self::ENTRIES],
        );

        $outcomes = Race::run(ExportWhileRecording::class, 2, ['company' => $company->getId()->toRfc4122(), 'actor' => $owner->getId()->toRfc4122(), 'recordingMs' => 5000]);

        $said = implode("\n", \array_map(static fn (Outcome $outcome): string => Outcome::OK === $outcome->kind ? 'ok' : $outcome->describe(), $outcomes));
        self::assertSame([Outcome::OK, Outcome::OK], [$outcomes[0]->kind, $outcomes[1]->kind], $said);
        self::assertGreaterThan(0, $outcomes[1]->value, 'entries were recorded meanwhile');
        $lines = \array_slice(explode("\n", trim(Rows::text($outcomes[0]->value))), 1);
        self::assertCount(\count($lines), array_unique($lines), 'an entry written twice');
        self::assertCount(self::ENTRIES, array_filter($lines, static fn (string $line): bool => str_contains($line, 'customer.created')), 'every entry there before the file was begun');
    }
}
