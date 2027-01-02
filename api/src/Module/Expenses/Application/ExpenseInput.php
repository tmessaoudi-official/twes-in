<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Application;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\Expenses\Domain\Exception\InvalidExpense;
use App\Module\Expenses\Domain\Model\Expense;
use App\Module\Expenses\Domain\Model\ExpenseLine;
use App\Module\Expenses\Domain\Model\ExpenseLineTax;
use App\Module\Expenses\Domain\Model\ExpenseTax;
use App\Module\Expenses\Domain\ValueObject\ExpenseDetails;
use Symfony\Component\Uid\Uuid;

/**
 * An expense as written: its details, its bill (lines of a net and the ids of the rates on it, the ids of its fixed
 * charges, the tax amounts it prints by code) and the ids of what it names, each looked up in the company.
 */
final readonly class ExpenseInput
{
    /**
     * @param list<array{amountNet: string, taxComponentIds: list<Uuid>}> $lines
     * @param list<Uuid>                                                  $documentTaxComponentIds
     * @param array<string, string>                                       $printedTaxes
     */
    public function __construct(
        public ExpenseDetails $details,
        public array $lines,
        public ?Uuid $vendorId = null,
        public ?Uuid $categoryId = null,
        public array $documentTaxComponentIds = [],
        public array $printedTaxes = [],
    ) {
    }

    /**
     * A model expense written again for another day: what was bought, from whom, under which category, its lines with
     * their rates, its fixed charges, the tax amounts its bill printed and its notes. A printed amount is the bill's
     * own rounding of its rates, so one whose rates moved since is left out and worked out again at today's. The
     * vendor's own reference, the files and the payment belong to the bill that came, so the copy has none. A vendor
     * merged away is named by the one kept, as the books would ask before recording it. Each id is looked up again when
     * the copy is made, so a rate, a category or a vendor that may no longer be named refuses it.
     *
     * @param int $currencyScale the company currency's decimals, which the amounts are written in
     *
     * @throws InvalidExpense
     */
    public static function copyOf(Expense $model, \DateTimeImmutable $day, int $currencyScale): self
    {
        $amount = static fn (string $stored): string => Decimal::format(Decimal::of($stored), $currencyScale);
        $taxes = $model->getTaxes();
        $printed = [];
        foreach ($taxes as $tax) {
            if ($tax->isPrinted() && self::ratesStand($model, $tax)) {
                $printed[$tax->getCode()] = $amount($tax->getAmount());
            }
        }

        return new self(
            new ExpenseDetails($day, $model->getDescription(), null, $model->getNotes(), $model->getPayee()),
            \array_map(static fn (ExpenseLine $line): array => [
                'amountNet' => $amount($line->getAmountNet()),
                'taxComponentIds' => \array_map(static fn (ExpenseLineTax $tax): Uuid => $tax->getTaxComponent()->getId(), $line->getTaxes()),
            ], $model->getLines()),
            $model->getVendor()?->standingFor()->getId(),
            $model->getCategory()?->getId(),
            array_values(\array_map(static fn (ExpenseTax $tax): Uuid => $tax->getTaxComponent()->getId(), array_filter($taxes, static fn (ExpenseTax $tax): bool => TaxKind::FixedDocument === $tax->getKind()))),
            $printed,
        );
    }

    /** Whether a tax of the model is still worked out as it was: its own rate and, for a VAT, the levies in its base. */
    private static function ratesStand(Expense $model, ExpenseTax $printed): bool
    {
        foreach ($model->getLines() as $line) {
            if (!\in_array($printed->getCode(), $line->getTaxCodes(), true)) {
                continue;
            }
            foreach ($line->getTaxes() as $tax) {
                $now = $tax->getTaxComponent();
                $inBase = $tax->entersVatBase() || $now->entersVatBase();
                if (($tax->getCode() === $printed->getCode() || ($inBase && !$printed->entersVatBase()))
                    && ($now->entersVatBase() !== $tax->entersVatBase() || 0 !== Decimal::of($now->getRate() ?? '0')->compare(Decimal::of($tax->getRate())))) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A receipt: one line at one rate or none.
     *
     * @return list<array{amountNet: string, taxComponentIds: list<Uuid>}>
     */
    public static function oneLine(string $amountNet, ?Uuid $taxComponentId = null): array
    {
        return [['amountNet' => $amountNet, 'taxComponentIds' => null === $taxComponentId ? [] : [$taxComponentId]]];
    }
}
