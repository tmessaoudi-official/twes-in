<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Texts;

use ApiPlatform\Metadata\ApiProperty;
use App\Module\Invoices\Infrastructure\ApiPlatform\Resource\CustomerStatementResource;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;

/** The printed statement names each line by a key built from its kind, so a kind with no word would print the key. */
final class StatementKindWordsTest extends KernelTestCase
{
    public function testEveryKindOfLineHasItsWordInEveryLanguage(): void
    {
        $schema = (new \ReflectionProperty(CustomerStatementResource::class, 'lines'))->getAttributes(ApiProperty::class)[0]->newInstance()->getSchema();
        preg_match('/"kind":\{"type":"string","enum":(\[[^\]]+\])/', json_encode($schema, \JSON_THROW_ON_ERROR), $found);
        $kinds = json_decode($found[1] ?? '', true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($kinds);
        self::assertContains('credit_transfer', $kinds);

        $translator = static::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        foreach (['fr', 'en', 'ar'] as $language) {
            foreach ($kinds as $kind) {
                self::assertIsString($kind);
                self::assertTrue($translator->getCatalogue($language)->defines("statement.$kind", 'pdf'), "statement.$kind in pdf.$language.yaml");
            }
        }
    }
}
