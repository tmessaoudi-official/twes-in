<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * What the API writes itself about a company takes the company's wording: every printed document is rendered, every mail
 * the company's own life sends is written, and every « À vérifier » note is left on a record, through TextsInForce naming
 * the company. A mail the platform sends
 * in its own voice says so here, with why; a mailer added is classed when it is added.
 */
final class CompanyWordingTest extends TestCase
{
    /** The mails the platform writes in the installation's wording, each with why. */
    private const array INSTALLATION_VOICE = [
        'Identity/Infrastructure/Mail/SymfonyAccountDeletionMailer.php' => 'about a person\'s own account, in no company',
        'Identity/Infrastructure/Mail/SymfonyEmailChangeMailer.php' => 'about a person\'s own account, in no company',
        'Identity/Infrastructure/Mail/SymfonyPasswordResetMailer.php' => 'about a person\'s own account, in no company',
        'Identity/Infrastructure/Mail/SymfonySecurityNoticeMailer.php' => 'about a person\'s own account, in no company',
        'Tenancy/Infrastructure/Mail/SymfonySignupMailer.php' => 'before any company exists',
    ];

    public function testEveryPrintedDocumentIsRenderedInItsCompanysWording(): void
    {
        $templates = self::filesHolding("render('pdf/");
        self::assertGreaterThanOrEqual(5, \count($templates), 'the five printed documents, found by their render');
        foreach ($templates as $file => $source) {
            self::assertStringContainsString('$this->texts->for($company->getId(), fn (): string => $this->twig->render(\'pdf/', $source, $file);
        }
    }

    public function testEveryMailIsWrittenInItsCompanysWordingOrSaysWhyNot(): void
    {
        $mailers = [];
        foreach (self::sources() as $file => $source) {
            if (str_contains($source, 'new TemplatedEmail()')) {
                $mailers[$file] = $source;
            }
        }
        self::assertGreaterThanOrEqual(7, \count($mailers));
        foreach ($mailers as $file => $source) {
            $voice = self::INSTALLATION_VOICE[$file] ?? null;
            if (null !== $voice) {
                self::assertStringNotContainsString('TextsInForce', $source, "$file is written in its company's wording: strike it off the list");
                continue;
            }
            // Every mail built here is written in its company's wording.
            self::assertSame(
                substr_count($source, 'new TemplatedEmail()'),
                substr_count($source, '$this->texts->for($mail->companyId, '),
                "$file writes a mail outside its company's wording, or is not listed with why",
            );
        }
        self::assertSame([], array_values(array_diff(array_keys(self::INSTALLATION_VOICE), array_keys($mailers))), 'a mailer listed that is gone');
    }

    /**
     * A printed label the API writes itself, outside a template (a deposit's line, a late fee's), is the company's too. A
     * `format.*` text is no wording: it says how a language writes a day or a figure, and no company rewrites it.
     */
    public function testEveryPrintedLabelWrittenOutsideATemplateIsInItsCompanysWording(): void
    {
        $labels = 0;
        foreach (self::sources() as $file => $source) {
            $written = preg_match_all('/translator->trans\\(\'(?!format\\.)[^;]*\'pdf\', /', $source);
            $labels += (int) $written;
            self::assertSame((int) $written, preg_match_all('/texts->for\\(\\$company->getId\\(\\), fn \\(\\): string => \\$this->translator->trans\\(\'(?!format\\.)[^;]*\'pdf\', /', $source), "$file writes a printed label outside its company's wording");
        }
        self::assertGreaterThanOrEqual(4, $labels, 'the deposit lines and the late fee, found by the texts they read');
    }

    /**
     * The words of the « À vérifier » notes (`imports`) are written by the classes below, each called where a record is
     * marked: a call of one names the company, a job of the import worker once for all it writes.
     */
    public function testEveryCheckNoteIsWrittenInItsCompanysWording(): void
    {
        $writers = array_keys(self::filesHolding(" = 'imports';"));
        self::assertSame([
            'Fiscal/Infrastructure/Preset/TranslatedDoubtedNumbers.php',
            'ImportExport/Infrastructure/Import/SetAsideMarks.php',
            'Shared/Infrastructure/Contacts/KeptContactLines.php',
            'Shared/Infrastructure/Intl/LibPhoneNumbers.php',
        ], $writers, 'a class writing these words is called through the company it writes for: add how to the calls below');
        $calls = ['$this->doubted->markOn(', '$this->lines->line(', '$this->phones->kept('];
        // Reads only whether the phone is refused or doubted, on a record with no note to write in.
        $noNote = ['Settings/Application/ChangeSettings.php', 'Shared/Application/StoredContacts.php', 'Tenancy/Application/Company/ReviseCompanyProfile.php', 'Tenancy/Application/Establishment/ManageEstablishments.php'];
        $checked = 0;
        foreach (self::sources() as $file => $source) {
            foreach (\in_array($file, $noNote, true) ? [] : $calls as $call) {
                $asked = substr_count($source, $call);
                self::assertSame($asked, preg_match_all('/\$this->texts->for\([^,]+, fn \(\): \??\w+ => '.preg_quote($call, '/').'/', $source), "$file writes a check note outside its company's wording");
                $checked += $asked;
            }
        }
        self::assertGreaterThanOrEqual(7, $checked);
        self::assertStringContainsString('$this->texts->for($job->getCompany()->getId(), ', self::sources()['ImportExport/Infrastructure/Messenger/RunImportJob.php'], 'an import marks what it sets aside in its company\'s wording');
        foreach (array_keys(self::filesHolding('SetAsideMarks $marks')) as $file) {
            self::assertStringContainsString('/Infrastructure/Import/', $file, 'only an import, which its job runs, sets a cell aside');
        }
    }

    /** @return array<string, string> */
    private static function filesHolding(string $needle): array
    {
        return array_filter(self::sources(), static fn (string $source): bool => str_contains($source, $needle));
    }

    /** @return array<string, string> every PHP file of src/, by its path below src/ */
    private static function sources(): array
    {
        $root = \dirname(__DIR__, 2).'/src/';
        $sources = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                $sources[substr($file->getPathname(), \strlen($root))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($sources);

        return $sources;
    }
}
