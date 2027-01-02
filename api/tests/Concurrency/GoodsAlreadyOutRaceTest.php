<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\SaleRaceTestCase;
use App\Tests\Concurrency\Support\Steps\CopyInvoiceAndLinger;
use App\Tests\Concurrency\Support\Steps\IssueInvoiceAndLinger;

/**
 * Goods an invoice credited since left with its customer are counted once, whoever bills them next: two copies of it
 * issued at once do not both find the same piece out, and two copies made at once do not both bill the same delivery note.
 */
final class GoodsAlreadyOutRaceTest extends SaleRaceTestCase
{
    protected function saleWithoutStock(): string
    {
        return 'allow';
    }

    protected function onHand(): string
    {
        return '3';
    }

    /** What is out is counted before a number is drawn, so the series does not make one wait: only the invoices of the same goods, held, do. */
    public function testTwoCopiesIssuedAtOnceCountThePieceOutOnce(): void
    {
        $first = $this->draft('invoices', $this->customer());
        $this->issuedAndCredited($first);
        $copies = [$this->copyOf($first), $this->copyOf($first)];

        $this->race(IssueInvoiceAndLinger::class, ['documents' => $copies]);

        self::assertSame(['0.000', '1.000'], $this->em()->getConnection()->fetchFirstColumn('SELECT l.already_out_quantity::text FROM invoice_line l JOIN invoice i ON i.id = l.invoice_id WHERE i.id IN (?, ?) ORDER BY 1', $copies), 'one of them bills the piece that is out, the other takes its own out');
    }

    public function testTwoCopiesMadeAtOnceBillADeliveryNoteOnce(): void
    {
        $note = $this->draft('delivery-notes', $this->customer());
        $this->postJson($this->path('delivery-notes/'.$note.'/validate'), null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('invoices/from-delivery-notes'), ['deliveryNoteIds' => [$note]]);
        self::assertResponseIsSuccessful();
        $first = $this->stringAt($this->json(), 'id');
        $this->issuedAndCredited($first);

        $copies = $this->race(CopyInvoiceAndLinger::class, ['invoice' => $first]);

        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(source_delivery_note_line_id) FROM invoice_line WHERE invoice_id IN (?, ?)', $copies));
    }

    /**
     * @param class-string<Support\RaceStep> $step
     * @param array<string, mixed>           $arguments
     *
     * @return list<mixed> what each racer answered
     */
    private function race(string $step, array $arguments): array
    {
        $outcomes = Race::run($step, 2, ['company' => $this->company->getId()->toRfc4122(), 'actor' => $this->sellerId, 'lingerMs' => 600, ...$arguments]);
        $described = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame([Outcome::OK, Outcome::OK], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $described);

        return \array_map(static fn (Outcome $outcome): mixed => $outcome->value, $outcomes);
    }

    /** Issues the invoice, then a credit note of all of it with none of its goods back. */
    private function issuedAndCredited(string $id): void
    {
        $this->postJson($this->path('invoices/'.$id.'/issue'), null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('invoices/'.$id.'/credit-notes'), ['creditNoteReason' => 'Erreur']);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('invoices/'.$this->stringAt($this->json(), 'id').'/issue'), null);
        self::assertResponseIsSuccessful();
    }

    private function copyOf(string $id): string
    {
        $this->postJson($this->path('invoices/'.$id.'/duplicate'), null);
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->json(), 'id');
    }
}
