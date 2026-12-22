<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Quotes;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Calculation\QuantityTotal;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\ValueObject\PrintedNames;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Customers\Domain\ValueObject\CustomerSnapshot;
use App\Module\Quotes\Application\QuotePage;
use App\Module\Quotes\Application\QuoteTemplate;
use App\Module\Quotes\Application\QuoteTotals;
use App\Module\Quotes\Domain\Model\Quote;
use App\Module\Quotes\Domain\ValueObject\QuoteHeader;
use App\Module\Quotes\Domain\ValueObject\QuoteLineDetails;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\SellerSnapshot;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\KeptNames;
use App\Tests\Support\ShippedFiscalPresets;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/** The quote layout against a real draft: what a line was given off is printed as it was given. No database, no renderer. */
final class TwigQuoteTemplateTest extends KernelTestCase
{
    public function testALineDiscountIsPrintedAsItWasGivenAsARateOrAnAmount(): void
    {
        self::bootKernel();
        $now = new \DateTimeImmutable('2026-10-07 09:00:00');
        $units = new InMemoryUnits();
        $taxes = new InMemoryTaxComponents();
        $establishments = new InMemoryEstablishments();
        $company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        new ProvisionCompany(ShippedFiscalPresets::presets(), $taxes, $units, $establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), new MockClock($now))->handle($company);
        $customer = Customer::create($company, 'CLI-0007', new CustomerProfile(CustomerKind::Company, 'Garage Martin'), null, new CustomerTaxRegime('FR', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
        $unit = $units->ofCodeInCompany('C62', $company->getId());
        $vat = $taxes->ofCodeInCompany('TVA20', $company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        $quote = Quote::create($company, $establishments->ofCompany($company->getId())[0], $customer, new QuoteHeader(), [
            new QuoteLineDetails(null, 'Réglage', '2', $unit, '150', '10', [$vat]),
            new QuoteLineDetails(null, 'Pose', '1', $unit, '80', null, [$vat], discountAmount: '12.5'),
        ], $now);
        $totals = new QuoteTotals(ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::scales());

        $html = static::getContainer()->get(QuoteTemplate::class)->html(new QuotePage(
            $quote,
            $totals->of($quote),
            CustomerSnapshot::of($customer),
            SellerSnapshot::of($company, $quote->getEstablishment()),
            QuotePage::DRAFT,
            'fr',
            '',
            false,
            names: KeptNames::of($quote),
        ));

        self::assertMatchesRegularExpression('#<td class="number">10\s%</td>#u', $html, 'a rate with its sign');
        self::assertMatchesRegularExpression('#<td class="number">12,50</td>#u', $html, 'an amount as money is written');
        self::assertStringNotContainsString('data-testid="savings"', $html, 'only when the company asks');

        $html = static::getContainer()->get(QuoteTemplate::class)->html(new QuotePage(
            $quote,
            $totals->of($quote),
            CustomerSnapshot::of($customer),
            SellerSnapshot::of($company, $quote->getEstablishment()),
            QuotePage::DRAFT,
            'fr',
            '',
            false,
            savings: '42.500',
            quantities: [new QuantityTotal('pièce', 0, '3')],
            names: KeptNames::of($quote),
        ));
        self::assertMatchesRegularExpression('#<p data-testid="savings">Vous économisez 42,50 HT grâce aux remises\.</p>#u', $html);
        self::assertMatchesRegularExpression('#data-testid="quantities">Quantités\x{00A0}: 3 <bdi>pièce</bdi></p>#u', $html);
    }

    /** A tax prints as the quote's language names it, with the rate the quote froze where the name does not say it. */
    public function testATaxPrintsItsNameWithTheRateItFroze(): void
    {
        self::bootKernel();
        $now = new \DateTimeImmutable('2026-10-07 09:00:00');
        $units = new InMemoryUnits();
        $taxes = new InMemoryTaxComponents();
        $establishments = new InMemoryEstablishments();
        $company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        new ProvisionCompany(ShippedFiscalPresets::presets(), $taxes, $units, $establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), new MockClock($now))->handle($company);
        $customer = Customer::create($company, 'CLI-0007', new CustomerProfile(CustomerKind::Company, 'Garage Martin'), null, new CustomerTaxRegime('FR', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
        $unit = $units->ofCodeInCompany('C62', $company->getId());
        $vat = $taxes->ofCodeInCompany('TVA20', $company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        $quote = Quote::create($company, $establishments->ofCompany($company->getId())[0], $customer, new QuoteHeader(), [
            new QuoteLineDetails(null, 'Réglage', '2', $unit, '150', null, [$vat]),
        ], $now);
        $totals = new QuoteTotals(ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::scales());
        $html = static fn (?string $name): string => static::getContainer()->get(QuoteTemplate::class)->html(new QuotePage(
            $quote,
            $totals->of($quote),
            CustomerSnapshot::of($customer),
            SellerSnapshot::of($company, $quote->getEstablishment()),
            QuotePage::DRAFT,
            'fr',
            '',
            false,
            names: new PrintedNames(KeptNames::of($quote)->units, null === $name ? [] : ['TVA20' => $name]),
        ));

        $named = $html('TVA 20 %');
        self::assertStringContainsString('<td><bdi>TVA 20 %</bdi></td>', $named, 'the line');
        self::assertStringContainsString('<td><bdi>TVA 20 %</bdi> <span class="muted">', $named, 'the summary');
        self::assertStringContainsString("<td><bdi>TVA normale (20\u{a0}%)</bdi></td>", $html('TVA normale'));
        self::assertStringContainsString("<td><bdi>TVA20 (20\u{a0}%)</bdi></td>", $html(null), 'a code where no name is known');
    }

    /** The customer's exemption is stated with the article the company gives, and not at all while it gives none. */
    public function testTheCustomersExemptionMentionPrintsWithItsReference(): void
    {
        self::bootKernel();
        $now = new \DateTimeImmutable('2026-10-07 09:00:00');
        $units = new InMemoryUnits();
        $taxes = new InMemoryTaxComponents();
        $establishments = new InMemoryEstablishments();
        $company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        new ProvisionCompany(ShippedFiscalPresets::presets(), $taxes, $units, $establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), new MockClock($now))->handle($company);
        $customer = Customer::create($company, 'CLI-0008', new CustomerProfile(CustomerKind::Company, 'Clinique Pasteur'), null, new CustomerTaxRegime('FR', 'exempt', 'fiscal.regime.exempt', [], 'fiscal.mention.fr.exempt', 0, $now), [], $now);
        $unit = $units->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($unit);
        $quote = Quote::create($company, $establishments->ofCompany($company->getId())[0], $customer, new QuoteHeader(), [
            new QuoteLineDetails(null, 'Soins', '1', $unit, '80', null, []),
        ], $now);
        $totals = new QuoteTotals(ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::scales());
        $page = static fn (?string $reference): QuotePage => new QuotePage(
            $quote,
            $totals->of($quote),
            CustomerSnapshot::of($customer),
            SellerSnapshot::of($company, $quote->getEstablishment()),
            QuotePage::DRAFT,
            'fr',
            '',
            false,
            exemptionReference: $reference,
            names: KeptNames::of($quote),
        );
        $template = static::getContainer()->get(QuoteTemplate::class);

        self::assertStringContainsString('<p class="mention">Exonération de TVA, <bdi>article 261-4-1° du CGI</bdi>.</p>', $template->html($page('article 261-4-1° du CGI')));
        $without = $template->html($page(null));
        self::assertStringNotContainsString('Exonération de TVA', $without);
        self::assertStringNotContainsString('%reference%', $without);
    }

    /** A quote writes its total out in words and says how to pay as an invoice does, each where the customer's settings ask. */
    public function testTheTotalInWordsAndHowToPayPrintWhereTheSettingsAsk(): void
    {
        self::bootKernel();
        $now = new \DateTimeImmutable('2026-10-07 09:00:00');
        $units = new InMemoryUnits();
        $taxes = new InMemoryTaxComponents();
        $establishments = new InMemoryEstablishments();
        $company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        new ProvisionCompany(ShippedFiscalPresets::presets(), $taxes, $units, $establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), new MockClock($now))->handle($company);
        $customer = Customer::create($company, 'CLI-0009', new CustomerProfile(CustomerKind::Company, 'Garage Martin'), null, new CustomerTaxRegime('FR', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
        $unit = $units->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($unit);
        $quote = Quote::create($company, $establishments->ofCompany($company->getId())[0], $customer, new QuoteHeader(), [
            new QuoteLineDetails(null, 'Réglage', '1', $unit, '200', null, []),
        ], $now);
        $totals = new QuoteTotals(ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::scales());
        $seller = SellerSnapshot::of($company, $quote->getEstablishment());
        $withIban = new SellerSnapshot($seller->name, $seller->legalForm, $seller->identifiers, $seller->address, $seller->phone, $seller->email, 'FR7630006000011234567890189', 'AGRIFRPP', $seller->currency, $seller->vatRegime);
        $page = static fn (?string $inWords, bool $howToPay): QuotePage => new QuotePage(
            $quote,
            $totals->of($quote),
            CustomerSnapshot::of($customer),
            $withIban,
            QuotePage::DRAFT,
            'fr',
            '',
            false,
            names: KeptNames::of($quote),
            amountInWords: $inWords,
            howToPay: $howToPay,
        );
        $template = static::getContainer()->get(QuoteTemplate::class);

        $asked = $template->html($page('deux cents euros', true));
        self::assertMatchesRegularExpression('#<p data-testid="amount-in-words">Arrêté le présent devis à la somme TTC de\x{00A0}: deux cents euros\.</p>#u', $asked);
        self::assertStringContainsString('data-testid="how-to-pay"', $asked);
        self::assertStringContainsString('<bdi>FR7630006000011234567890189</bdi>', $asked);
        self::assertStringNotContainsString('Référence à indiquer', $asked, 'a draft has no number to quote');

        $not = $template->html($page(null, false));
        self::assertStringNotContainsString('data-testid="amount-in-words"', $not);
        self::assertStringNotContainsString('data-testid="how-to-pay"', $not);
    }

    /** Who answered a quote prints among its facts, as who received prints on an invoice; nobody named, no line. */
    public function testWhoAnsweredPrintsAmongTheFacts(): void
    {
        self::bootKernel();
        $now = new \DateTimeImmutable('2026-10-07 09:00:00');
        $units = new InMemoryUnits();
        $taxes = new InMemoryTaxComponents();
        $establishments = new InMemoryEstablishments();
        $company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        new ProvisionCompany(ShippedFiscalPresets::presets(), $taxes, $units, $establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), new MockClock($now))->handle($company);
        $customer = Customer::create($company, 'CLI-0010', new CustomerProfile(CustomerKind::Company, 'Garage Martin'), null, new CustomerTaxRegime('FR', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
        $unit = $units->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($unit);
        $quote = Quote::create($company, $establishments->ofCompany($company->getId())[0], $customer, new QuoteHeader(), [
            new QuoteLineDetails(null, 'Réglage', '1', $unit, '200', null, []),
        ], $now);
        $totals = new QuoteTotals(ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::scales());
        $page = static fn (?string $receiver): QuotePage => new QuotePage(
            $quote,
            $totals->of($quote),
            CustomerSnapshot::of($customer),
            SellerSnapshot::of($company, $quote->getEstablishment()),
            null,
            'fr',
            '',
            false,
            names: KeptNames::of($quote),
            receiverName: $receiver,
        );
        $template = static::getContainer()->get(QuoteTemplate::class);

        self::assertStringContainsString('<div data-testid="received-by"><dt>Reçu par</dt><dd><bdi>Sami Trabelsi</bdi></dd></div>', $template->html($page('Sami Trabelsi')));
        self::assertStringNotContainsString('data-testid="received-by"', $template->html($page(null)));
    }
}
