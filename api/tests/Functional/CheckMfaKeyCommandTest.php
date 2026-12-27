<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Infrastructure\Mfa\SodiumSecretCipher;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A lost computer brought back with a master key from before a rotation: the authenticators do not open, and it is said
 * before the application starts rather than by each person's refused sign-in.
 */
final class CheckMfaKeyCommandTest extends ApiTestCase
{
    private const string ANOTHER = 'AgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgI=';
    private const string PASSWORD = 'correct horse battery staple';

    public function testEverySecretOpeningWithTheKeyPasses(): void
    {
        $this->createUser('enrolled@twes.local', self::PASSWORD, authenticator: true);
        $this->createUser('none@twes.local', self::PASSWORD);

        $tester = $this->check();

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('(1 stored)', $tester->getDisplay());
    }

    public function testAnotherKeysSecretIsCountedTheOneWaitingAsWell(): void
    {
        $this->createUser('kept@twes.local', self::PASSWORD, authenticator: true);
        $this->createUser('lost@twes.local', self::PASSWORD, authenticator: true);
        $sealed = (new SodiumSecretCipher(self::ANOTHER))->encrypt(self::AUTHENTICATOR_SECRET);
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE "user" SET totp_secret = ? WHERE email = ?', [$sealed, 'lost@twes.local']);
        $connection->executeStatement('UPDATE "user" SET totp_replacement_secret = ? WHERE email = ?', [$sealed, 'kept@twes.local']);

        $tester = $this->check();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('2 of 3 authenticator secrets do not open', $tester->getDisplay());
        self::assertStringNotContainsString($sealed, $tester->getDisplay());
    }

    private function check(): CommandTester
    {
        $application = new Application(static::$kernel ?? throw new \LogicException('kernel not booted'));
        $tester = new CommandTester($application->find('app:keys:check-mfa'));
        $tester->execute([], ['interactive' => false]);

        return $tester;
    }
}
