<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `make operator-code` and the staging check read an authenticator's code from the console, never from a snippet of PHP
 * in a shell string, which no check read and which went on calling what a class no longer took. The code is the one
 * the API checks against its clock, and a code about to expire, or one in a step already spent, is waited out.
 */
final class AuthenticatorCodeCommandTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Twenty seconds into a step: ten left.
        self::mockTime(new \DateTimeImmutable('2026-12-09 10:00:20', new \DateTimeZone('UTC')));
    }

    public function testItPrintsTheCodeTheApiChecksNowAndHowLongItLives(): void
    {
        $plain = $this->code(['secret' => self::AUTHENTICATOR_SECRET]);
        self::assertSame(Command::SUCCESS, $plain->getStatusCode(), $plain->getDisplay());
        self::assertSame(self::authenticatorCode(), trim($plain->getDisplay()));

        $said = $this->code(['secret' => self::AUTHENTICATOR_SECRET, '--say-left' => true]);
        self::assertSame(self::authenticatorCode().'  (valid 10s)', trim($said->getDisplay()));
        self::assertSame('2026-12-09 10:00:20', self::apiNow(), 'nothing was waited for');
    }

    public function testACodeLivingTooLittleIsWaitedOut(): void
    {
        $kept = $this->code(['secret' => self::AUTHENTICATOR_SECRET, '--min-left' => '10', '--say-left' => true]);
        self::assertSame(self::authenticatorCode().'  (valid 10s)', trim($kept->getDisplay()), 'ten seconds are enough');

        $waited = $this->code(['secret' => self::AUTHENTICATOR_SECRET, '--min-left' => '12', '--say-left' => true]);
        self::assertSame('2026-12-09 10:00:30', self::apiNow(), 'the next step began');
        self::assertSame(self::authenticatorCode().'  (valid 30s)', trim($waited->getDisplay()));
        self::assertSame('waiting 10s for the next code', trim($waited->getErrorOutput()));
        self::assertSame('', $kept->getErrorOutput(), 'nothing said when nothing was waited for');
    }

    public function testTheNextStepIsAlwaysOneNoCodeWasTakenIn(): void
    {
        $first = $this->code(['secret' => self::AUTHENTICATOR_SECRET, '--next-step' => true]);
        self::assertSame('2026-12-09 10:00:30', self::apiNow());
        self::assertSame(self::authenticatorCode(), trim($first->getDisplay()));

        // Asked again at once, in the step the first code was taken in, it waits for the one after.
        $second = $this->code(['secret' => self::AUTHENTICATOR_SECRET, '--next-step' => true]);
        self::assertSame('2026-12-09 10:01:00', self::apiNow());
        self::assertNotSame(trim($first->getDisplay()), trim($second->getDisplay()));
    }

    public function testAnAskItCannotReadIsRefused(): void
    {
        self::assertSame(Command::INVALID, $this->code(['secret' => ''])->getStatusCode(), 'no secret');
        self::assertSame(Command::INVALID, $this->code(['secret' => self::AUTHENTICATOR_SECRET, '--min-left' => '31'])->getStatusCode(), 'longer than a step');
        self::assertSame(Command::INVALID, $this->code(['secret' => self::AUTHENTICATOR_SECRET, '--min-left' => 'soon'])->getStatusCode(), 'not seconds');
    }

    /** @param array<string, string|bool> $arguments */
    private function code(array $arguments): CommandTester
    {
        $tester = new CommandTester(new Application(static::$kernel ?? throw new \LogicException('kernel not booted'))->find('app:mfa:code'));
        // The wait is said on the error stream, so a script reading the code reads the code alone.
        $tester->execute($arguments, ['capture_stderr_separately' => true]);

        return $tester;
    }
}
