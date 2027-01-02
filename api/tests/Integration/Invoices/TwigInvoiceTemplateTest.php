<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Invoices;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\DocumentNames;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Domain\Calculation\QuantityTotal;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\ValueObject\PrintedNames;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Customers\Domain\ValueObject\CustomerSnapshot;
use App\Module\Invoices\Application\InvoicePage;
use App\Module\Invoices\Application\InvoiceTotals;
use App\Module\Invoices\Application\Print\InvoiceMentions;
use App\Module\Invoices\Application\Print\InvoiceTemplate;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\ValueObject\InvoiceFigures;
use App\Module\Invoices\Domain\ValueObject\InvoiceHeader;
use App\Module\Invoices\Domain\ValueObject\InvoiceIssue;
use App\Module\Invoices\Domain\ValueObject\InvoiceLineDetails;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Shared\Domain\ValueObject\DocumentLayout;
use App\Shared\Domain\ValueObject\DocumentWatermark;
use App\Shared\Domain\ValueObject\PrintedPage;
use App\Shared\Domain\ValueObject\PrintSettings;
use App\Shared\Domain\ValueObject\WatermarkIntensity;
use App\Shared\Domain\ValueObject\WatermarkSpread;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tenancy\Domain\ValueObject\SellerSnapshot;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\KeptNames;
use App\Tests\Support\ShippedFiscalPresets;
use App\Texts\Domain\Model\TextOverride;
use App\Texts\Domain\ValueObject\TextAddress;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The invoice layout against a real draft, in every design (docs/SPEC.md § 7, 2026-10-01 23:30): whatever the layout and
 * the accent, every legal mention any preset prints is printed, filled, and the watermark is there. No database, no renderer.
 */
final class TwigInvoiceTemplateTest extends KernelTestCase
{
    private const string TEMPLATES = __DIR__.'/../../../templates/pdf';

    private Invoice $invoice;
    private InvoiceTotals $totals;

    protected function setUp(): void
    {
        $now = new \DateTimeImmutable('2026-10-07 09:00:00');
        $units = new InMemoryUnits();
        $taxes = new InMemoryTaxComponents();
        $establishments = new InMemoryEstablishments();
        $company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        new ProvisionCompany(ShippedFiscalPresets::presets(), $taxes, $units, $establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), new \Symfony\Component\Clock\MockClock($now))->handle($company);
        $customer = Customer::create($company, 'CLI-0007', new CustomerProfile(CustomerKind::Company, 'Garage Martin'), null, new CustomerTaxRegime('FR', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
        $unit = $units->ofCodeInCompany('C62', $company->getId());
        $vat = $taxes->ofCodeInCompany('TVA20', $company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        $this->invoice = Invoice::create($company, $establishments->ofCompany($company->getId())[0], $customer, new InvoiceHeader(), [new InvoiceLineDetails(null, 'Réglage du tour', '2', $unit, '150', null, [$vat])], [], $now);
        $this->totals = new InvoiceTotals(ShippedFiscalPresets::scales(), ShippedFiscalPresets::vatRoundingPoints(), ShippedFiscalPresets::stampOnCorrections());
    }

    public function testEveryLayoutPrintsEveryMentionFilledAndTheWatermark(): void
    {
        self::bootKernel();
        $translator = static::getContainer()->get(TranslatorInterface::class);
        [$keys, $parameters] = $this->everyMention();
        self::assertGreaterThanOrEqual(10, \count($keys), 'the mentions of both presets are found, so an empty set cannot pass');

        foreach (DocumentLayout::cases() as $layout) {
            foreach (['#1f6feb', '#ffd33d'] as $accent) {
                $html = $this->html(new DocumentDesign($layout, $accent), $keys, $parameters);

                self::assertStringContainsString('<body class="layout-'.$layout->value.'">', $html);
                self::assertStringContainsString('<div class="watermark" style="font-size: '.new DocumentWatermark()->wordSizePtFor('BROUILLON').'pt">BROUILLON</div>', $html, $layout->value);
                self::assertStringContainsString('--accent: '.$accent.';', $html);
                foreach ($keys as $key) {
                    // Each value filled in reads in its own direction (MentionExtension).
                    $text = strtr(htmlspecialchars($translator->trans($key, [], 'fiscal', 'fr'), \ENT_QUOTES), array_combine(
                        \array_map(static fn (string $name): string => "%$name%", array_keys($parameters[$key] ?? [])),
                        \array_map(static fn (string $value): string => '<bdi>'.htmlspecialchars($value, \ENT_QUOTES).'</bdi>', array_values($parameters[$key] ?? [])),
                    ));
                    self::assertStringContainsString('<p class="mention">'.$text.'</p>', $html, "$key in the $layout->value layout");
                }
                self::assertDoesNotMatchRegularExpression('/%[a-z_]+%/', $html);
            }
        }
    }

    /**
     * Every look the company may give the watermark: one copy keeps the markup documents always printed, several are
     * one word each, grouped in one block or one to a cell of a grid over the page, the word smaller as they grow,
     * each turned as far as the company chose and no other way.
     */
    public function testTheWatermarkPrintsInEachLookTheCompanyMayGiveIt(): void
    {
        self::bootKernel();
        $looks = 0;
        foreach (WatermarkIntensity::cases() as $intensity) {
            foreach (DocumentWatermark::COPIES as $copies) {
                foreach (WatermarkSpread::cases() as $spread) {
                    foreach (DocumentWatermark::TURNS as $turn) {
                        $look = new DocumentWatermark($intensity, $copies, $spread, $turn);
                        $html = $this->html(new DocumentDesign(watermark: $look), [], []);
                        $label = "$intensity->value $copies $spread->value {$turn}°";
                        ++$looks;

                        self::assertStringContainsString("text-align: center; transform: rotate(-{$turn}deg); font-size: 96pt; font-weight: 800; color: rgba(207, 34, 46, ".$look->opacity().'); letter-spacing: .1em; }', $html, $label);
                        // Every rule of the watermark that turns it turns it the company's way (the paid stamp's own tilt is not its).
                        preg_match_all('/\.watermark[^{]*\{[^}]*\}/', $html, $rules);
                        $turns = implode(' ', array_filter($rules[0], static fn (string $rule): bool => str_contains($rule, 'rotate(')));
                        self::assertSame(2, preg_match_all('/rotate\(/', $turns), $label);
                        self::assertSame(preg_match_all('/rotate\(/', $turns), substr_count($turns, "rotate(-{$turn}deg)"), "$label: every turn is the company's");
                        if (1 === $copies) {
                            self::assertStringContainsString('<div class="watermark" style="font-size: '.$look->wordSizePtFor('BROUILLON').'pt">BROUILLON</div>', $html, $label);
                            self::assertStringNotContainsString('watermark-many', $html, $label);
                            // One copy is one line centred on its own width: centred text wider than a box spanning the page
                            // overflows to one side, and a turned word keeps its flat width in layout.
                            self::assertStringContainsString(".watermark { inset-inline: auto; left: 50%; white-space: nowrap; transform: translateX(-50%) rotate(-{$turn}deg); }", $html, $label);
                            continue;
                        }
                        self::assertStringNotContainsString('white-space: nowrap; transform: translateX(-50%)', $html, "$label: that rule is one copy's");
                        self::assertStringContainsString('<div class="watermark watermark-many watermark-'.$spread->value.'" style="font-size: '.$look->wordSizePtFor('BROUILLON').'pt">'.str_repeat('<span>BROUILLON</span>', $copies).'</div>', $html, $label);
                        self::assertStringContainsString('.watermark-many { font-size: '.$look->wordSizePt().'pt; }', $html, $label);
                        [$columns, $rows] = $look->grid();
                        if (WatermarkSpread::Spread === $spread) {
                            self::assertStringContainsString(".watermark-spread { top: 0; bottom: 0; transform: none; display: grid; grid-template-columns: repeat($columns, minmax(0, 1fr)); grid-template-rows: repeat($rows, minmax(0, 1fr)); }", $html, $label);
                            self::assertStringContainsString(".watermark-spread span { display: flex; align-items: center; justify-content: center; transform: rotate(-{$turn}deg); }", $html, $label);
                            self::assertStringNotContainsString('.watermark-grouped', $html, $label);
                        } else {
                            self::assertStringContainsString(".watermark-grouped { inset-inline: auto; left: 50%; top: 50%; line-height: 1.4; transform: translate(-50%, -50%) rotate(-{$turn}deg); }", $html, $label);
                            self::assertStringNotContainsString('.watermark-spread', $html, $label);
                        }
                    }
                }
            }
        }
        self::assertSame(72, $looks);
    }

    /** The demo band lines up with the content: its side margins are the sheet's, read from where the renderer reads them. */
    public function testTheDemoBandKeepsTheSheetsSideMargins(): void
    {
        $twig = static::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $band = $twig->render('pdf/_demo_band.html.twig', ['demo' => true, 't' => 'pdf', 'locale' => 'fr']);

        self::assertSame(2, substr_count($band, \sprintf('width: calc(100%% - %sin); margin: 0 %sin;', 2 * PrintedPage::MARGIN_IN, PrintedPage::MARGIN_IN)), 'header and footer');
        self::assertSame('', trim($twig->render('pdf/_demo_band.html.twig', ['demo' => false, 't' => 'pdf', 'locale' => 'fr'])));
    }

    /** One partial draws every document's watermark, so no document can print it otherwise than the company set it. */
    public function testEveryDocumentDrawsItsWatermarkThroughTheOnePartial(): void
    {
        $drawn = 0;
        foreach (glob(self::TEMPLATES.'/*.twig') ?: [] as $template) {
            $source = (string) file_get_contents($template);
            if ('_watermark.html.twig' === basename($template)) {
                continue;
            }
            self::assertStringNotContainsString('class="watermark', $source, basename($template));
            $drawn += substr_count($source, "include 'pdf/_watermark.html.twig'");
        }
        self::assertSame(4, $drawn, 'the invoice, the quote, the delivery note and the order to a vendor');
    }

    public function testAChainedDocumentPrintsTheStartOfItsHashThoughItHasNoFooterAndADraftNone(): void
    {
        self::bootKernel();
        self::assertStringNotContainsString('data-testid="chain-fingerprint"', $this->html(new DocumentDesign(), [], []), 'a draft is in no chain');

        $now = new \DateTimeImmutable('2026-10-07 09:00:00');
        $this->invoice->issue(new InvoiceIssue('FAC-2026-00001', $now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($this->invoice)), fn (Invoice $issuing): InvoiceFigures => $this->totals->issued($issuing), $now);
        $this->invoice->seal(1, null);
        $hash = $this->invoice->getChainHash();
        self::assertNotNull($hash);
        self::assertNull($this->invoice->getFooter(), 'the company prints no footer text, and the fingerprint is printed all the same');

        $expected = implode(' ', str_split(substr($hash, 0, 16), 4));
        self::assertStringContainsString("<p class=\"fingerprint\" data-testid=\"chain-fingerprint\">Empreinte\u{a0}: $expected</p>", $this->html(new DocumentDesign(), [], [], watermark: null));
    }

    /**
     * An Arabic document reads right to left, and what it quotes in Latin letters or digits (a code, a number, an
     * address) is isolated, or the bidi algorithm reorders it: « +216 71 000 000 » would print its groups backwards.
     */
    public function testAnArabicInvoiceTurnsOverAndIsolatesWhatItQuotes(): void
    {
        self::bootKernel();

        $french = $this->html(new DocumentDesign(), [], []);
        $arabic = $this->html(new DocumentDesign(), [], [], language: 'ar');

        self::assertStringContainsString('<html lang="fr" dir="ltr">', $french);
        self::assertStringContainsString('<html lang="ar" dir="rtl">', $arabic);
        self::assertStringContainsString('<title>فاتورة </title>', $arabic);
        self::assertStringContainsString('<bdi>CLI-0007</bdi>', $arabic);
        self::assertStringContainsString('<bdi>Réglage du tour</bdi>', $arabic);
        self::assertStringContainsString('"Noto Sans Arabic"', $arabic);
        self::assertDoesNotMatchRegularExpression('/%[a-z_]+%/', $arabic);
        self::assertStringContainsString('<td><bdi>Unité</bdi></td>', $french);
        self::assertStringContainsString('<td><bdi>وحدة</bdi></td>', $arabic, 'a unit prints its name in the document\'s language');
    }

    /** The payment terms' days choose their noun's form: « À 1 jour », « Within 30 days », never both forms. */
    public function testThePaymentTermsCountTheirDaysInTheFormTheCountTakes(): void
    {
        self::bootKernel();
        foreach ([[1, 'fr', 'À 1 jour<'], [30, 'fr', 'À 30 jours<'], [1, 'en', 'Within 1 day<'], [30, 'en', 'Within 30 days<']] as [$days, $language, $said]) {
            $this->invoice = Invoice::create($this->invoice->getCompany(), $this->invoice->getEstablishment(), $this->invoice->getCustomer(), new InvoiceHeader(paymentTermsDays: $days), [new InvoiceLineDetails(null, 'Réglage du tour', '2', $this->invoice->getLines()[0]->getUnit(), '150', null, [])], [], new \DateTimeImmutable('2026-10-07 09:00:00'));
            $html = $this->html(new DocumentDesign(), [], [], language: $language);

            self::assertStringContainsString($said, $html, "$days days in $language");
            self::assertStringNotContainsString('jour|', $html);
            self::assertStringNotContainsString('day|', $html);
        }
    }

    /**
     * « Cancelled » across the page agrees with the document it stamps: an invoice is feminine in French and in Arabic,
     * where a quote or a delivery note sharing the plain word is not.
     */
    public function testACancelledInvoiceIsStampedInTheFeminine(): void
    {
        self::bootKernel();

        self::assertStringContainsString('<div class="watermark" style="font-size: '.new DocumentWatermark()->wordSizePtFor('ANNULÉE').'pt">ANNULÉE</div>', $this->html(new DocumentDesign(), [], [], watermark: InvoicePage::CANCELLED));
        self::assertStringContainsString('<div class="watermark" style="font-size: '.new DocumentWatermark()->wordSizePtFor('CANCELLED').'pt">CANCELLED</div>', $this->html(new DocumentDesign(), [], [], watermark: InvoicePage::CANCELLED, language: 'en'));
        self::assertStringContainsString('<div class="watermark" style="font-size: '.new DocumentWatermark()->wordSizePtFor('ملغاة').'pt">ملغاة</div>', $this->html(new DocumentDesign(), [], [], watermark: InvoicePage::CANCELLED, language: 'ar'));
    }

    /**
     * A rated tax prints its name in the document's language with the rate the document froze, which its name may already
     * say; a name saying another rate (a tax renamed since) never hides the rate charged.
     */
    public function testARatedTaxPrintsItsNameInTheDocumentsLanguageWithTheRateItFroze(): void
    {
        self::bootKernel();
        $space = "\u{a0}";

        $named = $this->html(new DocumentDesign(), [], [], language: 'ar', taxNames: ['TVA20' => 'أ.ق.م 20 %']);
        self::assertStringContainsString('<td><bdi>أ.ق.م 20 %</bdi></td>', $named, 'the line names its tax');
        self::assertStringContainsString('<td><bdi>أ.ق.م 20 %</bdi> <span class="muted">', $named, 'the summary row names its tax');
        self::assertStringNotContainsString('TVA20', $named);

        $renamed = $this->html(new DocumentDesign(), [], [], taxNames: ['TVA20' => 'TVA 13 %']);
        self::assertStringContainsString("<bdi>TVA 13 % (20{$space}%)</bdi>", $renamed);

        $unnamed = $this->html(new DocumentDesign(), [], []);
        self::assertStringContainsString("<bdi>TVA20 (20{$space}%)</bdi>", $unnamed, 'a code where no name is known');
    }

    /**
     * A line's taxes are each named in the document's language, set apart as the language lists them, and the
     * withholding is named with the rate it froze; with no name known, the withholding still says what it is.
     */
    public function testALinesTaxesAndTheWithholdingPrintTheirNamesInTheDocumentsLanguage(): void
    {
        self::bootKernel();
        $space = "\u{a0}";
        $now = new \DateTimeImmutable('2026-10-19 09:00:00');
        $units = new InMemoryUnits();
        $taxes = new InMemoryTaxComponents();
        $establishments = new InMemoryEstablishments();
        $company = new Company('Quincaillerie Ben Salah', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        new ProvisionCompany(ShippedFiscalPresets::presets(), $taxes, $units, $establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), new \Symfony\Component\Clock\MockClock($now))->handle($company);
        $customer = Customer::create($company, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Société Mansour'), null, new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
        $unit = $units->ofCodeInCompany('C62', $company->getId());
        $levy = $taxes->ofCodeInCompany('FODEC', $company->getId());
        $vat = $taxes->ofCodeInCompany('TVA19', $company->getId());
        $withholding = $taxes->ofCodeInCompany('RS1', $company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($levy);
        self::assertNotNull($vat);
        self::assertNotNull($withholding);
        $invoice = Invoice::create($company, $establishments->ofCompany($company->getId())[0], $customer, new InvoiceHeader(), [new InvoiceLineDetails(null, 'Perceuse', '1', $unit, '2000', null, [$levy, $vat])], [$withholding], $now);
        $figures = $this->totals->figures($invoice);
        self::assertNotSame([], $figures->withholdings, 'the invoice withholds something');
        $template = static::getContainer()->get(InvoiceTemplate::class);
        $page = static fn (string $language, bool $named): string => $template->html(new InvoicePage($invoice, $figures, CustomerSnapshot::of($customer), SellerSnapshot::of($company, $invoice->getEstablishment()), InvoicePage::DRAFT, $language, '', [], null, null, names: $named ? new DocumentNames($taxes)->now($company, $language, [$unit]) : KeptNames::of($invoice, $language)));

        $arabic = $page('ar', true);
        self::assertStringContainsString('<td><bdi>FODEC 1 %</bdi>، <bdi>أ.ق.م 19 %</bdi></td>', $arabic, 'the line, listed as Arabic lists');
        self::assertStringContainsString('<td><bdi>الخصم من المورد 1 %</bdi> <span class="muted">', $arabic, 'the withholding');

        $french = $page('fr', false);
        self::assertStringContainsString("<td><bdi>FODEC (1{$space}%)</bdi>, <bdi>TVA19 (19{$space}%)</bdi></td>", $french);
        self::assertStringContainsString("<td>Retenue à la source <bdi>RS1 (1{$space}%)</bdi> <span class=\"muted\">", $french, 'a withholding with no name known');
    }

    public function testAStampPrintsItsNameInTheDocumentsLanguageAndItsCodeWhenItHasNone(): void
    {
        self::bootKernel();
        $now = new \DateTimeImmutable('2026-10-19 09:00:00');
        $units = new InMemoryUnits();
        $taxes = new InMemoryTaxComponents();
        $establishments = new InMemoryEstablishments();
        $company = new Company('Quincaillerie Ben Salah', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        new ProvisionCompany(ShippedFiscalPresets::presets(), $taxes, $units, $establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), new \Symfony\Component\Clock\MockClock($now))->handle($company);
        $customer = Customer::create($company, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Société Mansour'), null, new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
        $unit = $units->ofCodeInCompany('C62', $company->getId());
        $stamp = $taxes->ofCodeInCompany('TIMBRE', $company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($stamp);
        $invoice = Invoice::create($company, $establishments->ofCompany($company->getId())[0], $customer, new InvoiceHeader(), [new InvoiceLineDetails(null, 'Vis', '2', $unit, '1', null, [])], [$stamp], $now);
        $figures = $this->totals->figures($invoice);
        $template = static::getContainer()->get(InvoiceTemplate::class);

        self::assertStringContainsString('<td><bdi>معلوم الطابع الجبائي</bdi></td>', $template->html(new InvoicePage($invoice, $figures, CustomerSnapshot::of($customer), SellerSnapshot::of($company, $invoice->getEstablishment()), InvoicePage::DRAFT, 'ar', '', [], null, null, names: new PrintedNames(KeptNames::of($invoice, 'ar')->units, ['TIMBRE' => 'معلوم الطابع الجبائي']))));
        self::assertStringContainsString('<td><bdi>TIMBRE</bdi></td>', $template->html(new InvoicePage($invoice, $figures, CustomerSnapshot::of($customer), SellerSnapshot::of($company, $invoice->getEstablishment()), InvoicePage::DRAFT, 'ar', '', [], null, null, names: KeptNames::of($invoice, 'ar'))));
    }

    public function testTheClassicDesignByDefaultPrintsInTheInkDocumentsAlwaysPrintedIn(): void
    {
        self::bootKernel();
        $html = $this->html(new DocumentDesign(), [], []);

        foreach (['<body class="layout-classic">', '--accent: #1f2328;', '--accent-text: #1f2328;', '--accent-ink: #ffffff;'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
    }

    public function testADepositInvoiceIsTitledAsOne(): void
    {
        self::bootKernel();
        $line = $this->invoice->getLines()[0];
        $this->invoice = Invoice::create($this->invoice->getCompany(), $this->invoice->getEstablishment(), $this->invoice->getCustomer(), new InvoiceHeader(), [new InvoiceLineDetails(null, 'Acompte de 30 % sur le devis DEV-2026-00001', '1', $line->getUnit(), '90', null, [$line->getTaxes()[0]->getTaxComponent()])], [], new \DateTimeImmutable('2026-10-07 09:00:00'), deposit: true);

        $html = $this->html(new DocumentDesign(), [], []);

        self::assertStringContainsString('<title>Facture d’acompte </title>', $html);
    }

    /** The printed labels are the company's own wording where it gave one, the installation's under it. */
    public function testTheInvoicePrintsTheWordingOfTheCompanyItIsWrittenFor(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $company = $this->invoice->getCompany();
        $em->persist($company);
        $em->persist(new TextOverride(null, new TextAddress('fr', 'pdf', 'invoice.title'), 'Facture de vente', 'Facture', new \DateTimeImmutable()));
        $em->persist(new TextOverride($company, new TextAddress('fr', 'pdf', 'invoice.title'), 'Facture client', 'Facture', new \DateTimeImmutable()));
        $em->flush();

        self::assertStringContainsString('<title>Facture client </title>', $this->html(new DocumentDesign(), [], []));
    }

    public function testALineDiscountIsPrintedAsItWasGivenAsARateOrAnAmount(): void
    {
        self::bootKernel();
        $line = $this->invoice->getLines()[0];
        $tax = [$line->getTaxes()[0]->getTaxComponent()];
        $this->invoice = Invoice::create($this->invoice->getCompany(), $this->invoice->getEstablishment(), $this->invoice->getCustomer(), new InvoiceHeader(), [
            new InvoiceLineDetails(null, 'Réglage', '2', $line->getUnit(), '150', '10', $tax),
            new InvoiceLineDetails(null, 'Pose', '1', $line->getUnit(), '80', null, $tax, discountAmount: '12.5'),
        ], [], new \DateTimeImmutable('2026-10-07 09:00:00'));

        $html = $this->html(new DocumentDesign(), [], []);

        self::assertMatchesRegularExpression('#<td class="number">10\s%</td>#u', $html, 'a rate with its sign');
        self::assertMatchesRegularExpression('#<td class="number">12,50</td>#u', $html, 'an amount as money is written');
    }

    public function testACreditNotePrintsTheDocumentDiscountItGivesBackThoughItTakesNoneOfItsOwn(): void
    {
        self::bootKernel();
        self::assertStringNotContainsString('<td>Remise</td>', $this->html(new DocumentDesign(), [], []), 'a document with no discount prints no discount row');
        $now = new \DateTimeImmutable('2026-10-07 09:00:00');
        $line = $this->invoice->getLines()[0];
        $invoice = Invoice::create($this->invoice->getCompany(), $this->invoice->getEstablishment(), $this->invoice->getCustomer(), new InvoiceHeader(discountAmount: '30'), [
            new InvoiceLineDetails(null, 'Réglage du tour', '2', $line->getUnit(), '150', null, [$line->getTaxes()[0]->getTaxComponent()]),
        ], [], $now);
        $invoice->issue(new InvoiceIssue('FAC-2026-00001', $now, 30, 'fr', [], null, null, null, new PrintSettings('', 'auto', 'auto'), KeptNames::of($invoice)), fn (Invoice $issuing): InvoiceFigures => $this->totals->issued($issuing), $now);
        $this->invoice = Invoice::creditNoteFor($invoice, 'Retour', $now);
        self::assertNull($this->invoice->getHeader()->discountAmount, 'the credit note has no discount of its own');

        $html = $this->html(new DocumentDesign(), [], []);

        self::assertMatchesRegularExpression('#<td>Remise</td><td class="number">30,00</td>#u', $html, 'what it gives back of the invoice\'s discount is printed, against its negative lines as on the screen');
        self::assertMatchesRegularExpression('#<td>Total HT après remise</td><td class="number">-270,00</td>#u', $html, 'and what the lines come to after it, the base its VAT is worked on');
    }

    public function testWhatTheDiscountsSaveIsPrintedUnderTheTotalsOnlyWhenGiven(): void
    {
        self::bootKernel();

        self::assertStringNotContainsString('data-testid="savings"', $this->html(new DocumentDesign(), [], []));
        self::assertMatchesRegularExpression('#<p data-testid="savings">Vous économisez 42,50 HT grâce aux remises\.</p>#u', $this->html(new DocumentDesign(), [], [], '42.500'));
    }

    public function testWhatTheLinesComeToInEachUnitIsPrintedUnderThemWithEachUnitsDecimals(): void
    {
        self::bootKernel();

        self::assertStringNotContainsString('data-testid="quantities"', $this->html(new DocumentDesign(), [], []));
        $html = $this->html(new DocumentDesign(), [], [], quantities: [new QuantityTotal('pièce', 0, '12'), new QuantityTotal('kg', 3, '3.5')]);
        self::assertMatchesRegularExpression('#data-testid="quantities">Quantités\x{00A0}: 12 <bdi>pièce</bdi> · 3,500 <bdi>kg</bdi></p>#u', $html);
    }

    /**
     * A layout restyles the one content every document prints; it may not take any of it away. Its rules never hide,
     * fade or move anything, and never touch the watermark or a mention.
     */
    public function testTheLogoPrintsAtTheDesignsSizeInEveryLayoutKeptInProportionUnlessFreed(): void
    {
        foreach (DocumentLayout::cases() as $layout) {
            $html = $this->html(new DocumentDesign($layout, DocumentDesign::DEFAULT_ACCENT, 60, 25), [], []);
            self::assertStringContainsString('.logo { display: block; width: 60mm; height: 25mm; object-fit: contain;', $html, $layout->value);
            $freed = $this->html(new DocumentDesign($layout, DocumentDesign::DEFAULT_ACCENT, 60, 25, false), [], []);
            self::assertStringContainsString('.logo { display: block; width: 60mm; height: 25mm; object-fit: fill;', $freed, $layout->value);
            // No layout shrinks it on its own: the size is the company's.
            self::assertDoesNotMatchRegularExpression('/\.layout-[a-z]+ \.logo/', $html, $layout->value);
        }
    }

    public function testNoLayoutRuleCanTakeAnythingOffThePage(): void
    {
        $rules = array_filter(
            explode("\n", (string) file_get_contents(self::TEMPLATES.'/_document.css.twig')),
            static fn (string $line): bool => str_starts_with(trim($line), '.layout-'),
        );
        self::assertGreaterThanOrEqual(10, \count($rules), 'the layouts are found');
        foreach ($rules as $rule) {
            self::assertDoesNotMatchRegularExpression('/display:\s*none|visibility|opacity|position|transform|watermark|mention|font-size:\s*0|height:\s*0|overflow|clip|z-index|content:/i', $rule);
        }
    }

    /** @return array{list<string>, array<string, array<string, string>>} every mention of every preset, filled where it waits */
    private function everyMention(): array
    {
        $presets = static::getContainer()->get(FiscalPresets::class);
        $keys = [];
        foreach ($presets->keys() as $code) {
            $preset = $presets->get($code);
            $keys = [...$keys, ...$preset->invoiceMentions];
            foreach ([...$preset->customerTaxRegimes, ...$preset->companyVatRegimes] as $regime) {
                if (null !== $regime->mentionKey) {
                    $keys[] = $regime->mentionKey;
                }
            }
        }
        $keys = array_values(array_unique($keys));
        $values = ['rate' => '12 % l’an', 'reference' => 'article 261-4-4° du CGI'];
        self::assertSame(array_keys(InvoiceMentions::DATA), array_keys($values), 'every datum a mention may wait for is filled here');

        return [$keys, ['fiscal.mention.fr.late_payment' => ['rate' => $values['rate']], 'fiscal.mention.fr.exempt' => ['reference' => $values['reference']]]];
    }

    /** Every printed document names the seller through one place, which prints a legal form the name already ends with once. */
    public function testTheSellerIsNamedWithItsLegalFormOnceOnEveryDocument(): void
    {
        self::bootKernel();
        $this->invoice->getCompany()->reviseProfile(new CompanyProfile(legalName: 'Atelier Durand SAS', legalForm: 'SAS'), new \DateTimeImmutable());

        self::assertStringContainsString('<div class="company-name"><bdi>Atelier Durand SAS</bdi></div>', $this->html(new DocumentDesign(), [], []));
        foreach (['invoice', 'quote', 'delivery_note', 'statement'] as $document) {
            $source = (string) file_get_contents(self::TEMPLATES.'/'.$document.'.html.twig');
            self::assertStringContainsString('{{ seller.printedName }}', $source, $document);
            self::assertStringNotContainsString('seller.legalForm', $source, $document);
        }
    }

    /**
     * @param list<string>                                   $keys
     * @param array<string, array<string, string>>           $parameters
     * @param list<QuantityTotal>                            $quantities
     * @param InvoicePage::DRAFT|InvoicePage::CANCELLED|null $watermark
     * @param array<string, string>                          $taxNames
     */
    private function html(DocumentDesign $design, array $keys, array $parameters, ?string $savings = null, array $quantities = [], ?string $watermark = InvoicePage::DRAFT, string $language = 'fr', array $taxNames = []): string
    {
        $template = static::getContainer()->get(InvoiceTemplate::class);
        $company = $this->invoice->getCompany();

        return $template->html(new InvoicePage(
            $this->invoice,
            $this->totals->figures($this->invoice),
            CustomerSnapshot::of($this->invoice->getCustomer()),
            SellerSnapshot::of($company, $this->invoice->getEstablishment()),
            $watermark,
            $language,
            '',
            $keys,
            null,
            null,
            mentionParameters: $parameters,
            design: $design,
            savings: $savings,
            quantities: $quantities,
            names: new PrintedNames(KeptNames::of($this->invoice, $language)->units, $taxNames),
        ));
    }
}
