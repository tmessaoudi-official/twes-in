<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Application;

use App\Identity\Application\Password\NewPasswordPolicy;
use App\Identity\Application\Password\NewPasswordRefused;
use App\Tests\Support\FakeBreachedPasswordCheck;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

final class NewPasswordPolicyTest extends TestCase
{
    public function testAPasswordIsHeldToTheLengthTheOperatorSet(): void
    {
        $policy = new NewPasswordPolicy(new FakeBreachedPasswordCheck(false), 14);

        self::assertSame(14, $policy->minLength());
        self::assertFalse($policy->check(str_repeat('a', 14)));
        try {
            $policy->check(str_repeat('a', 13));
            self::fail('a password one character short of the length was accepted');
        } catch (NewPasswordRefused $refused) {
            self::assertSame(NewPasswordRefused::TOO_SHORT, $refused->reason);
            self::assertSame(14, $refused->min, 'the refusal names the length asked, so the screen can say it');
        }
    }

    public function testWithNoLengthSetItIsTheFloorOfTwelve(): void
    {
        $policy = new NewPasswordPolicy(new FakeBreachedPasswordCheck(false));

        self::assertSame(NewPasswordPolicy::MIN_LENGTH, $policy->minLength());
        self::assertSame(12, NewPasswordPolicy::MIN_LENGTH);
        self::assertFalse($policy->check(str_repeat('a', 12)));
    }

    public function testNoLengthBelowTheFloorIsTaken(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new NewPasswordPolicy(new FakeBreachedPasswordCheck(false), 11);
    }

    public function testTheLongestPasswordStaysTheSameWhateverTheLength(): void
    {
        $policy = new NewPasswordPolicy(new FakeBreachedPasswordCheck(false), 20);

        // Counted in bytes, as the hasher counts them: 2,048 « é » are taken, one more is refused as too long.
        self::assertFalse($policy->check(str_repeat('a', NewPasswordPolicy::MAX_LENGTH)));
        self::assertFalse($policy->check(str_repeat('é', 2048)));
        foreach ([str_repeat('a', NewPasswordPolicy::MAX_LENGTH + 1), str_repeat('é', 2049)] as $tooLong) {
            try {
                $policy->check($tooLong);
                self::fail('a password the hasher refuses was accepted');
            } catch (NewPasswordRefused $refused) {
                self::assertSame(NewPasswordRefused::TOO_LONG, $refused->reason);
            }
        }
    }

    public function testTheLongestPasswordIsTheOneTheHasherTakes(): void
    {
        self::assertSame(PasswordHasherInterface::MAX_PASSWORD_LENGTH, NewPasswordPolicy::MAX_LENGTH);
    }
}
