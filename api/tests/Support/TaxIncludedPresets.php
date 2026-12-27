<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Fiscal\Infrastructure\Preset\YamlFiscalPresets;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Tunisia's shipped preset as it would read were prices typed tax included allowed there: no shipped preset allows
 * them, so what a company choosing them gets is proved on this copy, never through a door left in the application.
 */
final readonly class TaxIncludedPresets
{
    private string $dir;

    public function __construct(string $default = 'exclusive')
    {
        $this->dir = sys_get_temp_dir().'/twes-tax-included-'.bin2hex(random_bytes(6));
        $preset = Yaml::parseFile(\dirname(__DIR__, 2).'/config/fiscal/TN.yaml');
        if (!\is_array($preset) || !\is_array($preset['rounding'] ?? null)) {
            throw new \LogicException('The shipped Tunisian preset says how it rounds.');
        }
        $preset['rounding'] = ['tax_basis' => $default, 'tax_bases' => ['exclusive', 'inclusive']] + $preset['rounding'];
        new Filesystem()->dumpFile($this->dir.'/TN.yaml', Yaml::dump($preset, 12));
    }

    public function read(): YamlFiscalPresets
    {
        return new YamlFiscalPresets($this->dir, ShippedLanguages::catalogue());
    }

    public function remove(): void
    {
        new Filesystem()->remove($this->dir);
    }
}
