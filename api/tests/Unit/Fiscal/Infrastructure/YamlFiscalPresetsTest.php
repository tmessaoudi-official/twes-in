<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Fiscal\Infrastructure;

use App\Fiscal\Application\Preset\PresetRegime;
use App\Fiscal\Application\Preset\UnknownFiscalPreset;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\ValueObject\IdentifierCheck;
use App\Fiscal\Domain\ValueObject\StampOnCorrection;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Fiscal\Infrastructure\Preset\InvalidFiscalPreset;
use App\Fiscal\Infrastructure\Preset\YamlFiscalPresets;
use App\Shared\Infrastructure\Intl\CatalogueLanguages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The fiscal presets are data a mistake in which becomes a wrong invoice, so each file is validated when it is
 * read, and a refusal names the file and the rule it breaks (docs/SPEC.md § 3 Fiscal presets).
 */
final class YamlFiscalPresetsTest extends TestCase
{
    private const string SHIPPED = __DIR__.'/../../../../config/fiscal';
    private const string REMOVE = "\0remove";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/twes-presets-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testTheShippedPresetsLoad(): void
    {
        $presets = new YamlFiscalPresets(self::SHIPPED, \App\Tests\Support\ShippedLanguages::catalogue());

        self::assertSame(['FR', 'TN'], $presets->keys());
        $tn = $presets->get('TN');
        self::assertSame('TN', $tn->country);
        self::assertSame('TND', $tn->currency);
        self::assertSame('Africa/Tunis', $tn->timezone);
        self::assertSame(3, $tn->minorUnit);
        self::assertSame(RoundingPoint::PerRateGroup, $tn->vatRoundingPoint);
        self::assertSame([RoundingPoint::PerRateGroup, RoundingPoint::PerLine], $tn->vatRoundingPoints, 'no Tunisian text says where VAT is rounded');
        self::assertSame([RoundingPoint::PerRateGroup], $presets->get('FR')->vatRoundingPoints, 'EN 16931 rounds once per category');
        self::assertSame(TaxBasis::Exclusive, $tn->taxBasis);

        $fodec = $tn->component('FODEC');
        self::assertSame(TaxKind::PercentageLine, $fodec->kind);
        self::assertSame(TaxFamily::Levy, $fodec->family);
        self::assertSame('1', $fodec->rate);
        self::assertTrue($fodec->entersVatBase);
        self::assertFalse($fodec->isDefault);
        self::assertSame('FODEC 1 %', $fodec->names['fr']);
        self::assertSame('1.000', $tn->component('TIMBRE')->amount);
        self::assertSame('1000.000', $tn->component('RS1')->threshold);
        self::assertSame(StampOnCorrection::GivenBackOnce, $tn->stampOnCorrection, 'what a credit note does with the stamp is the country\'s');
        self::assertSame(
            ['standard', 'exempt', 'suspended', 'export'],
            \array_map(static fn (PresetRegime $regime) => $regime->code, $tn->customerTaxRegimes),
        );
        self::assertSame([TaxFamily::Vat], $tn->customerTaxRegimes[1]->excludedFamilies);
        // A company under the « forfaitaire » regime is outside VAT unless it opts in, and owes any VAT it writes on an
        // invoice (Code de la TVA art. 2-I, docs/fiscal/TN.md § 9a): its documents charge none and say why.
        self::assertSame(
            [['standard', [], null], ['forfaitaire', [TaxFamily::Vat], 'fiscal.mention.tn.forfaitaire']],
            \array_map(static fn (PresetRegime $regime) => [$regime->code, $regime->excludedFamilies, $regime->mentionKey], $tn->companyVatRegimes),
        );
        self::assertSame('C62', $tn->units[0]->code);
        self::assertSame('000', $tn->establishment->defaultCode);
        self::assertSame('^[0-9]{3}$', $tn->establishment->codePattern);

        $fr = $presets->get('FR');
        self::assertSame(2, $fr->minorUnit);
        self::assertSame('00001', $fr->establishment->defaultCode);
        self::assertSame('^[0-9]{5}$', $fr->establishment->codePattern);
        self::assertSame('5.5', $fr->component('TVA5_5')->rate);
        self::assertSame('fiscal.mention.fr.franchise', $fr->companyVatRegimes[1]->mentionKey);
        self::assertSame([IdentifierCheck::Luhn, IdentifierCheck::Luhn, IdentifierCheck::FrenchVatKey], \array_map(static fn ($identifier) => $identifier->check, $fr->identifiers));
        self::assertEquals([new \App\Fiscal\Application\Preset\PresetCheckAlternative('356000000', IdentifierCheck::DigitSumFive)], $fr->identifiers[1]->checkAlternatives, "La Poste's SIRETs, FR.md § 5");
        self::assertNull($tn->identifiers[0]->check, "the matricule fiscal's check letter is not sourced (docs/fiscal/TN.md § 8)");
        // Every other member state's VAT number, by the prefix VIES gives it (Greece is EL), and Northern Ireland's.
        self::assertSame(
            ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI'],
            array_keys($fr->identifiers[2]->foreignPatterns),
        );
        self::assertSame([], $tn->identifiers[0]->foreignPatterns);
        self::assertSame(['fiscal.mention.fr.late_payment', 'fiscal.mention.fr.recovery_indemnity', 'fiscal.mention.fr.no_early_discount'], $fr->invoiceMentions);
        // The fields France's law adds to an invoice (docs/fiscal/FR.md § 4a), which Tunisia's does not ask for.
        self::assertTrue($fr->invoiceFields->operationCategory);
        self::assertSame('fiscal.mention.fr.vat_on_debits', $fr->invoiceFields->vatOnDebitsMentionKey);
        self::assertSame('every_invoice', $fr->invoiceFields->vatOnDebitsMentionScope, 'the mention follows the option, every invoice (SPEC § 7, 2026-11-18 11:25)');
        self::assertTrue($fr->invoiceFields->offersVatOnDebits());
        self::assertTrue($fr->invoiceFields->exemptionMentions, 'the reference of the provision exempting a sale (CGI ann. II art. 242 nonies A, I 12°)');
        self::assertFalse($tn->invoiceFields->operationCategory);
        self::assertFalse($tn->invoiceFields->exemptionMentions, 'no Tunisian text asks a mention for an exempt sale (docs/fiscal/TN.md § 7)');
        self::assertNull($tn->invoiceFields->vatOnDebitsMentionKey);
        self::assertFalse($tn->invoiceFields->offersVatOnDebits());
        // Paying the stamp on declaration prints CDET art. 127's mention, with the authorization when the company holds
        // one (docs/fiscal/TN.md § 4): Tunisia's preset offers it, France's has no such stamp.
        self::assertSame(['fiscal.mention.tn.stamp_on_declaration', 'fiscal.mention.tn.stamp_on_declaration_authorized'], [$tn->invoiceFields->stampOnDeclarationMentionKey, $tn->invoiceFields->stampOnDeclarationAuthorizedMentionKey]);
        self::assertTrue($tn->invoiceFields->offersStampOnDeclaration());
        self::assertFalse($fr->invoiceFields->offersStampOnDeclaration());
        // Which e-invoice formats a country's invoices are written in is its law's, so its preset's: France's Factur-X
        // (docs/fiscal/FR.md § 9); Tunisia's El Fatoora is not built (docs/fiscal/TN.md § 12).
        self::assertSame(['factur_x'], $fr->eInvoicingFormats);
        self::assertSame([], $tn->eInvoicingFormats);
        // A sale under VAT suspension is made on the customer's purchase attestation, whose number and date its invoice
        // carries (Code de la TVA art. 11-I, art. 18-II): a regime says so, never the code; France has no such regime.
        self::assertSame(['suspended'], self::attested($tn->customerTaxRegimes));
        self::assertSame([], self::attested([...$fr->customerTaxRegimes, ...$tn->companyVatRegimes, ...$fr->companyVatRegimes]));
        self::assertSame([true, false, false], [$tn->asksPurchaseAttestation('suspended'), $tn->asksPurchaseAttestation('standard'), $tn->asksPurchaseAttestation('no_such_regime')]);

        // What a regime removing VAT means in an EN 16931 invoice (BT-118, BT-121): declared where the article is known,
        // left undeclared where it is not ("exempt" names no article), and absent from a preset that has no e-invoicing yet.
        $vat = static fn (PresetRegime $regime): array => [$regime->code, $regime->vatCategory, $regime->vatExemptionCode];
        self::assertSame(
            [['standard', null, null], ['exempt', null, null], ['intra_eu', 'K', 'VATEX-EU-IC'], ['export', 'G', 'VATEX-EU-G']],
            \array_map($vat, $fr->customerTaxRegimes),
        );
        self::assertSame([['standard', null, null], ['franchise', 'E', 'VATEX-FR-FRANCHISE']], \array_map($vat, $fr->companyVatRegimes));
        self::assertSame([null], array_values(array_unique(\array_map(static fn (PresetRegime $regime) => $regime->vatCategory, [...$tn->customerTaxRegimes, ...$tn->companyVatRegimes]))));
    }

    public function testAnExemptionCodeIsAVatexCode(): void
    {
        $preset = Yaml::parseFile(self::SHIPPED.'/TN.yaml');
        $preset = self::edit($preset, 'customer_tax_regimes.1.vat_category', 'E');
        $this->writeTunisia(self::edit($preset, 'customer_tax_regimes.1.vat_exemption_code', 'article 262'));

        $this->expectException(InvalidFiscalPreset::class);
        $this->expectExceptionMessage('vat_exemption_code');
        (new YamlFiscalPresets($this->dir, \App\Tests\Support\ShippedLanguages::catalogue()))->get('TN');
    }

    public function testARegimeDeclaringItsVatCategoryAndCodeLoads(): void
    {
        // The control for the case above and the refusals below: the two keys together, well formed, are accepted.
        $preset = Yaml::parseFile(self::SHIPPED.'/TN.yaml');
        $preset = self::edit($preset, 'customer_tax_regimes.3.vat_category', 'G');
        $this->writeTunisia(self::edit($preset, 'customer_tax_regimes.3.vat_exemption_code', 'VATEX-EU-G'));

        $export = (new YamlFiscalPresets($this->dir, \App\Tests\Support\ShippedLanguages::catalogue()))->get('TN')->customerTaxRegimes[3];
        self::assertSame(['export', 'G', 'VATEX-EU-G'], [$export->code, $export->vatCategory, $export->vatExemptionCode]);
    }

    public function testAPresetNobodyWroteIsUnknown(): void
    {
        $presets = new YamlFiscalPresets(self::SHIPPED, \App\Tests\Support\ShippedLanguages::catalogue());

        self::assertFalse($presets->has('DE'));
        self::assertTrue($presets->has('TN'));
        $this->expectException(UnknownFiscalPreset::class);
        $presets->get('DE');
    }

    public function testAnUntouchedCopyLoads(): void
    {
        // The control for the refusals below: dumping and re-reading a valid preset is not itself what breaks it.
        $this->writeTunisia(Yaml::parseFile(self::SHIPPED.'/TN.yaml'));

        self::assertSame('TND', (new YamlFiscalPresets($this->dir, \App\Tests\Support\ShippedLanguages::catalogue()))->get('TN')->currency);
    }

    /**
     * A typo in an identifier is refused with the hint under its field, so the hint shows the example in every language
     * the screens speak: without it a French SIREN refused reads only « n'a pas le format attendu ».
     */
    public function testEveryShippedIdentifierHintShowsItsExampleInEveryLanguage(): void
    {
        $presets = new YamlFiscalPresets(self::SHIPPED, \App\Tests\Support\ShippedLanguages::catalogue());
        $read = 0;
        foreach ($presets->keys() as $country) {
            foreach ($presets->get($country)->identifiers as $identifier) {
                self::assertNotNull($identifier->hintKey, "$country {$identifier->key} has no hint");
                foreach (['fr', 'en', 'ar'] as $language) {
                    $text = Yaml::parseFile(__DIR__."/../../../../translations/fiscal.$language.yaml");
                    foreach (explode('.', $identifier->hintKey) as $key) {
                        self::assertIsArray($text, "fiscal.$language.yaml has no {$identifier->hintKey}");
                        $text = $text[$key] ?? null;
                    }
                    self::assertIsString($text, "fiscal.$language.yaml has no {$identifier->hintKey}");
                    self::assertStringContainsString('%example%', $text, "$language {$identifier->hintKey}");
                    ++$read;
                }
            }
        }
        self::assertGreaterThanOrEqual(12, $read, 'every identifier of both presets, in three languages');
    }

    /** A language documents print in is an entry of the catalogue: a preset then names its taxes and units in it too. */
    public function testALanguageAddedToTheCatalogueIsOneAPresetNamesThingsIn(): void
    {
        $catalogue = json_decode((string) file_get_contents(__DIR__.'/../../../../config/languages.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($catalogue);
        $languages = $catalogue['languages'] ?? null;
        self::assertIsArray($languages);
        $catalogue['languages'] = \array_map(static function (mixed $language): array {
            self::assertIsArray($language);

            return 'ar' === ($language['tag'] ?? null) ? [...$language, 'documents' => true] : $language;
        }, $languages);
        file_put_contents($this->dir.'/languages.json', json_encode($catalogue, \JSON_THROW_ON_ERROR));
        $preset = Yaml::parseFile(self::SHIPPED.'/TN.yaml');
        self::assertIsArray($preset);
        foreach (['tax_components', 'units'] as $list) {
            self::assertIsArray($preset);
            $entries = $preset[$list] ?? null;
            self::assertIsArray($entries);
            foreach (array_keys($entries) as $i) {
                $preset = self::edit($preset, "$list.$i.names.ar", 'اسم');
            }
        }
        $this->writeTunisia($preset);

        $tunisia = (new YamlFiscalPresets($this->dir, new CatalogueLanguages($this->dir.'/languages.json')))->get('TN');

        self::assertSame('اسم', $tunisia->taxComponents[0]->names['ar'] ?? null);
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function brokenPresets(): iterable
    {
        yield 'a kind outside the closed set' => ['tax_components.0.kind', 'percentage_total', 'kind'];
        yield 'a family that does not match its kind' => ['tax_components.0.family', 'stamp', 'family'];
        yield 'a percentage tax without a rate' => ['tax_components.0.rate', self::REMOVE, 'rate'];
        yield 'a rate with more decimals than a rate column holds' => ['tax_components.0.rate', '19.0001', 'rate'];
        yield 'a fixed charge written finer than the currency' => ['tax_components.4.amount', '1.0000', 'amount'];
        yield 'a fixed charge carrying a rate' => ['tax_components.4.rate', '1', 'rate'];
        yield 'a withholding without a threshold' => ['tax_components.5.threshold', self::REMOVE, 'threshold'];
        yield 'a VAT that claims to enter the VAT base' => ['tax_components.0.enters_vat_base', true, 'enters_vat_base'];
        yield 'a component code used twice' => ['tax_components.1.code', 'TVA19', 'TVA19'];
        yield 'a component code that is not a code' => ['tax_components.1.code', 'tva 13', 'code'];
        yield 'a name missing its English' => ['tax_components.0.names.en', self::REMOVE, 'en'];
        yield 'an identifier pattern that does not compile' => ['identifiers.0.pattern', '([0-9]', 'pattern'];
        yield 'an identifier check the product does not implement' => ['identifiers.0.check', 'mod23', 'check'];
        yield 'an identifier without the example a guide shows' => ['identifiers.0.example', self::REMOVE, 'example'];
        yield 'an identifier without the hint that shows its example' => ['identifiers.0.hint_key', self::REMOVE, 'hint_key'];
        yield 'an identifier example its own pattern refuses' => ['identifiers.0.example', '1234567A', 'example'];
        yield 'an identifier example its own check refuses' => ['identifiers.0.check', 'luhn', 'example'];
        yield 'a foreign pattern for the preset’s own country' => ['identifiers.0.foreign_patterns', ['TN' => '^TN[0-9]{9}$'], 'foreign_patterns.TN'];
        yield 'a foreign pattern that is not its prefix’s' => ['identifiers.0.foreign_patterns', ['DE' => '^AT[0-9]{9}$'], 'foreign_patterns.DE'];
        yield 'a foreign pattern open at its end' => ['identifiers.0.foreign_patterns', ['DE' => '^DE[0-9]{9}'], 'foreign_patterns.DE'];
        yield 'a foreign pattern that does not compile' => ['identifiers.0.foreign_patterns', ['DE' => '^DE([0-9]{9}$'], 'foreign_patterns.DE'];
        yield 'a foreign prefix that is not two capitals' => ['identifiers.0.foreign_patterns', ['de' => '^de[0-9]{9}$'], 'foreign_patterns.de'];
        yield 'a regime excluding a family that does not exist' => ['customer_tax_regimes.1.excluded_families', ['tva'], 'excluded_families'];
        yield 'a regime code used twice' => ['customer_tax_regimes.1.code', 'standard', 'standard'];
        yield 'a translation key outside the fiscal domain' => ['customer_tax_regimes.1.mention_key', 'mention.exempt', 'mention_key'];
        yield 'a regime removing VAT that claims VAT is charged' => ['customer_tax_regimes.1.vat_category', 'S', 'vat_category'];
        yield 'a VAT category the standard does not have' => ['customer_tax_regimes.1.vat_category', 'X', 'vat_category'];
        yield 'a VAT category without its exemption code' => ['customer_tax_regimes.1.vat_category', 'E', 'vat_exemption_code'];
        yield 'an exemption code without its VAT category' => ['customer_tax_regimes.1.vat_exemption_code', 'VATEX-EU-G', 'vat_category'];
        yield 'a minor unit the currency does not have' => ['minor_unit', 2, 'minor_unit'];
        yield 'a currency that does not exist' => ['currency', 'XXQ', 'currency'];
        yield 'a time zone that does not exist' => ['timezone', 'Mars/Olympus', 'timezone'];
        yield 'an offset where a zone is named' => ['timezone', '+01:00', 'timezone'];
        yield 'a file named for another country' => ['country', 'FR', 'country'];
        yield 'a unit with more decimals than a quantity holds' => ['units.0.decimals', 4, 'decimals'];
        yield 'a unit code used twice' => ['units.1.code', 'C62', 'C62'];
        yield 'a rounding point that does not exist' => ['rounding.vat_point', 'per_document', 'vat_point'];
        yield 'an allowed rounding point that does not exist' => ['rounding.vat_points', ['per_rate_group', 'per_document'], 'vat_points'];
        yield 'no rounding point allowed' => ['rounding.vat_points', [], 'vat_points'];
        yield 'no list of the rounding points allowed' => ['rounding.vat_points', self::REMOVE, 'vat_points'];
        yield 'a default rounding point the preset does not allow' => ['rounding.vat_points', ['per_line'], 'vat_points'];
        yield 'a stamp rule on corrections that does not exist' => ['corrections.stamp', 'refunded', 'stamp'];
        yield 'no stamp rule on corrections' => ['corrections', self::REMOVE, 'corrections'];
        yield 'a document language the product does not speak' => ['document_languages', ['de'], 'document_languages'];
        yield 'a default basis the preset does not allow' => ['rounding.tax_basis', 'inclusive', 'tax_bases'];
        yield 'a basis that does not exist' => ['rounding.tax_basis', 'mixed', 'tax_basis'];
        yield 'an allowed basis that does not exist' => ['rounding.tax_bases', ['exclusive', 'mixed'], 'tax_bases'];
        yield 'no basis allowed' => ['rounding.tax_bases', [], 'tax_bases'];
        yield 'no list of the bases allowed' => ['rounding.tax_bases', self::REMOVE, 'tax_bases'];
        yield 'a rounding rule nothing computes' => ['rounding.mode', 'half_even', 'mode'];
        yield 'a holder the product does not know' => ['identifiers.0.required_for', ['company', 'busines_customer'], 'required_for'];
        yield 'a numbering format without its sequence' => ['numbering.invoice.format', 'FAC-{YYYY}', 'format'];
        yield 'a numbering format with a token the product does not know' => ['numbering.invoice.format', 'FAC-{DD}-{SEQ}', 'format'];
        yield 'a reset period that does not exist' => ['numbering.invoice.reset', 'weekly', 'reset'];
        yield 'an establishment without its default code' => ['establishment.default_code', self::REMOVE, 'default_code'];
        yield 'a default establishment code outside its own pattern' => ['establishment.default_code', '12', 'default_code'];
        yield 'an establishment code pattern that does not compile' => ['establishment.code_pattern', '([0-9]', 'code_pattern'];
        yield 'a débits mention outside the fiscal domain' => ['invoice_fields', ['vat_on_debits' => ['mention_key' => 'mention.debits']], 'mention_key'];
        yield 'a débits mention scope that does not exist' => ['invoice_fields', ['vat_on_debits' => ['mention_key' => 'fiscal.mention.fr.vat_on_debits', 'mention_scope' => 'goods_only']], 'mention_scope'];
        yield 'a stamp-on-declaration mention outside the fiscal domain' => ['invoice_fields', ['stamp_on_declaration' => ['mention_key' => 'mention.stamp', 'authorized_mention_key' => 'fiscal.mention.tn.stamp_on_declaration_authorized']], 'mention_key'];
        yield 'a stamp-on-declaration mention without its authorized wording' => ['invoice_fields', ['stamp_on_declaration' => ['mention_key' => 'fiscal.mention.tn.stamp_on_declaration']], 'authorized_mention_key'];
        yield 'an invoice field the product does not know' => ['invoice_fields', ['delivery_address' => true], 'delivery_address'];
        yield 'an answer to a part not fitting that does not exist' => ['identifiers.0.parts.2.on_mismatch', 'ignore', 'on_mismatch'];
        yield 'digits kept when they do not fit' => ['identifiers.0.parts.0.on_mismatch', 'mark', 'on_mismatch'];
        yield 'an establishment kept when it does not fit' => ['identifiers.0.parts.4.on_mismatch', 'mark', 'on_mismatch'];
        yield 'a letter part that also lets a digit through, kept when it does not fit' => ['identifiers.0.parts.2', ['name' => 'vat_code', 'pattern' => '[ABDNP0-9]', 'on_mismatch' => 'mark'], 'on_mismatch'];
        yield 'a letter part that also lets two letters through, kept when it does not fit' => ['identifiers.0.parts.2', ['name' => 'vat_code', 'pattern' => '[ABDNP]{1,2}', 'on_mismatch' => 'mark'], 'on_mismatch'];
        yield 'a letter part that also lets a small letter through, kept when it does not fit' => ['identifiers.0.parts.2', ['name' => 'vat_code', 'pattern' => '[ABDNPabdnp]', 'on_mismatch' => 'mark'], 'on_mismatch'];
        yield 'a purchase attestation that is not a yes or a no' => ['customer_tax_regimes.2.purchase_attestation', 'yes', 'purchase_attestation'];
        yield 'a purchase attestation asked of the company itself' => ['company_vat_regimes.1.purchase_attestation', true, 'purchase_attestation'];
        yield 'an e-invoice format the product does not write' => ['e_invoicing', ['formats' => ['ubl']], 'formats'];
        yield 'an e-invoice format named twice' => ['e_invoicing', ['formats' => ['factur_x', 'factur_x']], 'formats'];
        yield 'a second way in beside no check' => ['identifiers.0.check_alternatives', [['prefix' => '1', 'check' => 'digit_sum_5']], 'needs a check to stand beside'];
        yield 'a second way in by a check the product does not implement' => ['identifiers.0.check_alternatives', [['prefix' => '1', 'check' => 'mod23']], 'mod23'];
        yield 'a second way in for no prefix' => ['identifiers.0.check_alternatives', [['check' => 'digit_sum_5']], 'prefix'];
        yield 'a party field the product does not ask for' => ['parties', ['required_fields' => ['seller' => ['website']]], 'website'];
        yield 'a party field the law already asks, which no preset decides' => ['parties', ['required_fields' => ['customer' => ['billingCity']]], 'billingCity'];
        yield 'a party field named twice' => ['parties', ['required_fields' => ['customer' => ['billingPostalCode', 'billingPostalCode']]], 'names a field twice'];
        yield 'a retention start the product does not know' => ['retention_counted_from', 'closing_day', 'closing_day'];
        yield 'an unknown key' => ['vat_rates', ['19'], 'vat_rates'];
    }

    #[DataProvider('brokenPresets')]
    public function testABrokenPresetIsRefusedNamingTheFileAndTheRule(string $path, mixed $value, string $mentioned): void
    {
        $this->writeTunisia(self::edit(Yaml::parseFile(self::SHIPPED.'/TN.yaml'), $path, $value));

        try {
            (new YamlFiscalPresets($this->dir, \App\Tests\Support\ShippedLanguages::catalogue()))->get('TN');
            self::fail("A preset with $path broken was accepted.");
        } catch (InvalidFiscalPreset $refused) {
            self::assertStringContainsString('TN.yaml', $refused->getMessage());
            self::assertStringContainsString($mentioned, $refused->getMessage());
        }
    }

    /**
     * The codes of the regimes asking a purchase attestation.
     *
     * @param list<PresetRegime> $regimes
     *
     * @return list<string>
     */
    private static function attested(array $regimes): array
    {
        return array_values(\array_map(static fn (PresetRegime $regime): string => $regime->code, array_filter($regimes, static fn (PresetRegime $regime): bool => $regime->purchaseAttestation)));
    }

    private function writeTunisia(mixed $preset): void
    {
        file_put_contents($this->dir.'/TN.yaml', Yaml::dump($preset, 8, 2));
    }

    /** Sets (or removes) the value at a dotted path of a parsed preset. */
    private static function edit(mixed $data, string $path, mixed $value): mixed
    {
        if (!\is_array($data)) {
            throw new \LogicException("Nothing to edit at $path.");
        }
        $keys = explode('.', $path);
        $key = array_shift($keys);
        $key = ctype_digit($key) ? (int) $key : $key;
        if ([] === $keys) {
            if (self::REMOVE === $value) {
                unset($data[$key]);
            } else {
                $data[$key] = $value;
            }

            return $data;
        }
        $data[$key] = self::edit($data[$key] ?? null, implode('.', $keys), $value);

        return $data;
    }
}
