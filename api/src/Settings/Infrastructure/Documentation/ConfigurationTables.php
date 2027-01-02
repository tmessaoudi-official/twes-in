<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Infrastructure\Documentation;

use App\Settings\Application\SettingCatalog;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What docs/CONFIGURATION.md says of the code's own declarations: every setting of the catalogue with its English label,
 * and every parameter of config/services.yaml with the comment above it, so the guide cannot say other than the code.
 */
final readonly class ConfigurationTables
{
    /** Where a value stops being shown whole: a list of colours or a layout belongs to its screen. */
    private const int VALUE_SHOWN = 60;

    public function __construct(
        private SettingCatalog $catalog,
        #[Autowire(param: 'app.texts.screen_directory')] private string $screenTexts,
        #[Autowire('%kernel.project_dir%/config/services.yaml')] private string $parameters,
    ) {
    }

    /** @return array<string, string> each generated part by the name of its marks */
    public function parts(): array
    {
        return ['settings' => $this->settings(), 'parameters' => $this->parameters()];
    }

    /** @throws \RuntimeException when the guide lacks a part's marks, which would leave it out without a word */
    public function writtenInto(string $guide): string
    {
        foreach ($this->parts() as $name => $text) {
            [$start, $end] = [\sprintf('<!-- generated: %s -->', $name), \sprintf('<!-- end: %s -->', $name)];
            $from = strpos($guide, $start);
            $to = strpos($guide, $end);
            if (false === $from || false === $to || $to < $from) {
                throw new \RuntimeException(\sprintf('The guide has no « %s » followed by « %s ».', $start, $end));
            }
            $guide = substr($guide, 0, $from + \strlen($start))."\n\n".$text."\n".substr($guide, $to);
        }

        return $guide;
    }

    private function settings(): string
    {
        $labels = $this->labels();
        $lines = [];
        foreach (SettingChain::cases() as $chain) {
            $definitions = $this->catalog->ofChain($chain);
            if ([] === $definitions) {
                continue;
            }
            $lines[] = \sprintf('#### `%s`: %s', $chain->value, implode(' → ', \array_map(self::levelName(...), $chain->levels())));
            $lines[] = '';
            $lines[] = '| Setting | Key | Value | Default | Set for |';
            $lines[] = '|---|---|---|---|---|';
            foreach ($definitions as $definition) {
                $cells = [
                    // A key per list a person has sorted: no screen names such a setting, so no text does.
                    $labels[$definition->labelKey] ?? (null !== $definition->keyPattern ? 'One for each list' : '—'),
                    '`'.$definition->key.'`',
                    self::accepted($definition),
                    self::shown($definition->default),
                    implode(', ', \array_map(self::levelName(...), $definition->overridableAt)),
                ];
                $lines[] = '| '.implode(' | ', \array_map(static fn (string $cell): string => str_replace(['|', "\n"], ['\|', ' '], $cell), $cells)).' |';
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private static function levelName(SettingLevel $level): string
    {
        return str_replace('_', ' ', $level->value);
    }

    private static function accepted(SettingDefinition $definition): string
    {
        $bounds = match (true) {
            null !== $definition->min && null !== $definition->max => \sprintf(' %s to %s', $definition->min, $definition->max),
            null !== $definition->min => \sprintf(' from %s', $definition->min),
            null !== $definition->max => \sprintf(' up to %s', $definition->max),
            default => '',
        };

        return match ($definition->type) {
            SettingType::Bool => 'yes or no',
            SettingType::Int => 'whole number'.$bounds,
            SettingType::Decimal => 'number'.$bounds,
            SettingType::Money => 'amount'.$bounds,
            SettingType::Text => match (true) {
                $definition->phone => 'phone number',
                $definition->url => 'https address',
                default => 'text'.(null === $definition->maxLength ? '' : \sprintf(', %d characters at most', $definition->maxLength)),
            },
            SettingType::Enum => 'one of '.self::choices($definition),
            SettingType::Choices => 'any of '.self::choices($definition),
            SettingType::Colour => 'colour, `#rrggbb`',
            SettingType::Json => 'kept by its screen',
        };
    }

    private static function choices(SettingDefinition $definition): string
    {
        return implode(', ', \array_map(static fn (string $choice): string => '' === $choice ? 'nothing' : '`'.$choice.'`', $definition->choices));
    }

    private static function shown(mixed $default): string
    {
        if (null === $default || '' === $default || [] === $default) {
            return 'nothing';
        }
        if (\is_bool($default)) {
            return $default ? 'yes' : 'no';
        }
        $written = \is_string($default) ? $default : json_encode($default, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

        return mb_strlen($written) > self::VALUE_SHOWN ? 'its screen\'s own' : '`'.$written.'`';
    }

    /** @return array<string, string> the screens' English texts by their dotted key */
    private function labels(): array
    {
        $labels = [];
        foreach ([$this->screenTexts.'/en.json', ...(glob($this->screenTexts.'/*/en.json') ?: [])] as $file) {
            $texts = is_file($file) ? json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR) : [];
            if (\is_array($texts)) {
                self::flatten($texts, '', $labels);
            }
        }

        return $labels;
    }

    /**
     * @param array<array-key, mixed> $texts
     * @param array<string, string>   $labels
     */
    private static function flatten(array $texts, string $under, array &$labels): void
    {
        foreach ($texts as $key => $text) {
            if (\is_array($text)) {
                self::flatten($text, $under.$key.'.', $labels);
            } elseif (\is_string($text)) {
                $labels[$under.$key] = $text;
            }
        }
    }

    /** The `parameters:` block of the file as written, each comment as a paragraph and what stands under it as code. */
    private function parameters(): string
    {
        $read = file($this->parameters, \FILE_IGNORE_NEW_LINES);
        if (false === $read) {
            throw new \RuntimeException(\sprintf('%s cannot be read.', $this->parameters));
        }
        [$lines, $comment, $code, $inside] = [[], [], [], false];
        foreach ($read as $line) {
            if ('parameters:' === $line) {
                $inside = true;
            } elseif ($inside && '' !== $line && !str_starts_with($line, ' ')) {
                break;
            } elseif ($inside && str_starts_with($line, '    # ')) {
                if ([] !== $code) {
                    array_push($lines, ...self::block($comment, $code));
                    [$comment, $code] = [[], []];
                }
                $comment[] = substr($line, 6);
            } elseif ($inside && '' !== trim($line)) { // trim: a line of the code's own configuration, never what a person typed
                $code[] = substr($line, 4);
            }
        }

        return implode("\n", [...$lines, ...self::block($comment, $code)]);
    }

    /**
     * @param list<string> $comment
     * @param list<string> $code
     *
     * @return list<string>
     */
    private static function block(array $comment, array $code): array
    {
        return [] === $code ? [] : [...([] === $comment ? [] : [implode(' ', $comment), '']), '```yaml', ...$code, '```', ''];
    }
}
