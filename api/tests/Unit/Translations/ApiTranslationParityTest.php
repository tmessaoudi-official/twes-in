<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Translations;

use App\Tests\Support\ArabicSignInNames;
use App\Tests\Support\ShippedLanguages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** What the API prints or mails exists in every language it speaks, key for key (the SPA's own parity test covers its files). */
final class ApiTranslationParityTest extends TestCase
{
    private const string DIRECTORY = __DIR__.'/../../../translations';

    /** The interface's languages mail, the documents' print: the catalogue says which, and each needs every key. */
    public function testEveryDomainHasTheSameKeysInEveryLanguageTheCatalogueShips(): void
    {
        $languages = ShippedLanguages::catalogue();
        $domains = \array_map(static fn (string $path): string => basename($path, '.fr.yaml'), glob(self::DIRECTORY.'/*.fr.yaml') ?: []);
        self::assertContains('pdf', $domains);
        self::assertSame('fr', $languages->default());

        foreach ($domains as $domain) {
            foreach (array_unique([...$languages->interface(), ...$languages->documents()]) as $language) {
                self::assertFileExists(self::DIRECTORY."/$domain.$language.yaml");
                self::assertSame(self::keys("$domain.fr.yaml"), self::keys("$domain.$language.yaml"), "$domain.$language");
            }
        }
    }

    /** One value, one label: a customer reads the same code on a quote, its delivery note, its invoice and its statement. */
    public function testTheCustomersCodeIsLabelledAlikeOnEveryDocument(): void
    {
        foreach (ShippedLanguages::catalogue()->documents() as $language) {
            $pdf = Yaml::parseFile(self::DIRECTORY."/pdf.$language.yaml");
            self::assertIsArray($pdf);
            $labels = [];
            foreach (['delivery_note' => 'customer_number', 'invoice' => 'customer_number', 'quote' => 'customer_number', 'statement' => 'number'] as $document => $key) {
                $label = \is_array($pdf[$document] ?? null) ? $pdf[$document][$key] ?? null : null;
                self::assertIsString($label, "$language: $document");
                $labels[$document] = $label;
            }
            self::assertCount(1, array_unique($labels), "$language: ".implode(', ', $labels));
        }
    }

    /** An English text quotes with “ ”, as the screens do (i18n-parity.spec.ts): « » are the French marks. */
    public function testEnglishQuotesTheEnglishWay(): void
    {
        $french = [];
        foreach (glob(self::DIRECTORY.'/*.en.yaml') ?: [] as $path) {
            $node = Yaml::parseFile($path);
            self::assertIsArray($node, $path);
            array_walk_recursive($node, static function (mixed $text) use (&$french): void {
                if (\is_string($text) && 1 === preg_match('/[«»]/u', $text)) {
                    $french[] = $text;
                }
            });
        }

        self::assertSame([], $french);
    }

    /**
     * Every key a printed document names exists in its domain, or the document prints the key itself: a statement once
     * printed « company.currency » beside its period. The templates name their domain through `t`, which Symfony's own
     * `debug:translation` cannot follow, so this reads `t` as the `pdf` domain each template sets it to.
     */
    public function testEveryKeyAPrintedDocumentNamesExistsInItsDomain(): void
    {
        $missing = [];
        $found = 0;
        foreach (glob(__DIR__.'/../../../templates/pdf/*.twig') ?: [] as $template) {
            preg_match_all("/'([\\w.]+)'\\|trans(?:_typed)?\\(.*?,\\s*(t|'\\w+'),\\s*locale\\)/", (string) file_get_contents($template), $calls, \PREG_SET_ORDER);
            foreach ($calls as [, $key, $domain]) {
                ++$found;
                $domain = 't' === $domain ? 'pdf' : trim($domain, "'");
                if (!\in_array($key, self::keys("$domain.fr.yaml"), true)) {
                    $missing[] = basename($template).": $domain $key";
                }
            }
        }

        self::assertGreaterThan(100, $found, 'the keys the templates name are found, so an empty set cannot pass');
        self::assertSame([], $missing);
    }

    /**
     * French holds « : » to its word with a no-break space and « ; ? ! » with a narrow one, and « » hold what they
     * quote the same way, so a printed line or a mail never starts with a mark (audit 2026-10-06, N-b).
     */
    public function testFrenchPunctuationIsHeldToItsWordByTheRightNoBreakSpace(): void
    {
        $loose = [];
        foreach (glob(self::DIRECTORY.'/*.fr.yaml') ?: [] as $path) {
            $node = Yaml::parseFile($path);
            self::assertIsArray($node, $path);
            array_walk_recursive($node, static function (mixed $text) use (&$loose): void {
                if (\is_string($text) && 1 === preg_match('/(?<=\S)[ \x{00A0}][;?!]|(?<=\S)[ \x{202F}]:(?=\s|$)|« | »/u', $text)) {
                    $loose[] = $text;
                }
            });
        }

        self::assertSame([], $loose);
    }

    public function testFrenchElidesWithTheTypographicApostropheNeverAStraightOne(): void
    {
        $straight = [];
        foreach (glob(self::DIRECTORY.'/*.fr.yaml') ?: [] as $path) {
            $node = Yaml::parseFile($path);
            self::assertIsArray($node, $path);
            array_walk_recursive($node, static function (mixed $text) use (&$straight): void {
                if (\is_string($text) && 1 === preg_match("/\\p{L}'\\p{L}/u", $text)) {
                    $straight[] = $text;
                }
            });
        }

        self::assertSame([], $straight);
    }

    /**
     * Arabic names a customer « حريف » and a supplier « مزوّد », as Tunisian forms do (docs/i18n/ar-glossary.md), never the
     * Eastern « عميل » or « مورّد »; « الخصم من المورد » is the withholding at source, where « المورد » is the source.
     */
    public function testArabicNamesTheCustomerAndTheSupplierAsTunisianFormsDo(): void
    {
        $eastern = [];
        foreach (glob(self::DIRECTORY.'/*.ar.yaml') ?: [] as $path) {
            $node = Yaml::parseFile($path);
            self::assertIsArray($node, $path);
            array_walk_recursive($node, static function (mixed $text) use (&$eastern): void {
                if (\is_string($text) && 1 === preg_match('/عميل|عملاء|مورّ?د/u', str_replace('من المورد', '', $text))) {
                    $eastern[] = $text;
                }
            });
        }

        self::assertSame([], $eastern);
    }

    public function testAnArabicMailNamesAPasskeyAndARecoveryCodeAsTheScreensDo(): void
    {
        $renamed = [];
        foreach (glob(self::DIRECTORY.'/*.ar.yaml') ?: [] as $path) {
            $node = Yaml::parseFile($path);
            self::assertIsArray($node, $path);
            array_walk_recursive($node, static function (mixed $text) use (&$renamed): void {
                if (\is_string($text) && null !== ArabicSignInNames::otherIn($text)) {
                    $renamed[] = $text;
                }
            });
        }

        self::assertSame([], $renamed);
    }

    /**
     * A mail, a printed document or a legal page names a thing as the screens do: somebody told by mail that « la limite
     * de crédit » is passed looks for that field on the customer, where it is called « Plafond de crédit ». The web's
     * i18n-parity.spec.ts holds the screens to the same words; the Arabic ones follow docs/i18n/ar-glossary.md and are
     * read without their vowel signs.
     *
     * @param list<string> $kept the texts whose words a register or a licence fixes
     */
    #[DataProvider('spellingsTheScreensDropped')]
    public function testAMailADocumentAndALegalPageNameAThingAsTheScreensDo(string $language, string $other, array $kept): void
    {
        $texts = [];
        foreach (glob(self::DIRECTORY."/*.$language.yaml") ?: [] as $path) {
            $node = Yaml::parseFile($path);
            self::assertIsArray($node, $path);
            array_walk_recursive($node, static function (mixed $text) use (&$texts): void {
                if (\is_string($text)) {
                    $texts[] = $text;
                }
            });
        }
        foreach (glob(self::DIRECTORY."/../resources/legal/*.$language.md") ?: [] as $path) {
            $texts = [...$texts, ...explode("\n", (string) file_get_contents($path))];
        }
        self::assertGreaterThan(300, \count($texts), 'the texts are read, so an empty set cannot pass');

        $said = array_values(array_filter($texts, static fn (string $text): bool => 1 === preg_match($other, 'ar' === $language ? (string) preg_replace('/\p{Mn}/u', '', $text) : $text)));

        self::assertSame([], array_values(array_filter($said, static fn (string $text): bool => [] === array_filter($kept, static fn (string $word): bool => str_contains($text, $word)))));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function spellingsTheScreensDropped(): iterable
    {
        yield 'Plafond de crédit' => ['fr', '/limites? de crédit/iu', []];
        yield 'Prix de revient' => ['fr', '/coûts? de revient/iu', []];
        yield 'Entreprise' => ['fr', '/(?<!\p{L})sociétés?(?!\p{L})/iu', []];
        yield 'Tarif' => ['fr', '/listes? de prix/iu', []];
        yield 'Commandes fournisseurs' => ['fr', '/commandes fournisseur(?!s)/iu', []];
        yield 'E-mail, in French' => ['fr', '/(?<!\p{L})courri(?:er|el)s?(?!\p{L})|(?<![-\p{L}])mails?(?!\p{L}|\.)/iu', []];
        yield 'Email, in English' => ['en', '/\be-mail|(?<![-\w.])mail(?:s|ed)?\b(?!\.\w)/i', []];
        yield 'Vendor' => ['en', '/\bsuppliers?\b/i', []];
        yield 'سقف الائتمان' => ['ar', '/حد (?:ال)?ائتمان/u', []];
        yield 'وثيقة' => ['ar', '/مستند/u', []];
        yield 'أداء' => ['ar', '/ضريبة/u', ['مجلة الضريبة']];
        yield 'وصولات التسليم' => ['ar', '/وصول (?:ال)?تسليم/u', []];
        yield 'خطايا التأخير' => ['ar', '/غرام(?:ة|ات)/u', []];
        yield 'صلاحية' => ['ar', '/صلوحية/u', []];
        yield 'شركة' => ['ar', '/مؤسس/u', ['SIREN', 'مؤسسة البرمجيات الحرة']];
    }

    /** @return list<string> */
    private static function keys(string $file): array
    {
        $keys = self::flatten(Yaml::parseFile(self::DIRECTORY.'/'.$file), '');
        sort($keys);

        return $keys;
    }

    /** @return list<string> */
    private static function flatten(mixed $node, string $prefix): array
    {
        if (!\is_array($node)) {
            return [$prefix];
        }
        $keys = [];
        foreach ($node as $key => $child) {
            $keys = [...$keys, ...self::flatten($child, '' === $prefix ? (string) $key : $prefix.'.'.$key)];
        }

        return $keys;
    }
}
