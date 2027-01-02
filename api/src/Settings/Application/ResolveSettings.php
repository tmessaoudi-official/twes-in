<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Application;

use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\Repository\SettingRepository;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;

/**
 * Walks a chain for one context: the most specific level holding a value wins, down to the default, which is the
 * company's country's where its preset gives one and the declared default otherwise. A stored value is skipped when
 * its level no longer allows the setting or the setting no longer accepts it, so a row written by an earlier release
 * never breaks a read; a country's default the setting refuses is skipped the same way.
 */
final readonly class ResolveSettings
{
    /** @param CountrySettingDefaults|null $countries none in a test that builds its own resolver: the declared defaults */
    public function __construct(
        private SettingCatalog $catalog,
        private SettingRepository $settings,
        private ?CountrySettingDefaults $countries = null,
    ) {
    }

    /** @return list<ResolvedSetting> every declared setting of the chain, then each key a pattern covers that holds a value */
    public function handle(SettingChain $chain, SettingContext $context): array
    {
        $stored = $this->stored($context->addresses($chain));
        $defaults = $this->countryDefaults($context);
        $resolved = [];
        foreach ($this->catalog->ofChain($chain) as $definition) {
            if (!$definition->isPattern()) {
                $resolved[] = $this->resolve($definition->key, $definition, $stored[$definition->key] ?? [], $defaults);
                continue;
            }
            $keys = [];
            foreach (array_keys($stored) as $key) {
                if ($this->catalog->definitionOf((string) $key) === $definition) {
                    $keys[] = (string) $key;
                }
            }
            sort($keys);
            foreach ($keys as $key) {
                $one = $this->resolve($key, $definition, $stored[$key], $defaults);
                if ([] !== $one->explicit) {
                    $resolved[] = $one;
                }
            }
        }

        return $resolved;
    }

    /** @throws UnknownSetting */
    public function one(SettingContext $context, string $key): ResolvedSetting
    {
        $definition = $this->catalog->definitionOf($key) ?? throw new UnknownSetting(\sprintf('No setting is declared as %s.', $key));

        return $this->resolve($key, $definition, $this->stored($context->addresses($definition->chain))[$key] ?? [], $this->countryDefaults($context));
    }

    /**
     * What would be in force once this level holds nothing of its own.
     *
     * @throws UnknownSetting
     */
    public function without(SettingContext $context, string $key, SettingLevel $level): ResolvedSetting
    {
        $definition = $this->catalog->definitionOf($key) ?? throw new UnknownSetting(\sprintf('No setting is declared as %s.', $key));
        $stored = $this->stored($context->addresses($definition->chain))[$key] ?? [];
        unset($stored[$level->value]);

        return $this->resolve($key, $definition, $stored, $this->countryDefaults($context));
    }

    /**
     * Several settings at once, read with one query over the addresses of every chain they belong to rather than one per
     * key: a screen reading a handful of bounds costs what reading one does. A row found at a level outside a key's
     * chain is never read for it, as resolve() walks that chain's levels alone.
     *
     * @param list<string> $keys
     *
     * @return array<string, ResolvedSetting> by key, in the order asked
     *
     * @throws UnknownSetting
     */
    public function several(SettingContext $context, array $keys): array
    {
        if ([] === $keys) {
            return [];
        }
        $definitions = [];
        $addresses = [];
        foreach ($keys as $key) {
            $definitions[$key] = $this->catalog->definitionOf($key) ?? throw new UnknownSetting(\sprintf('No setting is declared as %s.', $key));
            foreach ($context->addresses($definitions[$key]->chain) as $address) {
                $addresses[$address->level->value.'|'.$address->levelId] = $address;
            }
        }
        $stored = $this->stored(array_values($addresses));
        $defaults = $this->countryDefaults($context);
        $resolved = [];
        foreach ($definitions as $key => $definition) {
            $resolved[$key] = $this->resolve($key, $definition, $stored[$key] ?? [], $defaults);
        }

        return $resolved;
    }

    /** @return array<string, mixed> what the context's company's country defaults, none for a context naming no company */
    private function countryDefaults(SettingContext $context): array
    {
        return null === $context->company || null === $this->countries ? [] : $this->countries->of($context->company->getCountryCode());
    }

    /**
     * @param list<SettingAddress> $addresses
     *
     * @return array<string, array<string, Setting>> by key, then by level
     */
    private function stored(array $addresses): array
    {
        $stored = [];
        foreach ($this->settings->at($addresses) as $setting) {
            $stored[$setting->getKey()][$setting->getLevel()->value] = $setting;
        }

        return $stored;
    }

    /**
     * @param array<string, Setting> $stored   by level
     * @param array<string, mixed>   $defaults the country's, by key
     */
    private function resolve(string $key, SettingDefinition $definition, array $stored, array $defaults): ResolvedSetting
    {
        $explicit = [];
        // Every stored row has a version, a value no longer applying included: a save over it must name it, or it would
        // meet the row at the unique index.
        $versions = \array_map(static fn (Setting $setting): int => $setting->getVersion(), $stored);
        $default = \array_key_exists($key, $defaults) && null === $definition->refusal($defaults[$key]) ? $defaults[$key] : $definition->default;
        $value = $default;
        $source = null;
        foreach ($definition->chain->levels() as $level) {
            $setting = $stored[$level->value] ?? null;
            if (null === $setting || !$definition->allows($level) || null !== $definition->refusal($setting->getValue())) {
                continue;
            }
            $explicit[$level->value] = $setting->getValue();
            $value = $setting->getValue();
            $source = $level;
        }

        return new ResolvedSetting($key, $definition, $value, $source, $explicit, $default, $versions);
    }
}
