<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Twig;

use App\Shared\Application\Languages;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Timezones;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `text_direction(tag)`: `rtl` or `ltr`, the way a mail or a printed document's language reads, from the catalogue, so a
 * template turns over for Arabic without naming a language. `country_name(code, tag)` and `zone_name(zone, tag)`: the
 * words that language has for a country's code and a time zone's identifier, which are never shown as they are stored.
 */
final class LanguageExtension extends AbstractExtension
{
    public function __construct(private readonly Languages $languages)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('text_direction', $this->languages->direction(...)),
            new TwigFunction('country_name', $this->country(...)),
            new TwigFunction('zone_name', $this->zone(...)),
        ];
    }

    /** A code no country has is kept as it was given: an address never loses a part. */
    private function country(string $code, string $tag): string
    {
        $code = mb_strtoupper($code);

        return Countries::exists($code) ? Countries::getName($code, $tag) : $code;
    }

    /** « heure d’Europe centrale (Tunis) ». Universal time is written `UTC` everywhere here, where the names know it as `Etc/UTC`. */
    private function zone(string $zone, string $tag): string
    {
        $zone = 'UTC' === $zone ? 'Etc/UTC' : $zone;

        return Timezones::exists($zone) ? Timezones::getName($zone, $tag) : $zone;
    }
}
