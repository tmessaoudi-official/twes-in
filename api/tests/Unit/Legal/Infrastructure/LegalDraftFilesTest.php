<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Legal\Infrastructure;

use App\Legal\Application\LegalDraft;
use App\Legal\Application\LegalSettings;
use App\Legal\Domain\ValueObject\LegalPage;
use App\Legal\Infrastructure\Drafts\LegalDraftFiles;
use App\Tests\Support\ArabicSignInNames;
use PHPUnit\Framework\TestCase;

final class LegalDraftFilesTest extends TestCase
{
    public function testEveryShippedDraftNamesAPageAndALanguageAndCookiesShipsInAllThree(): void
    {
        $drafts = (new LegalDraftFiles(__DIR__.'/../../../../resources/legal', \App\Tests\Support\ShippedLanguages::legal()))->all();

        $cookies = \array_map(
            static fn (LegalDraft $draft) => $draft->language,
            array_values(array_filter($drafts, static fn (LegalDraft $draft) => LegalPage::Cookies === $draft->page)),
        );
        self::assertEqualsCanonicalizing(\App\Tests\Support\ShippedLanguages::legal()->all(), $cookies);
        foreach ($drafts as $draft) {
            self::assertNotSame('', trim($draft->body), $draft->page->value.'.'.$draft->language->value.' is empty');
        }
    }

    public function testEveryPageShipsADraftInEveryLanguage(): void
    {
        $shipped = \array_map(
            static fn (LegalDraft $draft) => $draft->page->value.'.'.$draft->language->value,
            self::drafts(),
        );
        $expected = [];
        foreach (LegalPage::cases() as $page) {
            foreach (\App\Tests\Support\ShippedLanguages::legal()->all() as $language) {
                $expected[] = $page->value.'.'.$language->value;
            }
        }
        self::assertEqualsCanonicalizing($expected, $shipped);
    }

    /**
     * The reader's language prevails (§ 7), so the three versions of a page must say the same thing: the same headings
     * at the same levels, the same number of list items and the same facts filled in. A lawyer checks the words; this
     * catches a section or a fact dropped from one language.
     */
    public function testThePagesThreeLanguagesHaveTheSameShapeAndTheSameFacts(): void
    {
        $shapes = [];
        foreach (self::drafts() as $draft) {
            $shapes[$draft->page->value][$draft->language->value] = self::shapeOf($draft->body);
        }
        foreach ($shapes as $page => $byLanguage) {
            $french = $byLanguage['fr'] ?? null;
            foreach ($byLanguage as $language => $shape) {
                self::assertSame($french, $shape, $page.': '.$language.' differs from fr');
            }
        }
    }

    public function testEveryPlaceholderADraftNamesIsOneTheOperatorFillsIn(): void
    {
        $used = [];
        foreach (self::drafts() as $draft) {
            preg_match_all('/\{\{\s*([a-z][a-z_.]*)\s*\}\}/', $draft->body, $matches);
            foreach ($matches[1] as $placeholder) {
                $used[$placeholder] = true;
                self::assertContains($placeholder, LegalSettings::PLACEHOLDERS, $draft->page->value.'.'.$draft->language->value);
            }
        }
        // Every fact the operator can fill in is named by some page, or it is a setting nobody reads.
        self::assertEqualsCanonicalizing(LegalSettings::PLACEHOLDERS, array_keys($used));
    }

    /**
     * RGAA's statement names one of three statuses, totally, partially or not compliant, and only an audit may claim
     * the first two: until one is made the shipped statement says « non conforme », in every language.
     */
    public function testTheAccessibilityStatementSaysNotCompliantUntilAnAudit(): void
    {
        $status = ['fr' => 'non conforme', 'en' => 'not compliant', 'ar' => 'غير مطابق'];
        foreach (self::drafts() as $draft) {
            if (LegalPage::Accessibility !== $draft->page) {
                continue;
            }
            self::assertStringContainsString($status[$draft->language->value], $draft->body, 'accessibility.'.$draft->language->value);
            self::assertDoesNotMatchRegularExpression('/partiellement conforme|totalement conforme|partially compliant|fully compliant/i', $draft->body);
        }
    }

    /** Mon compte shows a person the address and the browser of each of their sessions: the page says they are kept. */
    public function testThePrivacyPageSaysTheAddressAndTheDeviceOfASessionAreKept(): void
    {
        $kept = ['fr' => ['adresse réseau', 'appareil'], 'en' => ['network address', 'device'], 'ar' => ['عنوان الشبكة', 'الجهاز']];
        foreach (self::drafts() as $draft) {
            if (LegalPage::Privacy !== $draft->page) {
                continue;
            }
            [$address, $device] = $kept[$draft->language->value];
            $collected = (preg_split('/^## /m', $draft->body) ?: [])[2] ?? '';
            self::assertNotSame([], preg_grep('/^- .*'.$address.'.*'.$device.'/u', explode("\n", $collected)) ?: [], 'privacy.'.$draft->language->value.': a line of what is collected names both');
        }
    }

    /** The cookie notice and the page it leads to name the same settings kept on the device, in the same words. */
    public function testTheCookiesPageNamesWhatTheDeviceKeepsAsTheNoticeDoes(): void
    {
        $checked = 0;
        foreach (self::drafts() as $draft) {
            if (LegalPage::Cookies !== $draft->page) {
                continue;
            }
            $language = $draft->language->value;
            $screens = (string) file_get_contents(\dirname(__DIR__, 5).'/web/public/i18n/'.$language.'.json');
            self::assertSame(1, preg_match('/\((?:caméra|camera|الكاميرا)[^)]*\)/u', $screens, $notice), "$language: the notice names the device's settings");
            self::assertStringContainsString($notice[0] ?? '', strstr($draft->body, "\n", true) ?: '', "cookies.$language");
            ++$checked;
        }
        self::assertSame(3, $checked);
    }

    /** A page sending the reader to another quotes the title the footer gives it, or the reader looks for one that is not there. */
    public function testAPageNamedInsideAnotherIsNamedByItsTitleOnTheScreens(): void
    {
        $named = 0;
        foreach (self::drafts() as $draft) {
            $language = $draft->language->value;
            $screens = json_decode((string) file_get_contents(\dirname(__DIR__, 5).'/web/public/i18n/'.$language.'.json'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($screens);
            $legal = $screens['legal'] ?? null;
            self::assertIsArray($legal);
            $titles = $legal['pages'] ?? null;
            self::assertIsArray($titles);
            preg_match_all('/«\s*([^»]*?)\s*»|"([^"]*)"/u', $draft->body, $quoted, \PREG_SET_ORDER);
            foreach ($quoted as $quote) {
                self::assertContains(end($quote), $titles, $draft->page->value.'.'.$language);
                ++$named;
            }
        }
        self::assertGreaterThan(15, $named);
    }

    public function testTheArabicPagesNameAPasskeyAndARecoveryCodeAsTheScreensDo(): void
    {
        $checked = 0;
        foreach (self::drafts() as $draft) {
            if ('ar' !== $draft->language->value) {
                continue;
            }
            self::assertNull(ArabicSignInNames::otherIn($draft->body), $draft->page->value.'.ar');
            ++$checked;
        }
        self::assertSame(\count(LegalPage::cases()), $checked);
    }

    /** @return list<LegalDraft> */
    private static function drafts(): array
    {
        return (new LegalDraftFiles(__DIR__.'/../../../../resources/legal', \App\Tests\Support\ShippedLanguages::legal()))->all();
    }

    /** @return array{headings: list<string>, items: int, facts: list<string>} */
    private static function shapeOf(string $body): array
    {
        preg_match_all('/^(#{1,6}) /m', $body, $headings);
        preg_match_all('/^\s*(?:[-*]|\d+\.) /m', $body, $items);
        preg_match_all('/\{\{\s*([a-z][a-z_.]*)\s*\}\}/', $body, $facts);
        $named = array_values(array_unique($facts[1]));
        sort($named);

        return ['headings' => $headings[1], 'items' => \count($items[0]), 'facts' => $named];
    }

    public function testAFileNamingNoPageOrLanguageIsRefusedRatherThanSkipped(): void
    {
        $directory = sys_get_temp_dir().'/legal-drafts-'.bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory.'/cookie.fr.md', 'typo in the page');
        try {
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage('cookie.fr.md');
            (new LegalDraftFiles($directory, \App\Tests\Support\ShippedLanguages::legal()))->all();
        } finally {
            unlink($directory.'/cookie.fr.md');
            rmdir($directory);
        }
    }
}
