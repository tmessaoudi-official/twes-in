<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Files\Application\AttachmentRefused;
use App\Files\Application\Attachments;
use App\Files\Application\StoredFileCorrupted;
use App\Files\Application\StoredFileMissing;
use App\Files\Domain\Model\Attachment;
use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Application\Rounding\VatRoundingPoints;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\Expenses\Domain\Exception\ExpenseTransitionRefused;
use App\Module\Expenses\Domain\Exception\InvalidExpense;
use App\Module\Expenses\Domain\Model\Expense;
use App\Module\Expenses\Domain\Model\ExpenseCategory;
use App\Module\Expenses\Domain\Repository\ExpenseCategoryRepository;
use App\Module\Expenses\Domain\Repository\ExpenseRepository;
use App\Module\Expenses\Domain\ValueObject\ExpenseAmountLine;
use App\Module\Expenses\Domain\ValueObject\ExpenseAmounts;
use App\Module\Expenses\Domain\ValueObject\ExpenseSearch;
use App\Module\Expenses\Domain\ValueObject\ExpenseStatus;
use App\Module\Expenses\Domain\ValueObject\TejOperationCode;
use App\Module\Vendors\Application\VendorNameSettings;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\Repository\VendorRepository;
use App\ModuleRegistry\Application\ModuleStates;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\Tree;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A company's expenses and the files they rest on. The vendor, category and tax an expense names are looked up in its
 * company; the figures are the expense's own. A receipt is attached at any status, since one often arrives after the
 * expense is recorded, but only a draft loses one. Audited with field names, never values. A file attached or detached
 * runs in the same transaction as its audit row, so a refused row takes the attachment row back with it.
 */
final readonly class ManageExpenses implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'expense';
    public const string CREATED = 'expense.created';
    public const string REVISED = 'expense.revised';
    public const string RECORDED = 'expense.recorded';
    public const string PAID = 'expense.paid';
    public const string WITHHOLDING_CLASSIFIED = 'expense.withholding_classified';
    public const string VENDOR_CORRECTED = 'expense.vendor_corrected';
    public const string ATTACHMENT_ADDED = 'expense.attachment_added';
    public const string ATTACHMENT_REMOVED = 'expense.attachment_removed';
    public const string ATTACHMENT_RESTORED = 'expense.attachment_restored';
    /** The module whose records an expense's vendor is: named by key, as the application layer knows no manifest. */
    public const string VENDORS_MODULE = 'vendors';

    public function __construct(
        private ExpenseRepository $expenses,
        private ExpenseCategoryRepository $categories,
        private VendorRepository $vendors,
        private TaxComponentRepository $taxes,
        private CurrencyScales $scales,
        private Attachments $attachments,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private ModuleStates $modules,
        private VatRoundingPoints $points,
        private RecordVersions $versions,
        private ReadSetting $settings,
        private OpenBooks $books,
    ) {
    }

    /**
     * One page of the company's expenses, searched, narrowed and sorted by the database.
     *
     * @return Page<Expense>
     */
    public function search(Company $company, ExpenseSearch $search, PageRequest $page): Page
    {
        $search = $this->withSubcategories($company, $search);

        return $this->expenses->search($company->getId(), $search->late ? $search->lateBefore($this->lateBefore($company)) : $search, $page);
    }

    /** The first due day not yet late on the company's own day, its days of grace counted (ExpenseSettings). */
    public function lateBefore(Company $company): string
    {
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d'), new \DateTimeZone('UTC'));

        return ExpenseSettings::lateBefore($this->settings, $company, $today);
    }

    /**
     * Whether the company's screens name a vendor merged away by its own name rather than the vendor kept for it
     * (`vendors.merged_names_on_screens`); the books keep the vendor recorded either way.
     */
    public function namesVendorAsRecorded(Company $company): bool
    {
        return VendorNameSettings::RECORDED === $this->settings->value(new SettingContext($company), VendorNameSettings::MERGED_NAMES);
    }

    /**
     * What each status chip of the list would show under the same search, « En retard » by the rule its badge reads.
     *
     * @return array{all: int, statuses: array<string, int>}
     */
    public function statusCounts(Company $company, ExpenseSearch $search): array
    {
        return $this->expenses->statusCounts($company->getId(), $this->withSubcategories($company, $search)->lateBefore($this->lateBefore($company)));
    }

    /**
     * A category picked stands for itself and every category under it (docs/SPEC.md § 7, row 197). The list, its counts
     * and its file all ask through here, so the three widen it alike. A company's categories are few, so they are read
     * whole; one of another company is not among them and stands for itself alone, which matches no row of this one.
     */
    private function withSubcategories(Company $company, ExpenseSearch $search): ExpenseSearch
    {
        if ([] === $search->categories) {
            return $search;
        }
        $parents = [];
        foreach ($this->categories->ofCompany($company->getId()) as $category) {
            $parents[$category->getId()->toRfc4122()] = $category->getParent()?->getId()->toRfc4122();
        }

        return $search->withCategories(Tree::withDescendants($search->categories, $parents));
    }

    /** @throws ExpenseNotFound */
    public function get(Company $company, Uuid $id): Expense
    {
        return $this->expenses->ofIdInCompany($id, $company->getId()) ?? throw new ExpenseNotFound();
    }

    /**
     * The expense as every change of it and of its files reads it, held until the change is done: its files have rows of
     * their own, so nothing else would stop one from coming off an expense entered in the books meanwhile.
     *
     * @throws ExpenseNotFound
     */
    private function held(Company $company, Uuid $id): Expense
    {
        return $this->expenses->lockedOfIdInCompany($id, $company->getId()) ?? throw new ExpenseNotFound();
    }

    /** @throws InvalidExpense */
    public function create(Company $company, ExpenseInput $input, ?Uuid $actorUserId): Expense
    {
        return $this->transactions->run(fn (): Expense => $this->made($company, $input, $actorUserId, [], false));
    }

    /**
     * A new draft copied from one of the company's expenses and dated on `$day`, as a recurring expense makes it: written
     * by no one, it records where it came from in its audit entry. It goes through the same checks as one typed, so a
     * rate, a category or a vendor that may no longer be named refuses the copy.
     *
     * @param bool                 $amountToCheck whether its amount is to be checked against the bill before it is recorded
     * @param array<string, mixed> $origin        what made it, kept with its creation
     *
     * @throws ExpenseNotFound
     * @throws InvalidExpense
     */
    public function draftFromModel(Company $company, Uuid $modelId, \DateTimeImmutable $day, bool $amountToCheck, array $origin): Expense
    {
        return $this->transactions->run(function () use ($company, $modelId, $day, $amountToCheck, $origin): Expense {
            $input = ExpenseInput::copyOf($this->get($company, $modelId), $day, $this->scales->of($company->getCurrency()));

            return $this->made($company, $input, null, $origin, $amountToCheck);
        });
    }

    /**
     * « Dupliquer »: a copy of an expense as a new draft dated on the company's today, whatever the original's state,
     * made as a recurring expense makes one and through the same checks as one typed. What the bill that came gave the
     * original (the vendor's reference, the files, the payment, its entry in the books) is not copied.
     *
     * @throws ExpenseNotFound
     * @throws InvalidExpense
     */
    public function duplicate(Company $company, Uuid $id, ?Uuid $actorUserId): Expense
    {
        return $this->transactions->run(function () use ($company, $id, $actorUserId): Expense {
            $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d'), new \DateTimeZone('UTC'));
            $input = ExpenseInput::copyOf($this->get($company, $id), $today, $this->scales->of($company->getCurrency()));

            return $this->made($company, $input, $actorUserId, ['duplicateOfExpenseId' => $id->toRfc4122()], false);
        });
    }

    /**
     * `$version` is the one the editor opened; a save over a later one is refused before anything is changed.
     *
     * @throws ExpenseNotFound
     * @throws ExpenseTransitionRefused
     * @throws InvalidExpense
     * @throws RecordChanged
     */
    public function revise(Company $company, Uuid $id, ExpenseInput $input, ?Uuid $actorUserId, ?int $version = null): Expense
    {
        return $this->transactions->run(function () use ($company, $id, $input, $actorUserId, $version): Expense {
            $expense = $this->held($company, $id);
            // A document past its draft says so before any version: a resend of what the screen held is told the state it stands in, never a save since.
            $expense->assertDraft('revised');
            if (null !== $version) {
                $this->versions->expect($expense, $version);
            }
            $changed = $expense->revise($input->details, $this->amounts($company, $input), $this->vendor($company, $input->vendorId, $expense->getVendor()), $this->category($company, $input->categoryId), $this->scales->of($company->getCurrency()), $this->points->ofCompany($company), $this->clock->now());
            if ([] !== $changed) {
                $this->expenses->save($expense);
                $this->record($company, $expense->getId(), self::REVISED, ['fields' => $changed], $actorUserId);
            }

            return $expense;
        });
    }

    /**
     * @throws ExpenseNotFound
     * @throws ExpenseTransitionRefused
     * @throws InvalidExpense
     */
    public function recordInBooks(Company $company, Uuid $id, ?Uuid $actorUserId): Expense
    {
        return $this->transactions->run(function () use ($company, $id, $actorUserId): Expense {
            $expense = $this->held($company, $id);
            // Entering it in the books dates it there: a closed period takes no vendor invoice.
            $this->books->admit($company, $expense->getDate());
            // A draft put back from the bin after a merge still names the vendor merged away, which the merge never moved:
            // the books and the withholding certificates would keep the duplicate.
            $vendor = $expense->getVendor();
            $kept = $vendor?->getMergedInto();
            if (null !== $vendor && null !== $kept) {
                $number = $vendor->getNumber();
                throw new InvalidExpense('vendorId', \sprintf('The vendor %s was merged into %s: an expense recorded names the vendor kept.', $number, $kept->getNumber()), 'vendor_merged_draft', ['number' => $number, 'kept' => $kept->getNumber()]);
            }
            $expense->record($this->clock->now());
            $this->expenses->save($expense);
            $this->record($company, $expense->getId(), self::RECORDED, [], $actorUserId);

            return $expense;
        });
    }

    /**
     * Pays a recorded expense. What is withheld from the supplier is the rate said, "0" for none, or — no rate said —
     * the preset's withholding when the expense reaches its threshold (docs/SPEC.md § 7, RPT-09). A withholding names the
     * vendor it is made from: where the expense names none, `$vendorId` says it, in place of the payee in words.
     *
     * @throws ExpenseNotFound
     * @throws ExpenseTransitionRefused
     * @throws InvalidExpense
     */
    public function pay(Company $company, Uuid $id, PaymentMethod $method, \DateTimeImmutable $paidOn, ?Uuid $actorUserId, ?string $withholdingRate = null, ?TejOperationCode $operationCode = null, ?Uuid $vendorId = null): Expense
    {
        return $this->transactions->run(function () use ($company, $id, $method, $paidOn, $actorUserId, $withholdingRate, $operationCode, $vendorId): Expense {
            $expense = $this->held($company, $id);
            $this->books->admit($company, $paidOn);
            $now = $this->clock->now();
            $rate = $withholdingRate ?? $this->suggestedWithholdingRate($company, $expense);
            [$before, $payee] = [$expense->getVendor(), $expense->getPayee()];
            $expense->pay($method, $paidOn, $now->setTimezone(new \DateTimeZone($company->getTimezone())), $now, $rate, $this->scales->of($company->getCurrency()), $operationCode, $this->vendor($company, $vendorId, $before));
            $this->expenses->save($expense);
            $fields = ['paymentMethod', 'paidOn'];
            if ($before !== $expense->getVendor()) {
                $fields = [...$fields, ...self::vendorFields($payee)];
            }
            if (null !== $expense->getWithholdingRate()) {
                $fields[] = 'withholdingRate';
            }
            if (null !== $expense->getWithholdingOperationCode()) {
                $fields[] = 'withholdingOperationCode';
            }
            $this->record($company, $expense->getId(), self::PAID, ['fields' => $fields], $actorUserId);

            return $expense;
        });
    }

    /**
     * Says, corrects or takes back what a paid expense's withholding is to the TEJ platform, and names the vendor it was
     * withheld from where the expense names none; audited when it changes.
     *
     * @throws ExpenseNotFound
     * @throws ExpenseTransitionRefused
     * @throws InvalidExpense
     */
    public function classifyWithholding(Company $company, Uuid $id, ?TejOperationCode $operationCode, ?Uuid $actorUserId, ?Uuid $vendorId = null): Expense
    {
        return $this->transactions->run(function () use ($company, $id, $operationCode, $actorUserId, $vendorId): Expense {
            $expense = $this->held($company, $id);
            $now = $this->clock->now();
            $fields = [];
            $vendor = $this->vendor($company, $vendorId, $expense->getVendor());
            $payee = $expense->getPayee();
            if (null !== $vendor && $expense->nameVendorPaid($vendor, $now)) {
                $fields = self::vendorFields($payee);
            }
            if ($expense->classifyWithholding($operationCode, $now)) {
                $fields[] = 'withholdingOperationCode';
            }
            if ([] !== $fields) {
                $this->expenses->save($expense);
                $this->record($company, $expense->getId(), self::WITHHOLDING_CLASSIFIED, ['fields' => $fields], $actorUserId);
            }

            return $expense;
        });
    }

    /**
     * Puts right the vendor a paid expense names, until the books are closed on the expense's own day or on its
     * payment's: both the bill and the payment are read there under that vendor. Audited by the field's name; its
     * withholding, if it was already declared, is put right with the tax office, which nothing here knows of.
     *
     * @throws ExpenseNotFound
     * @throws ExpenseTransitionRefused
     * @throws InvalidExpense
     */
    public function correctVendor(Company $company, Uuid $id, Uuid $vendorId, ?Uuid $actorUserId): Expense
    {
        return $this->transactions->run(function () use ($company, $id, $vendorId, $actorUserId): Expense {
            $expense = $this->held($company, $id);
            $vendor = $this->vendor($company, $vendorId, $expense->getVendor()) ?? throw new \LogicException('A vendor asked for by its id is found or refused.');
            if ($expense->correctVendor($vendor, $this->clock->now())) {
                $this->books->admit($company, $expense->getDate());
                $this->books->admit($company, $expense->getPaidOn() ?? throw new \LogicException('A paid expense has its payment\'s day.'));
                $this->expenses->save($expense);
                $this->record($company, $expense->getId(), self::VENDOR_CORRECTED, ['fields' => ['vendorId']], $actorUserId);
            }

            return $expense;
        });
    }

    /** @return list<string> what a vendor named in place of no one, or of a payee in words, changes */
    private static function vendorFields(?string $payee): array
    {
        return null === $payee ? ['vendorId'] : ['vendorId', 'payee'];
    }

    /**
     * What paying this expense withholds unless told otherwise: the company's one active withholding on a total, when
     * the expense's gross less its fixed charges reaches its threshold. The TN preset's RS1 is 1 % from 1 000 TND taxes
     * included, the stamp aside (art. 52 of the IRPP and IS code, docs/fiscal/TN.md § 5 and § 5a). None for an expense that is not recorded, for a company with no
     * such withholding, or with several, since which one applies depends on the supplier and is said on the payment.
     */
    public function suggestedWithholdingRate(Company $company, Expense $expense): ?string
    {
        if (ExpenseStatus::Recorded !== $expense->getStatus()) {
            return null;
        }
        $withholdings = array_values(array_filter(
            $this->taxes->ofCompany($company->getId()),
            static fn (TaxComponent $tax): bool => TaxKind::WithholdingTotal === $tax->getKind() && $tax->isActive(),
        ));
        $rate = 1 === \count($withholdings) ? $withholdings[0]->getRate() : null;
        if (null === $rate) {
            return null;
        }
        $threshold = $withholdings[0]->getThreshold();
        if (null !== $threshold && Decimal::of($expense->getWithholdingBase())->compare(Decimal::of($threshold)) < 0) {
            return null;
        }

        return Decimal::format(Decimal::of($rate), 3);
    }

    /**
     * @return list<Attachment>
     *
     * @throws ExpenseNotFound
     */
    public function attachments(Company $company, Uuid $id): array
    {
        return $this->attachments->of($company, self::ENTITY_TYPE, $this->get($company, $id)->getId());
    }

    public function attachmentCount(Expense $expense): int
    {
        return \count($this->attachments->of($expense->getCompany(), self::ENTITY_TYPE, $expense->getId()));
    }

    /**
     * Each expense's attachment count, read once for a whole list page (audit PF-07).
     *
     * @param list<Expense> $expenses
     *
     * @return array<string, int> by expense id (RFC 4122)
     */
    public function attachmentCounts(Company $company, array $expenses): array
    {
        return $this->attachments->countsOf($company, self::ENTITY_TYPE, \array_map(static fn (Expense $expense): Uuid => $expense->getId(), $expenses));
    }

    /**
     * @throws ExpenseNotFound
     * @throws AttachmentRefused
     */
    public function attach(Company $company, Uuid $id, string $name, string $contents, ?Uuid $actorUserId): Attachment
    {
        return $this->transactions->run(function () use ($company, $id, $name, $contents, $actorUserId): Attachment {
            $expense = $this->held($company, $id);
            $attachment = $this->attachments->attach($company, self::ENTITY_TYPE, $expense->getId(), $name, $contents, $actorUserId);
            $this->record($company, $expense->getId(), self::ATTACHMENT_ADDED, ['attachmentId' => $attachment->getId()->toRfc4122()], $actorUserId);

            return $attachment;
        });
    }

    /**
     * @return array{Attachment, string} the attachment and its bytes
     *
     * @throws ExpenseNotFound
     * @throws AttachmentNotFound
     * @throws StoredFileMissing
     * @throws StoredFileCorrupted
     */
    public function attachmentContents(Company $company, Uuid $id, Uuid $attachmentId): array
    {
        $attachment = $this->attachment($company, $id, $attachmentId);

        return [$attachment, $this->attachments->contents($attachment)];
    }

    /**
     * @throws ExpenseNotFound
     * @throws AttachmentNotFound
     * @throws ExpenseTransitionRefused
     */
    public function detach(Company $company, Uuid $id, Uuid $attachmentId, ?Uuid $actorUserId): void
    {
        $this->transactions->run(function () use ($company, $id, $attachmentId, $actorUserId): void {
            $expense = $this->held($company, $id);
            $attachment = $this->attachment($company, $id, $attachmentId);
            $expense->assertDraft('stripped of a file');
            $this->attachments->detach($attachment);
            $this->record($company, $id, self::ATTACHMENT_REMOVED, ['attachmentId' => $attachmentId->toRfc4122()], $actorUserId);
        });
    }

    /**
     * « Annuler » after a file came off a draft: it is put back where it was. A recorded expense rests on what it held
     * when it was recorded, so nothing comes back onto it.
     *
     * @throws ExpenseNotFound
     * @throws AttachmentNotFound
     * @throws ExpenseTransitionRefused
     * @throws AttachmentRefused        when the expense already holds as many files as it may
     */
    public function restore(Company $company, Uuid $id, Uuid $attachmentId, ?Uuid $actorUserId): void
    {
        $this->transactions->run(function () use ($company, $id, $attachmentId, $actorUserId): void {
            $expense = $this->held($company, $id);
            $expense->assertDraft('given a file back');
            $this->attachments->restore($company, self::ENTITY_TYPE, $expense->getId(), $attachmentId) ?? throw new AttachmentNotFound();
            $this->record($company, $id, self::ATTACHMENT_RESTORED, ['attachmentId' => $attachmentId->toRfc4122()], $actorUserId);
        });
    }

    private function attachment(Company $company, Uuid $id, Uuid $attachmentId): Attachment
    {
        return $this->attachments->find($company, self::ENTITY_TYPE, $this->get($company, $id)->getId(), $attachmentId) ?? throw new AttachmentNotFound();
    }

    /**
     * The vendor an expense names. While Vendors is switched off it names no new one, and a draft keeps the one it has,
     * since its form no longer shows the field but still sends what it read.
     */
    private function vendor(Company $company, ?Uuid $id, ?Vendor $kept): ?Vendor
    {
        if (null === $id) {
            return null;
        }
        if (!$id->equals($kept?->getId()) && !$this->modules->isEnabled($company->getId(), self::VENDORS_MODULE)) {
            throw new InvalidExpense('vendorId', 'Vendors is switched off: an expense names no vendor it did not already.', 'unknown_choice');
        }

        return $this->vendors->ofIdInCompany($id, $company->getId()) ?? throw new InvalidExpense('vendorId', 'No vendor of this company has this id.', 'unknown_choice');
    }

    private function category(Company $company, ?Uuid $id): ?ExpenseCategory
    {
        return null === $id ? null : ($this->categories->ofIdInCompany($id, $company->getId()) ?? throw new InvalidExpense('categoryId', 'No expense category of this company has this id.', 'unknown_choice'));
    }

    /**
     * The bill as the expense takes it, each tax looked up in the company.
     *
     * @throws InvalidExpense
     */
    private function amounts(Company $company, ExpenseInput $input): ExpenseAmounts
    {
        $lines = [];
        $scale = $this->scales->of($company->getCurrency());
        foreach ($input->lines as $at => $line) {
            try {
                $lines[] = new ExpenseAmountLine($line['amountNet'], \array_map(fn (Uuid $id): TaxComponent => $this->tax($company, $id, 'taxComponentIds'), $line['taxComponentIds']), $scale);
            } catch (InvalidExpense $refused) {
                throw $refused->within("lines[$at]");
            }
        }

        return new ExpenseAmounts($lines, \array_map(fn (Uuid $id): TaxComponent => $this->tax($company, $id, 'documentTaxComponentIds'), $input->documentTaxComponentIds), $input->printedTaxes);
    }

    /** @throws InvalidExpense */
    private function tax(Company $company, Uuid $id, string $field): TaxComponent
    {
        return $this->taxes->ofIdInCompany($id, $company->getId()) ?? throw new InvalidExpense($field, 'No tax of this company has this id.', 'unknown_tax');
    }

    /**
     * @param array<string, mixed> $origin
     *
     * @throws InvalidExpense
     */
    private function made(Company $company, ExpenseInput $input, ?Uuid $actorUserId, array $origin, bool $amountToCheck): Expense
    {
        $expense = Expense::create($company, $input->details, $this->amounts($company, $input), $this->vendor($company, $input->vendorId, null), $this->category($company, $input->categoryId), $this->scales->of($company->getCurrency()), $this->points->ofCompany($company), $this->clock->now());
        if ($amountToCheck) {
            $expense->askAmountChecked();
        }
        $this->expenses->save($expense);
        $this->record($company, $expense->getId(), self::CREATED, $origin, $actorUserId);

        return $expense;
    }

    /** @param array<string, mixed> $changes */
    private function record(Company $company, Uuid $expenseId, string $action, array $changes, ?Uuid $actorUserId): void
    {
        $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $expenseId, $action, $actorUserId, $changes, $company->getId()));
    }

    public function auditActions(): array
    {
        return [
            self::ATTACHMENT_ADDED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::ATTACHMENT_REMOVED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::ATTACHMENT_RESTORED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::CREATED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::PAID => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::RECORDED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::REVISED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::VENDOR_CORRECTED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::WITHHOLDING_CLASSIFIED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
