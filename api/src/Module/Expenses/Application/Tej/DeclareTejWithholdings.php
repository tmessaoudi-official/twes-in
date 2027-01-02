<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Application\Tej;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\Expenses\Domain\Model\Expense;
use App\Module\Expenses\Domain\Repository\ExpenseRepository;
use App\Module\Expenses\Domain\ValueObject\TejOperationCode;
use App\Module\Expenses\Domain\ValueObject\WithholdingOperation;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Domain\Model\Company;

/**
 * The withholdings a Tunisian company operated on its suppliers in one month, as the TEJ platform takes them
 * (docs/research/tax-data-tunisia.md § 2.2; cahier des charges TEJ, September 2026): one certificate per expense paid
 * that month with a withholding or a TEJ operation code (a supplier exempt from withholding is still declared, at
 * 0 %), in the order they were paid.
 *
 * Nothing is written while any of those payments lacks what the platform asks for: its operation code, or its
 * supplier's matricule, address, email or phone. Each such payment is named with what it lacks instead, since a
 * month's initial filing is made once and anything left out has to be rectified on the platform afterwards.
 *
 * A payment made to a vendor merged away since is declared under the vendor recorded, as the books keep it. Its card can
 * no longer be completed, so what it lacks is read from the vendor kept, the same business, which the refusal names too.
 */
final readonly class DeclareTejWithholdings
{
    /** The TEJ platform's own pattern for a beneficiary's email (`TypeAdresseContact/AdresseMail`), anchored. */
    private const string EMAIL = '/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/D';

    /** The currency every TEJ amount is in, counted in millimes. */
    private const string CURRENCY = 'TND';

    public function __construct(private ExpenseRepository $expenses)
    {
    }

    /**
     * @param int $month 1 to 12
     *
     * @throws TejDeclarationRefused
     */
    public function declare(Company $company, int $year, int $month): TejDeclaration
    {
        if (TejOperationCode::PRESET !== $company->getFiscalPreset() || self::CURRENCY !== $company->getCurrency()) {
            throw new TejDeclarationRefused('Only a company under the Tunisian preset, keeping its books in dinars, declares its withholdings to TEJ.', 'not_declared_to_tej', ['preset' => $company->getFiscalPreset()]);
        }
        $matricule = $company->getProfile()->identifiers[TejMatricule::KEY] ?? null;
        if (null === $matricule) {
            throw new TejDeclarationRefused('The company\'s matricule fiscal is not in its profile: the declaration is filed under it.', 'company_matricule_missing');
        }
        $declarant = TejMatricule::parse($matricule);
        if (null === $declarant || null === $declarant->category) {
            throw new TejDeclarationRefused('The company\'s matricule fiscal does not say whether it is a legal or a natural person.', 'company_matricule_unreadable');
        }

        $from = new \DateTimeImmutable(\sprintf('%04d-%02d-01', $year, $month), new \DateTimeZone('UTC'));
        $declared = array_values(array_filter(
            $this->expenses->paidBetween($company->getId(), $from, $from->modify('first day of next month')),
            static fn (Expense $expense): bool => null !== $expense->getWithholdingAmount() || null !== $expense->getWithholdingOperationCode(),
        ));
        if ([] === $declared) {
            throw new TejDeclarationRefused(\sprintf('No payment of %04d-%02d withheld anything or names a TEJ operation.', $year, $month), 'nothing_to_declare', ['year' => $year, 'month' => $month]);
        }

        $certificates = [];
        $incomplete = [];
        foreach ($declared as $expense) {
            $problems = self::problems($expense);
            if ([] !== $problems) {
                $incomplete[] = [
                    'expenseId' => $expense->getId()->toRfc4122(),
                    'paidOn' => (string) $expense->getPaidOn()?->format('Y-m-d'),
                    'description' => $expense->getDescription(),
                    'reference' => $expense->getReference(),
                    'vendorName' => $expense->getVendor()?->standingFor()->getProfile()->name,
                    'problems' => $problems,
                ];
                continue;
            }
            $certificates[] = self::certificate($expense);
        }
        if ([] !== $incomplete) {
            throw new TejDeclarationRefused(\sprintf('%d payment(s) of the month lack what the TEJ platform asks for.', \count($incomplete)), 'incomplete_expenses', ['count' => \count($incomplete)], $incomplete);
        }

        return new TejDeclaration($declarant->identifier, $declarant->category, $year, $month, $certificates);
    }

    /** @return list<string> what the payment lacks, in the order a certificate reads */
    private static function problems(Expense $expense): array
    {
        $problems = [];
        $vendor = $expense->getVendor();
        if (null === $vendor) {
            $problems[] = 'vendor_missing';
        } else {
            $email = self::email($vendor);
            $matricule = self::matricule($vendor);
            $parsed = null === $matricule ? null : TejMatricule::parse($matricule);
            $problems[] = match (true) {
                null === $matricule => 'vendor_matricule_missing',
                null === $parsed => 'vendor_matricule_unreadable',
                null === $parsed->category => 'vendor_category_unknown',
                default => null,
            };
            $problems[] = '' === self::address($vendor) ? 'vendor_address_missing' : null;
            $problems[] = match (true) {
                null === $email => 'vendor_email_missing',
                !self::takesEmail($email) => 'vendor_email_unaccepted',
                default => null,
            };
            $problems[] = null === self::phone($vendor) ? 'vendor_phone_missing' : null;
        }
        $problems[] = null === $expense->getWithholdingOperationCode() ? 'operation_code_missing' : null;
        $problems[] = null === self::rate($expense->getWithholdingRate()) ? 'withholding_rate_too_precise' : null;
        $tooPrecise = array_filter($expense->getWithholdingOperations(), static fn (WithholdingOperation $operation): bool => null === self::rate($operation->vatRate));
        $problems[] = [] !== $tooPrecise ? 'tax_rate_too_precise' : null;

        return array_values(array_filter($problems, static fn (?string $problem): bool => null !== $problem));
    }

    private static function certificate(Expense $expense): TejCertificate
    {
        // problems() found all of these present.
        $vendor = $expense->getVendor() ?? throw new \LogicException('A declared payment names its vendor.');
        $profile = $vendor->getProfile();
        $matricule = TejMatricule::parse((string) self::matricule($vendor)) ?? throw new \LogicException('A declared vendor has its matricule.');
        $paidOn = $expense->getPaidOn() ?? throw new \LogicException('A declared expense is paid.');
        $code = $expense->getWithholdingOperationCode() ?? throw new \LogicException('A declared payment names its operation.');
        $rate = $expense->getWithholdingRate() ?? '0';

        // One operation a VAT rate, each withheld on its own amount taxes included, as the payment was, and in all what the
        // payment kept: the stamp is in none of them, so what the supplier was handed exceeds the declared net paid by it.
        $operations = \array_map(static function (WithholdingOperation $operation, string $withheld) use ($code, $expense, $rate): TejOperation {
            return new TejOperation(
                $code,
                (int) $expense->getDate()->format('Y'),
                self::millimes($operation->amountExcludingVat),
                (string) self::rate($rate),
                (string) self::rate($operation->vatRate),
                self::millimes($operation->vat),
                self::millimes($operation->amountIncludingVat),
                self::millimes($withheld),
                self::millimes((string) Decimal::of($operation->amountIncludingVat)->sub(Decimal::of($withheld))),
            );
        }, $expense->getWithholdingOperations(), $expense->getWithheldByOperation(3));
        if ([] === $operations) {
            throw new \LogicException('A bill above zero has a part at a VAT rate or at none.');
        }

        return new TejCertificate(
            $matricule->identifier,
            (string) $matricule->category,
            $profile->legalName ?? $profile->name,
            self::address($vendor),
            (string) self::email($vendor),
            (string) self::phone($vendor),
            $paidOn,
            $expense->getId()->toRfc4122(),
            $operations,
        );
    }

    /** A dinar amount of at most three decimals, as whole millimes. */
    private static function millimes(string $dinars): int
    {
        $millimes = Decimal::of($dinars)->mul(1000);
        if (0 !== Decimal::round($millimes, 0)->compare($millimes)) {
            throw new \LogicException(\sprintf('%s TND is not a whole number of millimes.', $dinars));
        }

        return (int) Decimal::format($millimes, 0);
    }

    /**
     * A percentage as TEJ writes it, at most two decimals and no trailing zero (`1.500` is `1.5`); "0" for none; null
     * when it carries a third decimal the platform cannot take.
     */
    private static function rate(?string $percent): ?string
    {
        $value = Decimal::of($percent ?? '0');
        if (0 !== Decimal::round($value, 2)->compare($value)) {
            return null;
        }
        $written = Decimal::format($value, 2);

        return str_contains($written, '.') ? rtrim(rtrim($written, '0'), '.') : $written;
    }

    /** The vendor's own matricule, or the kept vendor's where the platform would not take it. */
    private static function matricule(Vendor $vendor): ?string
    {
        $own = $vendor->getProfile()->identifiers[TejMatricule::KEY] ?? null;

        return null !== $own && null !== TejMatricule::parse($own)?->category ? $own : $vendor->standingFor()->getProfile()->identifiers[TejMatricule::KEY] ?? null;
    }

    /** The vendor's own e-mail, or the kept vendor's where the platform would not take it. */
    private static function email(Vendor $vendor): ?string
    {
        $own = $vendor->getProfile()->email;

        return null !== $own && self::takesEmail($own) ? $own : $vendor->standingFor()->getProfile()->email;
    }

    private static function takesEmail(string $email): bool
    {
        return 1 === preg_match(self::EMAIL, $email);
    }

    private static function phone(Vendor $vendor): ?string
    {
        return $vendor->getProfile()->phone ?? $vendor->standingFor()->getProfile()->phone;
    }

    /** The vendor's own address, or the kept vendor's when it has none, never half of each. */
    private static function address(Vendor $vendor): string
    {
        $own = self::written($vendor->getProfile()->address);

        return '' !== $own ? $own : self::written($vendor->standingFor()->getProfile()->address);
    }

    /** The lines, then the postal code and the city, on one line. */
    private static function written(PostalAddress $address): string
    {
        $city = TypedText::trimmed(($address->postalCode ?? '').' '.($address->city ?? ''));

        return implode(', ', array_filter([$address->line1, $address->line2, $city], static fn (?string $part): bool => null !== $part && '' !== $part));
    }
}
