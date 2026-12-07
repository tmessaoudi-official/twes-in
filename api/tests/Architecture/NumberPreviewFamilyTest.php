<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * One canon for numbering a document for good: whatever takes a number from a series says first, on the question
 * before, which number it is about to take (an invoice's issue, a quote's sending, a note's validation, an order's
 * sending). A module that allocates numbers with no `/next-number` route would ask « Envoyer ? » without saying what.
 */
final class NumberPreviewFamilyTest extends TestCase
{
    private const string MODULES = __DIR__.'/../../src/Module';

    public function testEveryModuleTakingANumberTellsItBefore(): void
    {
        $allocating = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::MODULES, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension() && str_contains((string) file_get_contents($file->getPathname()), '->allocate(')) {
                $relative = substr($file->getPathname(), \strlen(self::MODULES) + 1);
                $allocating[strstr($relative, '/', true) ?: $relative] = true;
            }
        }
        ksort($allocating);
        self::assertSame(['DeliveryNotes', 'Invoices', 'Purchases', 'Quotes'], array_keys($allocating), 'the modules numbering a document are the ones this family names');

        foreach (array_keys($allocating) as $module) {
            $routes = '';
            foreach (glob(self::MODULES.'/'.$module.'/Infrastructure/ApiPlatform/Resource/*NextNumberResource.php') ?: [] as $resource) {
                $routes .= (string) file_get_contents($resource);
            }
            self::assertMatchesRegularExpression('#uriTemplate: \'/companies/\{companyId\}/[a-z-]+/\{\w+\}/next-number\'#', $routes, $module.' takes a number and says none before');
        }
    }
}
