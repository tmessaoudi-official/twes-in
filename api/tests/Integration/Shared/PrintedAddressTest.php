<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Domain\Model\PostalAddress;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * A party's address on every printed document, drawn by one partial: a country the reader could not guess is written,
 * the other party's when it is not the company's own, and the company's own on a document that leaves the country. It is
 * written as a word of the document's language, on a line of its own, never as its code.
 */
final class PrintedAddressTest extends KernelTestCase
{
    private const string TEMPLATES = __DIR__.'/../../../templates/pdf';

    public function testAnAddressSaysItsCountryWhereItIsNotTheCompanysOrTheDocumentLeavesIt(): void
    {
        $paris = new PostalAddress('10 rue de Rivoli', 'Bât. B', '75001', 'Paris', 'FR');
        $tunis = new PostalAddress('Rue de Rome', null, '1000', 'Tunis', 'TN');

        self::assertSame('<div><bdi>10 rue de Rivoli</bdi></div><div><bdi>Bât. B</bdi></div><div><bdi>75001 Paris</bdi></div><div>France</div>', $this->printed($paris, false));
        self::assertSame('<div><bdi>Rue de Rome</bdi></div><div><bdi>1000 Tunis</bdi></div>', $this->printed($tunis, false), 'at home nobody needs it');
        self::assertSame('<div><bdi>Rue de Rome</bdi></div><div><bdi>1000 Tunis</bdi></div><div>Tunisie</div>', $this->printed($tunis, true), 'the reader is abroad');
    }

    public function testTheCountryIsNamedInTheDocumentsLanguage(): void
    {
        $berlin = new PostalAddress(city: 'Berlin', countryCode: 'DE');

        self::assertSame('<div><bdi>Berlin</bdi></div><div>Allemagne</div>', $this->printed($berlin, false));
        self::assertSame('<div><bdi>Berlin</bdi></div><div>Germany</div>', $this->printed($berlin, false, 'en'));
        self::assertSame('<div><bdi>Berlin</bdi></div><div>ألمانيا</div>', $this->printed($berlin, false, 'ar'));
        self::assertSame('<div><bdi>Berlin</bdi></div><div>ZZ</div>', $this->printed(new PostalAddress(city: 'Berlin', countryCode: 'ZZ'), false), 'a code with no name is kept, never lost');
    }

    public function testAnAddressPrintsOnlyThePartsItHas(): void
    {
        self::assertSame('<div><bdi>Sfax</bdi></div>', $this->printed(new PostalAddress(city: 'Sfax'), false));
        self::assertSame('<div>France</div>', $this->printed(new PostalAddress(countryCode: 'FR'), false), 'the country alone is still said');
        self::assertSame('', $this->printed(new PostalAddress(countryCode: 'TN'), false));
        self::assertSame('<div><bdi>1000 Tunis</bdi></div>', $this->printed(new PostalAddress(null, null, '1000', 'Tunis'), true), 'a country nobody gave is not made up');
    }

    /** No document writes a party's address on its own, or it would forget what the partial says. */
    public function testEveryDocumentDrawsItsAddressesThroughTheOnePartial(): void
    {
        $drawn = [];
        foreach (glob(self::TEMPLATES.'/*.twig') ?: [] as $template) {
            $source = (string) file_get_contents($template);
            if ('_address.html.twig' !== basename($template)) {
                self::assertDoesNotMatchRegularExpression('/\.(?:postalCode|city)\b/', $source, basename($template));
            }
            $count = substr_count($source, "include 'pdf/_address.html.twig'");
            if ($count > 0) {
                $drawn[basename($template, '.html.twig')] = $count;
            }
        }

        self::assertSame(['delivery_note' => 3, 'invoice' => 2, 'purchase_order' => 2, 'quote' => 2, 'statement' => 2], $drawn, 'the seller and the other party, and where a delivery note delivers');
    }

    private function printed(PostalAddress $address, bool $abroad, string $locale = 'fr'): string
    {
        self::bootKernel();

        return trim((string) preg_replace('/>\s+</', '><', static::getContainer()->get(Environment::class)->render('pdf/_address.html.twig', ['address' => $address, 'country' => 'tn', 'abroad' => $abroad, 'locale' => $locale])));
    }
}
