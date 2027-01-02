<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Fiscal\Application\Preset\FiscalPreset;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Preset\UnknownFiscalPreset;
use App\Fiscal\Infrastructure\Preset\YamlFiscalPresets;
use Symfony\Component\Yaml\Yaml;

/**
 * The shipped presets with one country's file edited as a test needs, what a preset may come to say once a source asks
 * for it. Read through the real reader, so an edit the reader refuses fails the test, from a folder of its own, then
 * held in memory, as the reader looks for its file on every read.
 */
final readonly class EditedFiscalPresets implements FiscalPresets
{
    /** @param array<string, FiscalPreset> $presets */
    private function __construct(private array $presets)
    {
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $edit given the country's parsed file, returns the file to read */
    public static function with(string $country, callable $edit): self
    {
        $shipped = \dirname(__DIR__, 2).'/config/fiscal';
        $dir = sys_get_temp_dir().'/twes-edited-'.bin2hex(random_bytes(6));
        if (!mkdir($dir)) {
            throw new \RuntimeException("Could not make $dir.");
        }
        try {
            foreach (glob($shipped.'/*.yaml') ?: [] as $file) {
                copy($file, $dir.'/'.basename($file));
            }
            /** @var array<string, mixed> $parsed */
            $parsed = Yaml::parseFile($shipped."/$country.yaml");
            file_put_contents("$dir/$country.yaml", Yaml::dump($edit($parsed), 8, 2));
            $read = new YamlFiscalPresets($dir, ShippedLanguages::catalogue());
            $presets = [];
            foreach ($read->keys() as $key) {
                $presets[$key] = $read->get($key);
            }
        } finally {
            \array_map(unlink(...), glob($dir.'/*') ?: []);
            rmdir($dir);
        }

        return new self($presets);
    }

    public function keys(): array
    {
        return array_keys($this->presets);
    }

    public function has(string $key): bool
    {
        return isset($this->presets[$key]);
    }

    public function get(string $key): FiscalPreset
    {
        return $this->presets[$key] ?? throw new UnknownFiscalPreset(\sprintf('No fiscal preset for "%s".', $key));
    }
}
