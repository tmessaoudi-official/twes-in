<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Two promises every write to an account keeps, read from the source since a forgotten one shows in no answer: the row
 * is read under its lock before anything is decided on it, or two requests at once each write over the other's; and
 * whatever ends every session of the account (a new password, a new security stamp, a deletion asked) also marks each
 * session's record ended, or the list of devices goes on showing them as signed in.
 */
final class AccountRowsTest extends TestCase
{
    private const string SOURCES = __DIR__.'/../../src';

    /** What writes only an account it has just made, which nobody else can hold yet. */
    private const array NEW_ACCOUNTS = [
        'Demo/Application/OpenSandboxCompany.php',
        'Tenancy/Application/Invitation/AcceptInvitation.php',
        'Tenancy/Application/Seed/SeedPlatform.php',
        'Tenancy/Application/Signup/CompleteSignup.php',
    ];

    public function testAnAccountIsReadUnderItsLockBeforeItIsWritten(): void
    {
        $writers = self::sourcesSaying('/->users->save\(/');
        self::assertGreaterThanOrEqual(15, \count($writers), 'some twenty classes write an account: fewer read means the call was renamed');

        self::assertSame([], self::without($writers, '/->users->lockedOfId\(/'), 'read the account with UserRepository::lockedOfId, inside the transaction, before deciding on it');
    }

    public function testWhateverEndsEverySessionMarksEachOneEnded(): void
    {
        $enders = self::sourcesSaying('/->(?:rotateSecurityStamp|setPasswordHash|requestDeletion)\(/');
        self::assertGreaterThanOrEqual(5, \count($enders), 'five classes end every session of an account: fewer read means a call was renamed');

        self::assertSame([], self::without($enders, '/->sessions->revokeEveryOf\(/'), 'call UserSessionRepository::revokeEveryOf in the same transaction');
        foreach ($enders as $path => $code) {
            if (\in_array($path, self::NEW_ACCOUNTS, true)) {
                continue;
            }
            self::assertSame(
                preg_match_all('/->(?:rotateSecurityStamp|setPasswordHash|requestDeletion)\(/', $code),
                preg_match_all('/->sessions->revokeEveryOf\(/', $code),
                "$path: each place ending every session marks them ended",
            );
        }
    }

    /**
     * @param array<string, string> $sources
     *
     * @return list<string> the paths, new accounts' left out, whose code lacks the pattern
     */
    private static function without(array $sources, string $pattern): array
    {
        $lacking = array_filter($sources, static fn (string $code): bool => 1 !== preg_match($pattern, $code));

        return array_values(array_diff(array_keys($lacking), self::NEW_ACCOUNTS));
    }

    /** @return array<string, string> each source file whose code matches, by its path under src/ */
    private static function sourcesSaying(string $pattern): array
    {
        $root = (string) realpath(self::SOURCES);
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (1 === preg_match($pattern, $code)) {
                $found[substr($file->getPathname(), \strlen($root) + 1)] = $code;
            }
        }
        ksort($found);

        return $found;
    }
}
