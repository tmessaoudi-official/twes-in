<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Module\Invoices\Domain\ValueObject\PaymentDetails;
use App\Module\PriceLists\Domain\Model\PriceList;
use App\Module\Products\Domain\Service\LotCode;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A field the screen says too long as it is typed says it at the API's own limit: one longer than the API keeps would be
 * refused only once sent, and one shorter would hold back a value the API takes.
 */
final class WebLengthsTest extends TestCase
{
    public function testAPriceListsNameIsSaidAtTheApisLimit(): void
    {
        self::assertSame(PriceList::NAME_MAX, self::constantIn('price-lists/price-list-rules.ts', 'PRICE_LIST_NAME_MAX'));
    }

    public function testAPaymentsReferenceIsSaidAtTheApisLimit(): void
    {
        self::assertSame(PaymentDetails::REFERENCE_MAX, self::constantIn('invoices/invoice-forms.ts', 'PAYMENT_REFERENCE_MAX'));
    }

    public function testALotsOrSerialNumbersCodeIsSaidAtTheApisLimit(): void
    {
        self::assertSame(LotCode::MAX, self::constantIn('products/products-types.ts', 'LOT_CODE_LENGTH'));
    }

    public function testATextsWordingIsSaidAtTheApisLimit(): void
    {
        $services = Yaml::parseFile(\dirname(__DIR__, 2).'/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($services);
        self::assertIsArray($services['parameters'] ?? null);
        self::assertSame($services['parameters']['app.texts.max_length'] ?? null, self::constantIn('texts/text-rules.ts', 'TEXT_MAX_LENGTH'));
    }

    private static function constantIn(string $file, string $name): int
    {
        $source = file_get_contents(\dirname(__DIR__, 3).'/web/src/app/'.$file);
        self::assertIsString($source, $file);
        if (1 !== preg_match('/export const '.$name.' = (\d+);/', $source, $found)) {
            self::fail("$name is not found in $file");
        }

        return (int) $found[1];
    }
}
