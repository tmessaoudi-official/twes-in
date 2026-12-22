<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Inbox\Application\NotificationKinds;
use App\Tests\Support\ShippedLanguages;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every value a notification's sentence writes is either plain words (a name, a number of things) or declared on its kind
 * as an amount, a day, a moment or a quantity, which the mail writes as its reader writes them: a new kind whose sentence
 * names a figure it did not declare is caught here, not in somebody's inbox.
 */
final class NotificationFieldsTest extends KernelTestCase
{
    /**
     * What a sentence may write as it is sent: names, document numbers, release tags, counts of things, the stage and
     * days late.
     */
    private const array PLAIN = ['product', 'reference', 'establishment', 'location', 'company', 'by', 'customer', 'number', 'description', 'display_name', 'label', 'stage', 'days_late', 'email', 'count', 'counted', 'differences', 'currency', 'version', 'previous', 'operator', 'person'];

    /**
     * A code is no word: a sentence writes one only where it says whose it is, a unit's or a tax's the company typed.
     * What an invoice's rules refused, « line_date_order », is said in words.
     */
    private const array SAYING_A_CODE = ['notification.types.invoice_late_fee_not_drafted_unit_missing', 'notification.types.invoice_late_fee_not_drafted_tax_retired'];

    public function testEverySentencesFigureIsDeclaredOnItsKindOrIsPlainWords(): void
    {
        $kinds = static::getContainer()->get(NotificationKinds::class);
        $translator = static::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        $checked = 0;
        foreach ($kinds->all() as $kind) {
            $declared = [...$kind->amounts, ...$kind->days, ...$kind->moments, ...$kind->quantities];
            self::assertSame([], array_values(array_intersect($declared, self::PLAIN)), "$kind->type declares as a figure what is plain words");
            foreach (ShippedLanguages::catalogue()->interface() as $language) {
                foreach ($kind->sentenceKeys() as $key) {
                    $sentence = $translator->getCatalogue($language)->get($key, 'emails');
                    preg_match_all('/%(\w+)%/', $sentence, $names);
                    foreach (\in_array($key, self::SAYING_A_CODE, true) ? array_diff($names[1], ['code']) : $names[1] as $name) {
                        self::assertContains($name, [...$declared, ...self::PLAIN], "$key ($language) writes %$name%, neither declared on its kind nor plain words");
                        ++$checked;
                    }
                }
            }
        }
        self::assertGreaterThan(60, $checked, 'the sentences were read');
    }

    /**
     * A sentence giving its forms, « …1 jour…|…2 jours… », chooses one only on the %count% its kind names the field of;
     * without it the mail writes both, pipe and all. A count named is one the sentence writes.
     */
    public function testASentenceWithFormsIsCountedByItsKind(): void
    {
        $kinds = static::getContainer()->get(NotificationKinds::class);
        $translator = static::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        $withForms = 0;
        foreach ($kinds->all() as $kind) {
            foreach (ShippedLanguages::catalogue()->interface() as $language) {
                foreach ($kind->sentenceKeys() as $key) {
                    $sentence = $translator->getCatalogue($language)->get($key, 'emails');
                    if (str_contains($sentence, '|')) {
                        ++$withForms;
                        self::assertNotNull($kind->count, "$key ($language) gives forms but its kind names no count");
                    }
                    if (null !== $kind->count) {
                        self::assertStringContainsString('%'.$kind->count.'%', $sentence, "$key ($language) is counted on what it never writes");
                    }
                }
            }
        }
        self::assertGreaterThanOrEqual(4, $withForms, 'the reminders give their forms in French and English');
    }
}
