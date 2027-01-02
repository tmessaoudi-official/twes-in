<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\ApiPlatform\Output;

use App\Module\Quotes\Application\Delivery\QuoteDeliveries;
use App\Module\Quotes\Application\Delivery\QuoteDeliveryNotes;
use App\Module\Quotes\Application\ManageQuotes;
use App\Module\Quotes\Application\QuoteInvoices;
use App\Module\Quotes\Application\QuoteSettings;
use App\Module\Quotes\Application\QuoteTotals;
use App\Module\Quotes\Domain\Model\Quote;
use App\Module\Quotes\Domain\Model\QuoteLine;
use App\Module\Quotes\Domain\ValueObject\QuoteStatus;
use App\Module\Quotes\Infrastructure\ApiPlatform\Resource\QuoteResource;
use App\ModuleRegistry\Application\ModuleStates;
use App\Records\Application\DraftCancels;
use App\Settings\Application\ReadSetting;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * How every quotes endpoint answers a quote: its figures worked out, whether it expired on the company's day, how many
 * files it carries, and what its delivery notes deliver, read once for a whole page. The notes are told only to whoever
 * may open them: their numbers and states are the delivery notes'.
 */
final readonly class QuoteView
{
    private const string DELIVERY_NOTES = 'delivery_notes';
    private const string DELIVERY_NOTE_READ = 'delivery_note.read';

    public function __construct(
        private QuoteTotals $totals,
        private ManageQuotes $manage,
        private ClockInterface $clock,
        private QuoteInvoices $invoices,
        private QuoteDeliveryNotes $deliveries,
        private CompanyGuard $guard,
        private ModuleStates $modules,
        private ReadSetting $settings,
        private DraftCancels $drafts,
    ) {
    }

    public function of(Quote $quote): QuoteResource
    {
        return $this->page([$quote], true)[0];
    }

    /**
     * @param list<Quote> $quotes           one company's
     * @param bool        $withReceiverRule whether each says if its customer's answers name who gave them: a quote's own
     *                                      answer does, for its dialogs; a list's page does not, since settings are read
     *                                      one customer at a time
     *
     * @return list<QuoteResource>
     */
    public function page(array $quotes, bool $withReceiverRule = false): array
    {
        if ([] === $quotes) {
            return [];
        }
        $company = $quotes[0]->getCompany();
        $this->totals->prepare($company);
        $counts = $this->manage->attachmentCounts($company, $quotes);
        $deposits = $this->invoices->depositsOf($company, \array_map(static fn (Quote $quote) => $quote->getId(), $quotes));
        $deliveries = $this->deliveriesOf($quotes);
        $standing = $this->invoices->standing($company, array_values(array_filter(\array_map(static fn (Quote $quote): ?Uuid => $quote->getInvoiceId(), $quotes))));
        // Only what a note could still hand over is asked: an accepted quote whose invoice does not stand any more.
        $open = array_values(array_filter($quotes, static fn (Quote $quote): bool => QuoteStatus::Accepted === $quote->getStatus() && [] !== $quote->getInvoiceIds() && !isset($standing[$quote->getInvoiceId()?->toRfc4122() ?? ''])));
        $alreadyOut = [] === $open || !$this->modules->isEnabled($company->getId(), self::DELIVERY_NOTES) ? [] : $this->invoices->goodsAlreadyOut($company, $open);
        $drafts = array_values(\array_map(static fn (Quote $quote) => $quote->getId(), array_filter($quotes, static fn (Quote $quote): bool => QuoteStatus::Draft === $quote->getStatus())));
        $deleteAlone = $this->drafts->notOffered($company, 'quote', $drafts);

        return \array_map(fn (Quote $quote): QuoteResource => self::offeringCancel(!isset($deleteAlone[$quote->getId()->toRfc4122()]), QuoteResource::of(
            $quote,
            $this->totals->of($quote),
            $this->today($quote),
            $counts[$quote->getId()->toRfc4122()] ?? 0,
            $deposits[$quote->getId()->toRfc4122()] ?? [],
            $deliveries[$quote->getId()->toRfc4122()] ?? null,
            $withReceiverRule ? QuoteSettings::receiverRule($this->settings, $quote->getCustomer()) : null,
            isset($standing[$quote->getInvoiceId()?->toRfc4122() ?? '']),
            $alreadyOut,
        )), $quotes);
    }

    /**
     * @param non-empty-list<Quote> $quotes
     *
     * @return array<string, QuoteDeliveries>
     */
    private function deliveriesOf(array $quotes): array
    {
        $company = $quotes[0]->getCompany();
        // Only an accepted quote is delivered, and it stays accepted.
        $delivered = array_filter($quotes, static fn (Quote $quote): bool => QuoteStatus::Accepted === $quote->getStatus());
        if ([] === $delivered || !$this->modules->isEnabled($company->getId(), self::DELIVERY_NOTES) || !$this->guard->may($company, self::DELIVERY_NOTE_READ)) {
            return [];
        }
        $lineIds = [];
        foreach ($delivered as $quote) {
            $lineIds[$quote->getId()->toRfc4122()] = \array_map(static fn (QuoteLine $line) => $line->getId(), $quote->getLines());
        }

        return $this->deliveries->ofQuotes($company, $lineIds);
    }

    private function today(Quote $quote): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone($quote->getCompany()->getTimezone()))->format('Y-m-d'), new \DateTimeZone('UTC'));
    }

    private static function offeringCancel(bool $offered, QuoteResource $resource): QuoteResource
    {
        $resource->offersCancel = $offered;

        return $resource;
    }
}
