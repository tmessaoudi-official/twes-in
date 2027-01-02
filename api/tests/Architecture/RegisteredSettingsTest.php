<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingCatalog;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * docs/SPEC.md § 3 Settings: code reads a business value through ReadSetting with a key some module declares, so
 * no read names a key the catalogue does not know. A key built at run time is refused by ReadSetting itself, once a
 * person reaches that read: the files doing so are listed, and every key constant they name is read here all the same.
 */
final class RegisteredSettingsTest extends KernelTestCase
{
    private const string SRC = __DIR__.'/../../src/';

    /** The files whose read takes a key it was handed or puts together, below src/. */
    private const array KEYS_HANDED = [
        'Fiscal/Infrastructure/Settings/RememberedFiscalChoices.php',
        'Identity/Infrastructure/ApiPlatform/Output/MeFactory.php',
        'ImportExport/Application/ImportDefaults.php',
        'Inbox/Application/NotificationReaches.php',
        'Legal/Application/LegalIdentity.php',
        'Module/Inventory/Infrastructure/ApiPlatform/State/Provider/StockOptionsProvider.php',
        'Module/Inventory/Infrastructure/Watch/StockWatch.php',
        'Module/Invoices/Application/AgedBalanceSettings.php',
        'Module/Invoices/Application/Print/InvoiceMentions.php',
        'Module/Invoices/Infrastructure/Watch/InvoiceWatch.php',
        'Settings/Application/SettingValuesInUse.php',
        'Tenancy/Infrastructure/Mail/SymfonyCompanyApprovalMailer.php',
    ];

    /** Fewer reads than this and the scan no longer knows how they are written: it once read 4 of 120 and stayed green. */
    private const int READS_AT_LEAST = 100;

    public function testEveryKeyReadInCodeIsDeclared(): void
    {
        self::bootKernel();
        $catalog = static::getContainer()->get(SettingCatalog::class);

        [$read, $unknown, $handed] = [0, [], []];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $path = substr($file->getPathname(), \strlen(self::SRC));
            $source = (string) file_get_contents($file->getPathname());
            $keys = self::keysReadIn($source);
            if (\in_array(null, $keys, true)) {
                $handed[] = $path;
                $keys = [...$keys, ...self::keyConstantsIn($source)];
            }
            foreach (array_filter($keys, \is_string(...)) as $key) {
                ++$read;
                if (null === $catalog->definitionOf($key)) {
                    $unknown[] = "$path reads $key";
                }
            }
        }
        sort($handed);

        self::assertGreaterThanOrEqual(self::READS_AT_LEAST, $read, 'the keys the code reads were found');
        self::assertSame([], $unknown, "Every setting read in code is declared:\n".implode("\n", $unknown));
        self::assertSame(self::KEYS_HANDED, $handed, 'a read whose key this test cannot tell: name the key where it is read, or list the file');
    }

    public function testTheScanFindsAKeyHoweverItIsRead(): void
    {
        $source = <<<'PHP'
            <?php
            namespace App\Module\Invoices\Infrastructure\Watch;

            use App\Module\Invoices\Application\InvoiceWatchSettings;
            use App\Settings\Application\ReadSetting;

            final class Terms
            {
                public function __construct(private ReadSetting $settings, private Other $other) {}

                public function read(SettingContext $context, ReadSetting $given, string $key): void
                {
                    $this->settings->value($context, 'document.payment_terms_days');
                    $this->settings->integer(new SettingContext($company, customer: $this->of($customer)), InvoiceWatchSettings::UNSOLD_AFTER_DAYS);
                    $given->texts(
                        $context,
                        ['document.paid_stamp', InvoiceWatchSettings::LATE_AFTER_DAYS],
                    );
                    $this->settings->text($context, $key);
                    $this->other->value($context, 'not.a_setting');
                }
            }
            PHP;

        self::assertSame(['document.payment_terms_days', 'watch.unsold_after_days', 'document.paid_stamp', 'watch.late_after_days', null], self::keysReadIn($source));
        self::assertSame(['watch.unsold_after_days', 'watch.late_after_days'], self::keyConstantsIn($source));
        self::assertSame([], self::keysReadIn(str_replace('ReadSetting $', 'Unread $', $source)));
    }

    /** @return list<string|null> the keys a file reads through ReadSetting, null for one this scan cannot tell */
    private static function keysReadIn(string $source): array
    {
        if (0 === preg_match_all('/\bReadSetting \$(\w+)/', $source, $readers)) {
            return [];
        }
        $methods = array_values(array_filter(\array_map(static fn (\ReflectionMethod $method): string => $method->getName(), new \ReflectionClass(ReadSetting::class)->getMethods(\ReflectionMethod::IS_PUBLIC)), static fn (string $name): bool => '__construct' !== $name));
        $tokens = array_values(array_filter(\PhpToken::tokenize($source), static fn (\PhpToken $token): bool => !$token->isIgnorable()));
        $keys = [];
        foreach ($tokens as $at => $token) {
            if (!\in_array($token->text, $methods, true) || '->' !== ($tokens[$at - 1]->text ?? '') || '(' !== ($tokens[$at + 1]->text ?? '') || !\in_array(ltrim($tokens[$at - 2]->text, '$'), $readers[1], true)) {
                continue;
            }
            $argument = self::secondArgument($tokens, $at + 2);
            $list = '[' === ($argument[0] ?? null);
            foreach ($list ? self::items(\array_slice($argument, 1, -1)) : [$argument] as $item) {
                $keys[] = self::keyIn($item, $source);
            }
        }

        return $keys;
    }

    /**
     * @param list<\PhpToken> $tokens
     *
     * @return list<string>
     */
    private static function secondArgument(array $tokens, int $from): array
    {
        [$depth, $texts] = [1, []];
        for ($at = $from; $depth > 0; ++$at) {
            $text = $tokens[$at]->text;
            $depth += match ($text) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            if ($depth > 0) {
                $texts[] = $text;
            }
        }

        return self::items($texts)[1] ?? [];
    }

    /**
     * @param list<string> $texts
     *
     * @return list<list<string>> the texts between the commas that stand outside any bracket, a trailing comma's nothing left out
     */
    private static function items(array $texts): array
    {
        [$items, $item, $depth] = [[], [], 0];
        foreach ($texts as $text) {
            $depth += match ($text) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            if (',' === $text && 0 === $depth) {
                $items[] = $item;
                $item = [];
            } else {
                $item[] = $text;
            }
        }

        return [] === $item ? $items : [...$items, $item];
    }

    /** @param list<string> $argument */
    private static function keyIn(array $argument, string $source): ?string
    {
        if (1 === \count($argument) && 1 === preg_match("/^'([^']+)'$/", $argument[0], $literal)) {
            return $literal[1];
        }

        return 3 === \count($argument) && '::' === $argument[1] ? self::constant($argument[0], $argument[2], $source) : null;
    }

    /** @return list<string> the setting keys a file names by a constant of a settings class, wherever it hands them on */
    private static function keyConstantsIn(string $source): array
    {
        // `self::` in a settings class names its own keys; anywhere else it names something else.
        $own = 1 === preg_match('/\bclass \w+Settings\b/', $source) ? 'self|' : '';
        preg_match_all('/\b('.$own.'\w+Settings)::([A-Z][A-Z_]*)\b/', $source, $named, \PREG_SET_ORDER);
        $values = \array_map(static fn (array $each): ?string => self::constant($each[1], $each[2], $source), $named);

        // A constant that is a choice or a prefix is no key: a key is words joined by dots.
        return array_values(array_unique(array_filter($values, static fn (?string $value): bool => null !== $value && 1 === preg_match('/^[a-z_]+(\.[a-z_]+)+$/D', $value))));
    }

    /** A constant's text, its class found as PHP finds it; null when it holds no text. */
    private static function constant(string $class, string $name, string $source): ?string
    {
        if (\in_array($class, ['self', 'static'], true)) {
            $class = self::named('/\b(?:class|enum|interface|trait) (\w+)/', $source) ?? self::fail('a file reading its own constant declares a class');
        }
        $class = self::named('/^\s*use ([\w\\\\]+\\\\'.$class.');/m', $source) ?? self::named('/^\s*namespace ([\w\\\\]+);/m', $source).'\\'.$class;
        if (!class_exists($class) && !interface_exists($class)) {
            self::fail("$class::$name is named and its class was not found");
        }
        $value = new \ReflectionClassConstant($class, $name)->getValue();

        return \is_string($value) ? $value : null;
    }

    private static function named(string $pattern, string $source): ?string
    {
        return 1 === preg_match($pattern, $source, $found) ? $found[1] ?? null : null;
    }
}
