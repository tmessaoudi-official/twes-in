<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Application\SecretCipher;
use App\Identity\Infrastructure\Console\CheckMfaKeyCommand;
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

    public function testTheConsoleKnowsIt(): void
    {
        $application = new Application(static::$kernel ?? throw new \LogicException('kernel not booted'));

        self::assertSame('app:keys:check-mfa', $application->find('app:keys:check-mfa')->getName());
    }

    /** Over the suite's own connection: the owner's is another one, which sees nothing of a transaction never committed. */
    private function check(): CommandTester
    {
        $tester = new CommandTester(new CheckMfaKeyCommand($this->em()->getConnection(), static::getContainer()->get(SecretCipher::class)));
        $tester->execute([], ['interactive' => false]);

        return $tester;
    }
}
