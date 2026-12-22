<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Shared\Infrastructure\Mail\MailSubject;
use App\Tests\Support\ShippedLanguages;
use PHPUnit\Framework\TestCase;

/**
 * A mail's subject holds no markup, so a typed value that reads the other way than the mail's language is kept whole by
 * Unicode's own marks, and one that reads the same way stays as it was typed.
 */
final class MailSubjectTest extends TestCase
{
    public function testAValueReadingTheOtherWayThanTheMailIsKeptWhole(): void
    {
        $subject = new MailSubject(ShippedLanguages::catalogue());

        self::assertSame("\u{2068}Atelier S.A.R.L.\u{2069}", $subject->typed('Atelier S.A.R.L.', 'ar'));
        self::assertSame("\u{2068}شركة الأمل\u{2069}", $subject->typed('شركة الأمل', 'fr'));
        self::assertSame("\u{2068}شركة Acme\u{2069}", $subject->typed('شركة Acme', 'ar'), 'a name in both scripts');

        self::assertSame('شركة الأمل', $subject->typed('شركة الأمل', 'ar'));
        self::assertSame('Atelier S.A.R.L.', $subject->typed('Atelier S.A.R.L.', 'en'));
        self::assertSame('1984', $subject->typed('1984', 'ar'), 'figures read the same in both');
    }

    /** Every subject a mail is sent with writes a typed value through it: a mailer that forgets shows only in Arabic. */
    public function testEveryMailerWritesItsSubjectsTypedValuesThroughIt(): void
    {
        $mailers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 4).'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !str_contains($source = (string) file_get_contents($file->getPathname()), 'new TemplatedEmail()')) {
                continue;
            }
            $mailers[] = $file->getFilename();
            // `['%product%' => $this->productName]`, and the notification's `.' · '.$mail->companyName`.
            self::assertDoesNotMatchRegularExpression('/(?:\'%(?:product|company|name)%\' => |\' · \'\.)\$(?!this->subjects->typed\()/', $source, $file->getFilename().' writes a typed value bare in a subject');
            self::assertStringContainsString('$this->subjects->typed(', $source, $file->getFilename());
        }
        self::assertGreaterThanOrEqual(7, \count($mailers), 'the mailers are found, so an empty set cannot pass');
    }
}
