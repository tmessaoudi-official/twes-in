<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\Preset;

use App\Fiscal\Application\Preset\DoubtedNumberWords;
use App\Fiscal\Application\Preset\PresetIdentifier;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The line in the `imports` text domain, beside a phone's, naming the number by its preset's label, as it is stored, and
 * each part doubted; a part with no words of its own is named as the preset names it.
 */
final readonly class TranslatedDoubtedNumbers implements DoubtedNumberWords
{
    private const string DOMAIN = 'imports';

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function line(PresetIdentifier $identifier, string $value, array $parts): string
    {
        $named = \array_map(function (string $part): string {
            $key = "doubt.part.$part";
            $words = $this->translator->trans($key, [], self::DOMAIN);

            return $key === $words ? $part : $words;
        }, $parts);

        return $this->translator->trans('doubt.identifier', [
            '%label%' => $this->translator->trans($identifier->labelKey, [], 'fiscal'),
            '%value%' => $value,
            '%parts%' => implode(', ', $named),
        ], self::DOMAIN);
    }
}
