<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Shared\Infrastructure\Twig\MentionExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * A legal mention as a document prints it: its wording in the document's language, each value the company typed into
 * it (a rate, a reference, an authorization) in a `<bdi>`, so inside an Arabic page a French reference keeps its own
 * order; nothing typed is markup; a mention still waiting for a value is not printed half-written.
 */
final class MentionExtensionTest extends TestCase
{
    private MentionExtension $mentions;

    protected function setUp(): void
    {
        $translator = new Translator('fr');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['m.exempt' => 'Exonération de TVA, %reference%.', 'm.plain' => 'Vente en suspension de la TVA.', 'm.rate' => 'Au taux de %rate%, soit 12 % l’an.'], 'ar', 'fiscal');
        $translator->addResource('array', ['line.subtotal' => 'Sous-total <%title%>'], 'ar', 'pdf');
        $this->mentions = new MentionExtension($translator);
    }

    public function testEachTypedValueReadsInItsOwnDirection(): void
    {
        self::assertSame('Exonération de TVA, <bdi>article 261-4-4° du CGI</bdi>.', $this->mentions->printed('m.exempt', ['%reference%' => 'article 261-4-4° du CGI'], 'ar'));
    }

    public function testNothingTypedOrWrittenIsMarkup(): void
    {
        self::assertSame('Exonération de TVA, <bdi>&lt;b&gt;art. 5 &amp; 6&lt;/b&gt;</bdi>.', $this->mentions->printed('m.exempt', ['%reference%' => '<b>art. 5 & 6</b>'], 'ar'));
    }

    public function testAWordingWithoutValuesPrintsAsItIs(): void
    {
        self::assertSame('Vente en suspension de la TVA.', $this->mentions->printed('m.plain', [], 'ar'));
    }

    public function testAMentionStillWaitingForAValueIsNotPrinted(): void
    {
        self::assertNull($this->mentions->printed('m.exempt', [], 'ar'));
        self::assertSame('Au taux de <bdi>5 %</bdi>, soit 12 % l’an.', $this->mentions->printed('m.rate', ['%rate%' => '5 %'], 'ar'), 'a percent sign of its own is no placeholder');
    }

    public function testATypedValueFilledIntoALabelReadsInItsOwnDirectionAndIsNoMarkup(): void
    {
        self::assertSame('Sous-total &lt;<bdi>Pose &amp; réglage S.A.</bdi>&gt;', (string) $this->mentions->label('line.subtotal', ['%title%' => 'Pose & réglage S.A.'], 'pdf', 'ar'));
    }
}
