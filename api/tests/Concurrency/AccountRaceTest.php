<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Identity\Application\Mfa\LastSecondFactor;
use App\Identity\Domain\Model\Passkey;
use App\Identity\Domain\Model\User;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\Steps\RefuseAWrongPassword;
use App\Tests\Concurrency\Support\Steps\RemoveOnePasskey;
use App\Tests\Functional\ApiTestCase;

/**
 * What is decided on an account's own row while others decide on it too. Whoever counts on it, or refuses by what the
 * account holds, reads the row under its lock (`UserRepository::lockedOfId`) before deciding: reading it without turns
 * each of these red.
 */
final class AccountRaceTest extends ApiTestCase
{
    private const int REFUSALS = 6;

    public function testWrongPasswordsFromSeveralAddressesAtOnceAreAllCounted(): void
    {
        $user = $this->account();

        $outcomes = Race::run(RefuseAWrongPassword::class, self::REFUSALS, ['user' => $user->getId()->toRfc4122()]);

        foreach ($outcomes as $outcome) {
            self::assertSame(Outcome::OK, $outcome->kind, $outcome->describe());
        }
        self::assertSame(self::REFUSALS, $this->number('SELECT failed_login_count FROM "user" WHERE id = ?', $user), 'each refusal counted once against the account');
        self::assertSame(self::REFUSALS, $this->number('SELECT count(*) FROM password_address_lock WHERE user_id = ?', $user), 'and once against its address');
    }

    /** An operator always carries a second factor: with no authenticator app, its last passkey stays. */
    public function testTheLastTwoPasskeysRemovedAtOnceLeaveOne(): void
    {
        $user = $this->account(operator: true);
        $passkeys = [];
        foreach (['Téléphone', 'Ordinateur'] as $name) {
            $passkey = new Passkey($user, bin2hex(random_bytes(16)), '{}', $name, self::heldNow());
            $this->em()->persist($passkey);
            $passkeys[] = $passkey->getId()->toRfc4122();
        }
        $this->em()->flush();

        $outcomes = Race::run(RemoveOnePasskey::class, 2, ['user' => $user->getId()->toRfc4122(), 'passkeys' => $passkeys]);

        $said = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        $kinds = \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes);
        sort($kinds);
        self::assertSame([Outcome::ERROR, Outcome::OK], $kinds, $said);
        self::assertStringContainsString(LastSecondFactor::class, $said, 'the second is refused as the last factor');
        self::assertSame(1, $this->number('SELECT count(*) FROM passkey WHERE user_id = ?', $user), 'the account keeps one factor');
    }

    /** The stress database outlives a case: every case reads an account of its own. */
    private function account(bool $operator = false): User
    {
        return $this->createUser('race-'.bin2hex(random_bytes(6)).'@twes.local', 'password-1234', operator: $operator, authenticator: false);
    }

    private function number(string $sql, User $user): int
    {
        return Rows::int($this->em()->getConnection()->fetchOne($sql, [$user->getId()->toRfc4122()]));
    }
}
