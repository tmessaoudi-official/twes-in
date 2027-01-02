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

/**
 * The shipped presets with some of Tunisia's matricule letter parts answering « mark » when they do not fit: what a
 * preset may say once a source or the accountant asks for it (docs/SPEC.md § 7, 2026-11-18 11:25, B75), which none says
 * today. Read through the real reader from a folder of its own, then held in memory, as the reader looks for its file
 * on every read.
 */
final readonly class MarkingFiscalPresets implements FiscalPresets
{
    /** @param array<string, FiscalPreset> $presets */
    private function __construct(private array $presets)
    {
    }

    /** @param list<string> $parts the matricule's parts that keep a letter outside their set, such as `vat_code` */
    public static function of(array $parts): self
    {
        $shipped = \dirname(__DIR__, 2).'/config/fiscal';
        $tunisia = (string) file_get_contents($shipped.'/TN.yaml');
        foreach ($parts as $part) {
            $tunisia = (string) preg_replace("/(- \\{ name: $part, pattern: '[^']+')( \\})/", '$1, on_mismatch: mark$2', $tunisia, -1, $replaced);
            if (1 !== $replaced) {
                throw new \LogicException("The shipped TN preset names no part $part once.");
            }
        }
        $dir = sys_get_temp_dir().'/twes-marking-'.bin2hex(random_bytes(6));
        if (!mkdir($dir)) {
            throw new \RuntimeException("Could not make $dir.");
        }
        try {
            file_put_contents($dir.'/TN.yaml', $tunisia);
            copy($shipped.'/FR.yaml', $dir.'/FR.yaml');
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
