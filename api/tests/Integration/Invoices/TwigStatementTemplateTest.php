<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Invoices;

use App\Module\Customers\Domain\ValueObject\CustomerSnapshot;
use App\Module\Invoices\Application\Statement\CustomerStatement;
use App\Module\Invoices\Application\Statement\StatementPage;
use App\Module\Invoices\Application\Statement\StatementTemplate;
use App\Shared\Domain\Model\PostalAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\SellerSnapshot;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The statement of account's layout, in each language; no database, no renderer. */
final class TwigStatementTemplateTest extends KernelTestCase
{
    /**
     * What the customer holds on account is said beside the balance, as the screen says it, or they are asked for money
     * the company already has. It is what they held when the period ended, so it says that day.
     */
    public function testTheCreditTheCustomerHoldsPrintsUnderTheClosingBalanceWithItsDay(): void
    {
        foreach ([
            ['fr', 'À votre crédit au 30/09/2026, à déduire d’une prochaine facture', '100,000'],
            ['en', 'To your credit on 30/09/2026, to take off a later invoice', '100.000'],
            ['ar', 'لفائدتكم بتاريخ 30/09/2026، يُخصم من فاتورة قادمة', '100,000'],
        ] as [$language, $said, $amount]) {
            $html = $this->html($language, '100.000');

            self::assertMatchesRegularExpression('#<tr class="credit-balance">\s*<td colspan="4">'.preg_quote($said, '#').'</td>\s*<td class="number">'.preg_quote($amount, '#').' TND</td>#u', $html, $language);
            self::assertGreaterThan((int) strpos($html, 'class="closing"'), (int) strpos($html, 'class="credit-balance"'), 'apart from the balance, which it does not change');
            self::assertStringNotContainsString('class="credit-balance"', $this->html($language, '0.000'), "$language: nothing held, nothing said");
        }
    }

    public function testACustomerAbroadPrintsItsCountryAndTheCompanysOwn(): void
    {
        $html = $this->html('fr', '0.000');

        self::assertStringContainsString('<div><bdi>75001 Paris</bdi></div><div>France</div>', $html);
        self::assertStringContainsString('<div><bdi>1000 Tunis</bdi></div><div>Tunisie</div>', $html);
    }

    private function html(string $language, string $creditBalance): string
    {
        self::bootKernel();
        $company = new Company('Atelier Zitouna', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());

        return static::getContainer()->get(StatementTemplate::class)->html(new StatementPage(
            $company,
            new CustomerStatement('0', 'Garage Martin', 'CLI-0007', 'TND', 3, '2026-09-01', '2026-09-30', '0.000', '100.000', '0.000', '100.000', '0', false, $creditBalance, []),
            new CustomerSnapshot('CLI-0007', 'company', 'Garage Martin', null, [], new PostalAddress('10 rue de Rivoli', null, '75001', 'Paris', 'FR'), 'export', null),
            new SellerSnapshot('Atelier Zitouna', null, [], new PostalAddress('Rue de Rome', null, '1000', 'Tunis', 'TN'), null, null, null, null, 'TND', 'standard'),
            $language,
        ));
    }
}
