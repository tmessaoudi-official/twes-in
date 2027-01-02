<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Invoices\Application;

use App\Module\Invoices\Application\Chain\SealInvoiceChains;
use App\Module\Invoices\Domain\Service\InvoiceChainStore;
use App\Module\Invoices\Domain\ValueObject\ChainSeries;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Shared\Application\Pass\PassFailures;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Application\Numbering\AllocateNumber;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryCompanies;
use App\Tests\Support\InMemoryNumberingSeries;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class SealInvoiceChainsTest extends TestCase
{
    /** The start runs it over every company: one row it cannot read once left the books of every later one unchained. */
    public function testASeriesThatCannotBeSealedKeepsNoneOfTheOthersWaitingAndFailsTheRun(): void
    {
        $series = \array_map(static fn (): ChainSeries => new ChainSeries(Uuid::v7(), Uuid::v7(), InvoiceType::Invoice), [0, 1, 2]);
        $read = [];
        $chains = self::createStub(InvoiceChainStore::class);
        $chains->method('series')->willReturn($series);
        $chains->method('unsealed')->willReturnCallback(static function (ChainSeries $one) use ($series, &$read): array {
            $read[] = array_search($one, $series, true);

            return $one === $series[0] ? throw new \RuntimeException('a row it cannot read') : [];
        });
        $failures = $this->createMock(PassFailures::class);
        $failures->expects(self::once())->method('letGo');
        $transactions = new FakeTransactions();
        $numbers = new AllocateNumber(new InMemoryNumberingSeries(), $transactions, new MockClock(), new OpenBooks(new InMemoryCompanies()));

        try {
            new SealInvoiceChains($chains, $numbers, $transactions, $failures)->all();
            self::fail('the start step says it failed');
        } catch (\RuntimeException $failed) {
            self::assertSame('a row it cannot read', $failed->getMessage());
        }

        self::assertSame([0, 1, 2], $read, 'the two after it were sealed');
    }
}
