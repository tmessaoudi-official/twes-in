<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Settings\Application\SettingCatalog;
use App\Settings\Domain\ValueObject\SettingChain;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A phone or a web address typed into a setting is held to one rule wherever it is typed, as an e-mail is (EmailRuleTest):
 * a phone is declared `phone: true`, judged by its country's numbering plan, a web address `url: true`, judged as an
 * https address, both when the value changes and never with a pattern of its own, which would also be read back and
 * empty a value kept before it (docs/SPEC.md § 7, 2026-10-27 17:51). Found by the key's shape across every chain, so
 * a new one declared another way reds here.
 */
final class SettingContactShapesTest extends KernelTestCase
{
    public function testEveryPhoneAndWebAddressASettingTakesIsDeclaredTheOneWay(): void
    {
        self::bootKernel();
        $catalog = static::getContainer()->get(SettingCatalog::class);
        $phones = [];
        $addresses = [];
        $wrong = [];
        foreach (SettingChain::cases() as $chain) {
            foreach ($catalog->ofChain($chain) as $definition) {
                $isPhone = 1 === preg_match('/[._](phone|whatsapp|mobile|fax)$/', $definition->key);
                $isAddress = 1 === preg_match('/[._](url|website|link)$/', $definition->key);
                if ($isPhone) {
                    $phones[] = $definition->key;
                }
                if ($isAddress) {
                    $addresses[] = $definition->key;
                }
                if ($isPhone !== $definition->phone) {
                    $wrong[] = $definition->key.($isPhone ? ' is a phone not declared phone: true' : ' is declared a phone but named otherwise');
                }
                if ($isAddress !== $definition->url) {
                    $wrong[] = $definition->key.($isAddress ? ' is a web address not declared url: true' : ' is declared a web address but named otherwise');
                }
                if (($isPhone || $isAddress) && (null !== $definition->pattern || null !== $definition->maxLength)) {
                    $wrong[] = $definition->key.' carries a pattern or a length of its own, read back as well as typed';
                }
            }
        }

        self::assertSame([], $wrong);
        // The support's phone and WhatsApp, the legal pages' publisher's and host's phones.
        self::assertGreaterThanOrEqual(4, \count($phones), implode(', ', $phones));
        // The status page and the source code's address.
        self::assertGreaterThanOrEqual(2, \count($addresses), implode(', ', $addresses));
    }
}
