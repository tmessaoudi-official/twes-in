<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Invoices\Application;

use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Fiscal\Infrastructure\Preset\YamlFiscalPresets;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Invoices\Application\Print\InvoiceMentions;
use App\Module\Invoices\Application\Print\MentionDatumMissing;
use App\Module\Invoices\Application\Print\PrintedMentions;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Invoices\Domain\ValueObject\OperationCategory;
use App\Settings\Application\BusinessDefaultSettings;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\RecordingDomainEvents;
use App\Tests\Support\ShippedFiscalPresets;
use App\Tests\Support\ShippedMentionWording;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Which mentions a document prints and what fills them (docs/SPEC.md § 7, 2026-09-21 18:30): issuing refuses a mention
 * it cannot fill, naming the setting to give; a draft prints what can be filled and leaves the rest out.
 */
final class InvoiceMentionsTest extends TestCase
{
    private const string LATE = 'fiscal.mention.fr.late_payment';
    private const string EXEMPT = 'fiscal.mention.fr.exempt';
    private const string DEBITS = 'fiscal.mention.fr.vat_on_debits';
    private const string STAMP = 'fiscal.mention.tn.stamp_on_declaration';
    private const string STAMP_AUTHORIZED = 'fiscal.mention.tn.stamp_on_declaration_authorized';
    private const array FR_ALWAYS = ['fiscal.mention.fr.recovery_indemnity', 'fiscal.mention.fr.no_early_discount'];

    private MockClock $clock;
    private ChangeSettings $change;
    private InvoiceMentions $mentions;
    private Company $atelier;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-10-07 09:00:00', 'UTC');
        $settings = new InMemorySettings();
        $catalog = new SettingCatalog([new BusinessDefaultSettings(\App\Tests\Support\ShippedLanguages::catalogue())]);
        $resolve = new ResolveSettings($catalog, $settings);
        $this->change = new ChangeSettings($catalog, $settings, $resolve, new InMemoryAuditTrail($transactions = new FakeTransactions()), $this->clock, $transactions, new RecordingDomainEvents(), new \App\Shared\Application\Phones\TypedPhones(new \App\Shared\Infrastructure\Intl\LibPhoneNumbers(new \Symfony\Component\Translation\IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), new \App\Tests\Support\RecordingLiveChanges());
        $presets = ShippedFiscalPresets::presets();
        $this->mentions = new InvoiceMentions($presets, new ExcludedTaxFamilies($presets), ShippedMentionWording::wording(), new ReadSetting($resolve));
        $this->atelier = new Company('Atelier', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
    }

    public function testAFrenchInvoiceWithoutItsLatePaymentRateIsRefusedNamingTheSetting(): void
    {
        $customer = $this->customer($this->atelier, 'standard', null);

        $refused = $this->refused(fn () => $this->mentions->forIssue($this->atelier, $customer, InvoiceType::Invoice, 'fr'));

        self::assertSame([self::LATE, 'document.late_payment_rate'], [$refused->mention, $refused->datum]);
    }

    public function testTheRateTheCustomersChainGivesFillsTheMentionAndIsKeptWithIt(): void
    {
        $customer = $this->customer($this->atelier, 'standard', null);
        $this->change->change(new SettingContext($this->atelier), 'document.late_payment_rate', SettingLevel::Company, 'trois fois le taux d’intérêt légal', null);
        $this->change->change(new SettingContext($this->atelier, customerId: $customer->getId()), 'document.late_payment_rate', SettingLevel::Customer, '  12 %  ', null);

        $printed = $this->mentions->forIssue($this->atelier, $customer, InvoiceType::Invoice, 'fr');

        self::assertEquals(new PrintedMentions([self::LATE, ...self::FR_ALWAYS], [self::LATE => ['rate' => '12 %']]), $printed);
    }

    public function testTheCompanysOwnLatePenaltyTextStandsForTheMentionAndIsNotPrintedTwice(): void
    {
        $this->atelier->reviseProfile(new CompanyProfile(latePenaltyText: 'Pénalités : trois fois le taux légal.'), new \DateTimeImmutable());
        $customer = $this->customer($this->atelier, 'standard', null);

        $printed = $this->mentions->forIssue($this->atelier, $customer, InvoiceType::Invoice, 'fr');

        self::assertEquals(new PrintedMentions(self::FR_ALWAYS), $printed);
    }

    public function testACreditNoteAsksForNoPaymentSoNeedsNoRate(): void
    {
        $customer = $this->customer($this->atelier, 'standard', null);

        self::assertEquals(new PrintedMentions(self::FR_ALWAYS), $this->mentions->forIssue($this->atelier, $customer, InvoiceType::CreditNote, 'fr'));
    }

    public function testAnExemptCustomerNeedsTheProvisionItIsExemptUnderOnEitherDocument(): void
    {
        $this->change->change(new SettingContext($this->atelier), 'document.late_payment_rate', SettingLevel::Company, '12 %', null);
        $customer = $this->customer($this->atelier, 'exempt', self::EXEMPT);

        foreach ([InvoiceType::Invoice, InvoiceType::CreditNote] as $type) {
            $refused = $this->refused(fn () => $this->mentions->forIssue($this->atelier, $customer, $type, 'en'));
            self::assertSame([self::EXEMPT, 'document.exemption_reference'], [$refused->mention, $refused->datum], $type->value);
        }

        $this->change->change(new SettingContext($this->atelier, customerId: $customer->getId()), 'document.exemption_reference', SettingLevel::Customer, 'article 261-4-4° du CGI', null);

        self::assertEquals(
            new PrintedMentions([self::EXEMPT, ...self::FR_ALWAYS], [self::EXEMPT => ['reference' => 'article 261-4-4° du CGI']]),
            $this->mentions->forIssue($this->atelier, $customer, InvoiceType::CreditNote, 'en'),
        );
    }

    public function testADraftPrintsWhatCanBeFilledAndLeavesTheRestOutWithoutRefusing(): void
    {
        $customer = $this->customer($this->atelier, 'exempt', self::EXEMPT);
        $this->change->change(new SettingContext($this->atelier), 'document.exemption_reference', SettingLevel::Company, 'article 261 du CGI', null);

        $printed = $this->mentions->asTheyStand($this->atelier, $customer, InvoiceType::Invoice, 'fr');

        self::assertEquals(new PrintedMentions([self::EXEMPT, ...self::FR_ALWAYS], [self::EXEMPT => ['reference' => 'article 261 du CGI']]), $printed);
    }

    public function testATunisianMentionWaitsForNothing(): void
    {
        $shop = new Company('Boutique', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $customer = $this->customer($shop, 'exempt', 'fiscal.mention.tn.exempt');

        self::assertEquals(new PrintedMentions(['fiscal.mention.tn.exempt']), $this->mentions->forIssue($shop, $customer, InvoiceType::Invoice, 'fr'));
    }

    /**
     * CDET art. 127 (docs/fiscal/TN.md § 4): a company paying the stamp on its declaration says so on its invoices, with
     * its authorization when it holds one; a credit note, an invoice too, says it as well. The mention is what issuing
     * keeps, so a reprint says it after the company stopped.
     */
    public function testACompanyPayingTheStampOnDeclarationSaysSoOnEveryDocumentWithItsAuthorizationWhenGiven(): void
    {
        $shop = new Company('Boutique', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $customer = $this->customer($shop, 'standard', null);
        self::assertEquals(new PrintedMentions([]), $this->mentions->forIssue($shop, $customer, InvoiceType::Invoice, 'fr'), 'off until the company says so');

        $shop->reviseProfile(new CompanyProfile(stampOnDeclaration: true), $this->clock->now());
        foreach ([InvoiceType::Invoice, InvoiceType::CreditNote] as $type) {
            self::assertEquals(new PrintedMentions([self::STAMP]), $this->mentions->forIssue($shop, $customer, $type, 'fr'), $type->value);
        }

        $shop->reviseProfile(new CompanyProfile(stampOnDeclaration: true, stampAuthorization: ' n° 1234 du 02/01/2026 '), $this->clock->now());
        self::assertEquals(
            new PrintedMentions([self::STAMP_AUTHORIZED], [self::STAMP_AUTHORIZED => ['authorization' => 'n° 1234 du 02/01/2026']]),
            $this->mentions->forIssue($shop, $customer, InvoiceType::Invoice, 'fr'),
        );

        $shop->reviseProfile(new CompanyProfile(stampAuthorization: 'n° 1234 du 02/01/2026'), $this->clock->now());
        self::assertEquals(new PrintedMentions([]), $this->mentions->forIssue($shop, $customer, InvoiceType::Invoice, 'fr'), 'an authorization alone says nothing');
    }

    /** A preset that words no such mention prints none, whatever a profile written before says. */
    public function testAPresetWithoutTheStampOnDeclarationPrintsNoneOfIt(): void
    {
        $this->atelier->reviseProfile(new CompanyProfile(stampOnDeclaration: true), $this->clock->now());
        $customer = $this->customer($this->atelier, 'standard', null);

        self::assertSame([], array_values(array_intersect([self::STAMP, self::STAMP_AUTHORIZED], $this->mentions->keys($this->atelier, $customer))));
    }

    /**
     * « Lorsque le prestataire a opté » is unconditional (docs/fiscal/FR.md § 4a; SPEC § 7, 2026-11-18 11:25, A53): the
     * shipped French preset prints the débits mention on every invoice of a company that opted, goods alone too, and on
     * a draft whose operations are not known yet.
     */
    #[DataProvider('everyOperation')]
    public function testACompanyThatOptedPrintsTheDebitsMentionOnEveryInvoice(?OperationCategory $operations): void
    {
        $this->atelier->reviseProfile(new CompanyProfile(vatOnDebits: true), $this->clock->now());
        $customer = $this->customer($this->atelier, 'standard', null);

        self::assertContains(self::DEBITS, $this->mentions->keys($this->atelier, $customer, $operations));
    }

    /** @return iterable<string, array{OperationCategory|null}> */
    public static function everyOperation(): iterable
    {
        yield 'goods alone' => [OperationCategory::Goods];
        yield 'services' => [OperationCategory::Services];
        yield 'both' => [OperationCategory::Both];
        yield 'not known yet' => [null];
    }

    public function testACompanyThatDidNotOptPrintsNoDebitsMention(): void
    {
        $customer = $this->customer($this->atelier, 'standard', null);

        self::assertNotContains(self::DEBITS, $this->mentions->keys($this->atelier, $customer, OperationCategory::Services));
    }

    /** The other reading a preset may hold: the option concerns services, so goods alone print no mention. */
    public function testAPresetScopingTheMentionToServicesLeavesGoodsAndUnknownOperationsWithout(): void
    {
        $dir = sys_get_temp_dir().'/twes-presets-'.bin2hex(random_bytes(4));
        mkdir($dir) || throw new \RuntimeException('no temporary folder');
        try {
            $france = str_replace('mention_scope: every_invoice', 'mention_scope: services_only', (string) file_get_contents(\dirname(__DIR__, 5).'/config/fiscal/FR.yaml'), $replaced);
            self::assertSame(1, $replaced, 'the shipped preset names its scope once');
            file_put_contents($dir.'/FR.yaml', $france);
            $presets = new YamlFiscalPresets($dir, \App\Tests\Support\ShippedLanguages::catalogue());
            $resolve = new ResolveSettings(new SettingCatalog([new BusinessDefaultSettings(\App\Tests\Support\ShippedLanguages::catalogue())]), new InMemorySettings());
            $mentions = new InvoiceMentions($presets, new ExcludedTaxFamilies($presets), ShippedMentionWording::wording(), new ReadSetting($resolve));
            $this->atelier->reviseProfile(new CompanyProfile(vatOnDebits: true), $this->clock->now());
            $customer = $this->customer($this->atelier, 'standard', null);

            self::assertSame(
                [false, false, true, true],
                \array_map(
                    fn (?OperationCategory $operations): bool => \in_array(self::DEBITS, $mentions->keys($this->atelier, $customer, $operations), true),
                    [null, OperationCategory::Goods, OperationCategory::Services, OperationCategory::Both],
                ),
            );
        } finally {
            @unlink($dir.'/FR.yaml');
            @rmdir($dir);
        }
    }

    /** @param \Closure(): mixed $issue */
    private function refused(\Closure $issue): MentionDatumMissing
    {
        try {
            $issue();
        } catch (MentionDatumMissing $refused) {
            return $refused;
        }
        self::fail('the mention was printed without what it states');
    }

    private function customer(Company $company, string $regime, ?string $mentionKey): Customer
    {
        $now = $this->clock->now();
        $families = null === $mentionKey ? [] : [TaxFamily::Vat];

        return Customer::create($company, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Garage Martin'), null, new CustomerTaxRegime($company->getCountryCode(), $regime, 'fiscal.regime.'.$regime, $families, $mentionKey, 0, $now), [], $now);
    }
}
