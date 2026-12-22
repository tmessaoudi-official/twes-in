<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A template nothing renders is found by the next page written from it, with whatever it still says: a recipe's own title
 * and icon, or a script from an address no page of this product loads. So each is named by a class or by another template.
 */
final class TemplatesUsedTest extends TestCase
{
    public function testEveryTemplateIsRenderedOrIncluded(): void
    {
        $root = \dirname(__DIR__, 2);
        $templates = self::sources($root.'/templates', 'twig');
        self::assertGreaterThanOrEqual(20, \count($templates));
        $readers = [...self::sources($root.'/src', 'php'), ...$templates];

        $unused = [];
        foreach (array_keys($templates) as $template) {
            $name = substr($template, \strlen($root.'/templates/'));
            // A name built from a kind (`'email/'.$name.'.html.twig'`) holds its last part quoted alone.
            $stem = "'".basename($name, '.html.twig')."'";
            foreach ($readers as $file => $source) {
                $built = str_contains($source, "htmlTemplate('email/'.") && str_contains($source, $stem);
                if ($file !== $template && ($built || str_contains($source, "'$name'"))) {
                    continue 2;
                }
            }
            $unused[] = $name;
        }

        self::assertSame([], $unused);
    }

    /** @return array<string, string> */
    private static function sources(string $folder, string $extension): array
    {
        $sources = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $extension === $file->getExtension()) {
                $sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        return $sources;
    }
}
