<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Application\Rules;

use App\Settings\Application\SettingContext;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Which settings a screen lists for a company: every one of them but those its country leaves it no choice in. */
final readonly class OfferedSettings
{
    /** @param iterable<GovernsSetting> $rules */
    public function __construct(#[AutowireIterator('app.settings.rules')] private iterable $rules = [])
    {
    }

    public function offers(string $key, SettingContext $context): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule instanceof OffersSetting && $rule->key() === $key) {
                return $rule->offered($context);
            }
        }

        return true;
    }
}
