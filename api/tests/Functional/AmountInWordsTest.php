<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Settings\Application\Rules\AmountInWordsHasNouns;
use App\Shared\Application\Intl\CurrencyWordsCatalogue;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\FakePdfRenderer;
use Symfony\Component\HttpFoundation\Response;

/**
 * A total written out in words prints in every currency the catalogue has nouns for, on an invoice and on a quote; a
 * company keeping its books in any other cannot switch it on, and is told which currencies can.
 */
final class AmountInWordsTest extends ApiTestCase
{
    private const string KEY = 'document.amount_in_words';

    private Company $company;
    private Customer $customer;

    public function testADirhamTotalIsWrittenOutOnAnInvoiceAndOnAQuote(): void
    {
        $this->openIn('MAD');
        $sales = ['customerId' => $this->customer->getId()->toRfc4122(), 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => [$this->line('100')]];

        self::assertStringContainsString('cent dix-neuf dirhams.', $this->printed('quotes', $sales));
        self::assertStringContainsString('cent dix-neuf dirhams.', $this->printed('invoices', $sales + ['supplyDate' => null, 'paymentTermsDays' => null, 'documentTaxComponentIds' => []]));
    }

    public function testACurrencyWithoutWordsRefusesTheSettingAndSaysWhichHaveSome(): void
    {
        $this->openIn('JPY');

        $this->choose('company', true);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $worded = implode(', ', static::getContainer()->get(CurrencyWordsCatalogue::class)->currencies());
        self::assertSame([['propertyPath' => self::KEY, 'reason' => AmountInWordsHasNouns::NO_WORDS, 'params' => ['currency' => 'JPY', 'currencies' => $worded]]], $this->refusals());

        $this->choose('company', false);
        self::assertResponseIsSuccessful('turning it off is always taken');
    }

    /** Going back to what the company says is judged on what the company says, not on the declared default. */
    public function testACustomerGoesBackToItsCompanysAnswerThoughTheDefaultWouldBeRefused(): void
    {
        $this->openIn('JPY');
        $this->choose('company', false);
        $this->choose('customer', false);
        self::assertResponseIsSuccessful();

        $this->sendJson('DELETE', $this->settings().'/'.self::KEY.'?level=customer&customerId='.$this->customer->getId()->toRfc4122(), null);

        self::assertResponseIsSuccessful();

        $this->sendJson('DELETE', $this->settings().'/'.self::KEY.'?level=company', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([[self::KEY, AmountInWordsHasNouns::NO_WORDS]], \array_map(static fn (array $refusal): array => [$refusal['propertyPath'], $refusal['reason']], $this->refusals()), 'the company itself would go back to the declared default');
    }

    /** The setting's hint names the currencies by hand, so a currency added to the catalogue is added to it too. */
    public function testTheSettingsHintNamesEveryCurrencyWithWords(): void
    {
        $currencies = static::getContainer()->get(CurrencyWordsCatalogue::class)->currencies();
        self::assertNotSame([], $currencies);
        foreach (['fr', 'en', 'ar'] as $language) {
            $texts = json_decode((string) file_get_contents(\dirname(__DIR__, 3)."/web/public/i18n/settings/$language.json"), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($texts, $language);
            $settings = $texts['settings'] ?? null;
            self::assertIsArray($settings, $language);
            $document = $settings['document'] ?? null;
            self::assertIsArray($document, $language);
            $hint = $document['amount_in_words_hint'] ?? null;
            self::assertIsString($hint, $language);
            preg_match_all('/\b[A-Z]{3}\b/', $hint, $named);
            self::assertSame($currencies, array_values(array_unique(array_diff($named[0], ['TTC']))), $language);
        }
    }

    private function openIn(string $currency): void
    {
        $this->company = new Company('Acme', 'TN', $currency, 'fr', 'Africa/Tunis', self::heldNow());
        $this->em()->persist($this->company);
        $this->em()->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $this->customer = Customer::create($this->company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($this->customer);
        $this->em()->flush();
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], 'owner');
        $this->login('owner@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function choose(string $level, bool $value): void
    {
        $this->sendJson('PUT', $this->settings().'/'.self::KEY, ['level' => $level, 'value' => $value] + ('customer' === $level ? ['customerId' => $this->customer->getId()->toRfc4122()] : []));
    }

    /** @param array<string, mixed> $body */
    private function printed(string $documents, array $body): string
    {
        $path = '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$documents;
        $this->postJson($path, $body);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->client->request('GET', $path.'/'.$this->stringAt($this->json(), 'id').'/pdf');
        self::assertResponseIsSuccessful();
        $rendered = static::getContainer()->get(FakePdfRenderer::class)->rendered;

        return $rendered[array_key_last($rendered) ?? self::fail('nothing was rendered')];
    }

    /** @return array<string, mixed> */
    private function line(string $price): array
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        $vat = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany('TVA19', $this->company->getId());
        self::assertNotNull($unit);
        self::assertNotNull($vat);

        return ['description' => 'Vis', 'quantity' => '1', 'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => $price, 'taxComponentIds' => [$vat->getId()->toRfc4122()]];
    }

    private function settings(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/settings';
    }
}
