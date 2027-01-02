<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Intl;

use App\Shared\Application\Intl\CurrencyWordsCatalogue;
use App\Shared\Domain\Service\AmountInWords;
use App\Shared\Domain\ValueObject\Currency\CurrencyWords;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Intl\Currencies;

/**
 * The currencies' words read from their JSON file once, on first use, their decimals from ISO 4217 through Intl. A file
 * that names an unknown currency, counts a noun in the wrong number of forms or leaves a language neither worded nor
 * explained stops the application, as a printed sum would otherwise be wrong or silently missing. It keeps only what the
 * file says, so one instance serves every request of a worker.
 */
final class JsonCurrencyWords implements CurrencyWordsCatalogue
{
    /** @var array<string, CurrencyWords>|null */
    private ?array $read = null;

    public function __construct(#[Autowire('%kernel.project_dir%/config/currencies.json')] private readonly string $file)
    {
    }

    public function of(string $currency): ?CurrencyWords
    {
        return $this->catalogue()[$currency] ?? null;
    }

    public function currencies(): array
    {
        return array_keys($this->catalogue());
    }

    /** @return array<string, CurrencyWords> */
    private function catalogue(): array
    {
        return $this->read ??= $this->parse();
    }

    /** @return array<string, CurrencyWords> */
    private function parse(): array
    {
        $contents = file_get_contents($this->file);
        try {
            $decoded = json_decode(false === $contents ? '' : $contents, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->refuse('is not JSON');
        }
        if (!\is_array($decoded) || !\is_array($decoded['currencies'] ?? null) || [] === $decoded['currencies']) {
            $this->refuse('names no currency');
        }

        $catalogue = [];
        foreach ($decoded['currencies'] as $code => $languages) {
            $code = (string) $code;
            if (!Currencies::exists($code)) {
                $this->refuse("holds \"$code\", which is not an ISO 4217 currency");
            }
            if (!\is_array($languages)) {
                $this->refuse("gives $code no language");
            }
            $nouns = [];
            $missing = [];
            // Each language it can count in, then any other the entry names, which may only say why it has no words.
            foreach (array_unique([...array_keys(AmountInWords::FORMS), ...\array_map(\strval(...), array_keys($languages))]) as $language) {
                $forms = AmountInWords::FORMS[$language] ?? null;
                $entry = $languages[$language] ?? null;
                if (\is_array($entry) && \is_string($entry['missing'] ?? null) && '' !== trim($entry['missing'])) { // trim: the application's own data file, never what a person typed
                    $missing[$language] = $entry['missing'];
                    continue;
                }
                if (null === $forms) {
                    $this->refuse("words $code in \"$language\", a language AmountInWords cannot count in");
                }
                $unit = \is_array($entry) ? $this->forms($entry['unit'] ?? null, $forms) : null;
                $part = \is_array($entry) ? $this->forms($entry['part'] ?? null, $forms) : null;
                if (null === $unit || null === $part) {
                    $this->refuse("gives $code in \"$language\" neither $forms forms of its unit and of its part nor why they are missing");
                }
                $nouns[$language] = ['unit' => $unit, 'part' => $part];
            }
            if ([] === $nouns) {
                $this->refuse("holds $code with no words in any language: leave it out");
            }
            $catalogue[$code] = new CurrencyWords($code, Currencies::getFractionDigits($code), $nouns, $missing);
        }

        return $catalogue;
    }

    /** @return list<string>|null the noun's forms, or null when they are not as many as the language counts with */
    private function forms(mixed $value, int $count): ?array
    {
        if (!\is_array($value) || !array_is_list($value) || \count($value) !== $count) {
            return null;
        }
        $forms = [];
        foreach ($value as $form) {
            if (!\is_string($form) || '' === trim($form)) { // trim: the application's own data file, never what a person typed
                return null;
            }
            $forms[] = $form;
        }

        return $forms;
    }

    private function refuse(string $why): never
    {
        throw new \UnexpectedValueException("The currency catalogue {$this->file} $why.");
    }
}
