<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Print;

use App\Files\Application\Files;
use App\Files\Application\StoredFileCorrupted;
use App\Files\Application\StoredFileMissing;
use App\Fiscal\Application\DocumentNames;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\QuantityTotal;
use App\Fiscal\Domain\Calculation\QuantityTotals;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\ValueObject\PrintedNames;
use App\Module\Customers\Domain\ValueObject\CustomerSnapshot;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Application\InvoicePage;
use App\Module\Invoices\Application\InvoiceTotals;
use App\Module\Invoices\Application\NothingToPreview;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Settings\Application\DocumentFormats;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Intl\CurrencyWordsCatalogue;
use App\Shared\Application\MissingPdfsStored;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Pdf\PdfRendererSilent;
use App\Shared\Application\Pdf\RendererPatience;
use App\Shared\Application\PdfRenderer;
use App\Shared\Application\PdfRenderingFailed;
use App\Shared\Application\Storage\StorageSilent;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\AmountInWords;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\SellerSnapshot;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * An invoice's or a credit note's PDF. An issued document is served as it was stored when it was issued, rendered and
 * stored by the worker's next pass or its first download when that failed, and prints the language, mentions and texts
 * issuing kept. A draft, and a cancelled draft, are rendered on request
 * across a watermark with what they would be issued with today, and never stored.
 */
final readonly class PrintInvoice
{
    public function __construct(
        private InvoiceRepository $invoices,
        private InvoiceTotals $totals,
        private InvoiceMentions $mentions,
        private InvoiceTemplate $template,
        private PdfRenderer $renderer,
        private Files $files,
        private ReadSetting $settings,
        private ClockInterface $clock,
        private FiscalPresets $presets,
        private Transactions $transactions,
        private DocumentNames $names,
        private PassFailures $failures,
        private CurrencyWordsCatalogue $words,
    ) {
    }

    /**
     * @throws InvoiceNotFound
     * @throws PdfRenderingFailed
     * @throws StoredFileMissing
     * @throws StoredFileCorrupted
     */
    public function pdf(Company $company, Uuid $id): PrintedInvoice
    {
        $invoice = $this->invoices->ofIdInCompany($id, $company->getId()) ?? throw new InvoiceNotFound();

        return new PrintedInvoice(self::fileName($invoice), match ($invoice->getStatus()) {
            InvoiceStatus::Draft => $this->render($invoice, InvoicePage::DRAFT),
            InvoiceStatus::Cancelled => $this->render($invoice, InvoicePage::CANCELLED),
            InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid => $this->issued($invoice),
        });
    }

    /**
     * A second output of an issued document, rendered again from what issuing kept (its language, texts, seller and
     * print settings) and marked as a copy. Never stored: the original stays the one file issuing wrote.
     *
     * @throws InvoiceNotFound
     * @throws NoCopyOfADraft
     * @throws PdfRenderingFailed
     */
    public function copy(Company $company, Uuid $id, InvoiceCopy $kind): PrintedInvoice
    {
        $invoice = $this->invoices->ofIdInCompany($id, $company->getId()) ?? throw new InvoiceNotFound();
        if (!$invoice->getStatus()->isIssued()) {
            throw new NoCopyOfADraft();
        }
        $stamp = InvoiceCopy::UpToDate === $kind && true === $this->settings->value(new SettingContext($company), 'document.paid_stamp') ? self::stamp($invoice) : null;
        $watermark = InvoiceCopy::Duplicate === $kind ? InvoicePage::DUPLICATE : InvoicePage::COPY;
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone($company->getTimezone()));

        return new PrintedInvoice(self::fileName($invoice, $kind), $this->render($invoice, $watermark, $kind, $today, $stamp));
    }

    /**
     * The company's latest invoice as a design would print it, its first page as a picture, for the screen where the
     * design is chosen (docs/SPEC.md § 7, 2026-10-06 10:19): whatever it is, draft or issued, it prints as it would today
     * or as it was issued, under the preview's watermark, and nothing is stored.
     *
     * @throws NothingToPreview   when the company has no invoice yet
     * @throws PdfRenderingFailed
     */
    public function designPreview(Company $company, DocumentDesign $design): string
    {
        $invoice = $this->invoices->latestOfCompany($company->getId()) ?? throw new NothingToPreview();

        return $this->renderer->firstPage($this->html($invoice, InvoicePage::PREVIEW, design: $design));
    }

    /**
     * Stores a numbered document's PDF as it is issued, unless it already keeps one.
     *
     * @throws InvoiceNotFound
     * @throws PdfRenderingFailed
     */
    public function storeIssued(Uuid $companyId, Uuid $id): void
    {
        $invoice = $this->invoices->ofIdInCompany($id, $companyId) ?? throw new InvoiceNotFound();
        if (null !== $invoice->getNumber() && null === $invoice->getPdfFile()) {
            $this->issued($invoice);
        }
    }

    /**
     * Stores the PDF of each numbered document of the company that keeps none, at most `$limit` of them, the oldest first:
     * one whose PDF could not be stored when it was issued, which its first download would otherwise be the only one to
     * store. A document that cannot be stored (the renderer or the storage refusing it) is named by its number and passed
     * over, so it never holds back the ones after it; the next pass tries it again. A renderer, or a storage, that stopped
     * answering ends the pass once the patience it is given is over, which one pass shares over its companies.
     */
    public function storeMissing(Uuid $companyId, int $limit, RendererPatience $patience = new RendererPatience()): MissingPdfsStored
    {
        $stored = 0;
        $failed = [];
        foreach ($this->invoices->numberedWithoutPdf($companyId, $limit) as ['id' => $id, 'number' => $number]) {
            if ($patience->isOver()) {
                break;
            }
            try {
                $this->storeIssued($companyId, $id);
                ++$stored;
                $patience->answered();
            } catch (PdfRendererSilent $failure) {
                $failed[$number] = $failure->getMessage();
                $patience->unanswered($this->renderer);
            } catch (PdfRenderingFailed $failure) {
                $failed[$number] = $failure->getMessage();
            } catch (\Exception $failure) {
                $failed[$number] = $failure->getMessage();
                if ($failure instanceof StorageSilent) {
                    $patience->storageSilent();
                }
                // It may have failed as it was saved: what it left unsaved would be refused again with the next one's.
                $this->failures->letGo($failure, 'The PDF of invoice {number} at {company} could not be recorded: {reason}', ['number' => $number, 'company' => $companyId->toRfc4122()]);
            }
        }

        return new MissingPdfsStored($stored, $failed);
    }

    private function issued(Invoice $invoice): string
    {
        $stored = $invoice->getPdfFile();
        if (null !== $stored) {
            return $this->files->contents($stored);
        }

        // Rendered before the row is held, which is not kept waiting on the renderer: what an issued document says no
        // longer changes. Then held, as a payment may have saved it since it was read, and read again as it stands.
        $contents = $this->render($invoice, null);

        return $this->transactions->run(function () use ($invoice, $contents): string {
            $held = $this->invoices->lockedOfIdInCompany($invoice->getId(), $invoice->getCompany()->getId()) ?? throw new InvoiceNotFound();
            $stored = $held->getPdfFile();
            if (null !== $stored) {
                return $this->files->contents($stored);
            }
            $held->attachPdf($this->files->store($held->getCompany(), self::fileName($held), 'application/pdf', $contents, null));
            $this->invoices->save($held);

            return $contents;
        });
    }

    /** @param InvoicePage::DRAFT|InvoicePage::CANCELLED|InvoicePage::DUPLICATE|InvoicePage::COPY|null $watermark */
    private function render(Invoice $invoice, ?string $watermark, ?InvoiceCopy $copy = null, ?\DateTimeImmutable $copiedOn = null, ?string $paidStamp = null): string
    {
        return $this->renderer->render($this->html($invoice, $watermark, $copy, $copiedOn, $paidStamp));
    }

    /**
     * @param InvoicePage::DRAFT|InvoicePage::CANCELLED|InvoicePage::DUPLICATE|InvoicePage::COPY|InvoicePage::PREVIEW|null $watermark
     * @param DocumentDesign|null                                                                                          $design    in place of the one it prints in, for a preview
     */
    private function html(Invoice $invoice, ?string $watermark, ?InvoiceCopy $copy = null, ?\DateTimeImmutable $copiedOn = null, ?string $paidStamp = null, ?DocumentDesign $design = null): string
    {
        $company = $invoice->getCompany();
        $customer = $invoice->getCustomer();
        $context = new SettingContext($company, customerGroupId: $customer->standingFor()->getGroup()?->getId(), customerId: $customer->standingFor()->getId());
        $print = $invoice->getPrintSettings() ?? DocumentFormats::print($this->settings, $context, $company);
        $issuedLanguage = $invoice->getLanguage();
        $operations = $invoice->getOperationCategory();
        $kept = $invoice->getPrintedNames();
        if (null === $issuedLanguage) {
            $language = $this->settings->text($context, 'document.language');
            $profile = $company->getProfile();
            $fields = $this->presets->get($company->getFiscalPreset())->invoiceFields;
            $operations = $fields->operationCategory ? $invoice->operations() : null;
            $exemptions = $fields->exemptionMentions ? $invoice->exemptionsOfItsTaxes() : [];
            [$mentions, $latePenaltyText, $footer] = [$this->mentions->asTheyStand($company, $customer, $invoice->getType(), $language, $operations), $profile->latePenaltyText, $profile->invoiceFooterText];
        } else {
            [$language, $mentions, $latePenaltyText, $footer] = [$issuedLanguage, new PrintedMentions($invoice->getMentionKeys(), $invoice->getMentionParameters()), $invoice->getLatePenaltyText(), $invoice->getFooter()];
            $exemptions = $invoice->getExemptionMentions();
        }

        $figures = $this->totals->figures($invoice);
        // The original prints what was issued; a copy or a preview does too unless the company keeps the names live.
        $names = null !== $kept && (null === $watermark || true === $this->settings->value(new SettingContext($company), 'document.names_as_issued'))
            ? $kept
            : $this->names->now($company, $language, \array_map(static fn (InvoiceLine $line): Unit => $line->getUnit(), $invoice->getLines()));

        return $this->template->html(new InvoicePage(
            $invoice,
            $figures,
            $invoice->getCustomerSnapshot() ?? CustomerSnapshot::of($customer),
            $invoice->getSellerSnapshot() ?? SellerSnapshot::of($company, $invoice->getEstablishment()),
            $watermark,
            $language,
            $print->printedNotes,
            $mentions->keys,
            $latePenaltyText,
            $footer,
            $print->dateFormat,
            $print->numberFormat,
            $print->amountInWords ? AmountInWords::of($figures->total, $this->words->of($company->getCurrency()), $language) : null,
            $print->howToPay,
            $copy,
            $copiedOn,
            $paidStamp,
            $mentions->parameters,
            $design ?? (null === $watermark || null === $invoice->getPrintSettings() ? $print->design : DocumentFormats::reprintDesign($this->settings, $company, $print->design)),
            InvoiceType::CreditNote === $invoice->getType() ? null : $print->savingsPrinted($figures->savings),
            self::quantities($invoice, $names),
            $operations,
            $names,
            // The original and its duplicate show the invoice as issued, whatever was put right since; the up-to-date
            // copy and a draft say who is named now. Read from the number, not the watermark: an original rendered on
            // its first download, when storing it at issue failed, still prints what was issued.
            InvoiceCopy::UpToDate !== $copy && null !== $invoice->getNumber() ? $invoice->getPrintedReceiverName() : $invoice->getHeader()->receivedBy?->name,
            $exemptions,
        ));
    }

    /**
     * What the lines carry in each unit; a line giving a deposit back carries nothing.
     *
     * @return list<QuantityTotal>
     */
    private static function quantities(Invoice $invoice, PrintedNames $names): array
    {
        $lines = array_values(array_filter($invoice->getLines(), static fn (InvoiceLine $line): bool => null === $line->getDeduction()));

        return QuantityTotals::ofUnits(\array_map(static fn (InvoiceLine $line): array => [$line->getUnit(), $line->getQuantity()], $lines), $names);
    }

    /**
     * What became of an issued invoice, as its up-to-date copy stamps it: « Acquittée » only when money paid it, « Soldée »
     * when a credit note closed it (alone or after part of it was paid), « Réglée partiellement » while some is still due.
     *
     * @return 'paid'|'settled'|'partial'|null
     */
    private static function stamp(Invoice $invoice): ?string
    {
        $credited = Decimal::of($invoice->getIssuedFigures()->amountCredited ?? '0');

        return match ($invoice->getStatus()) {
            InvoiceStatus::Paid => 0 === $credited->compare(0) ? 'paid' : 'settled',
            InvoiceStatus::PartiallyPaid => 'partial',
            default => null,
        };
    }

    private static function fileName(Invoice $invoice, ?InvoiceCopy $copy = null): string
    {
        $number = $invoice->getNumber();
        $suffix = null === $copy ? '' : '-'.$copy->value;

        // A numbering format may carry slashes, which a file name may not.
        return null === $number ? \sprintf('invoice-%s.pdf', $invoice->getId()->toRfc4122()) : str_replace('/', '-', $number).$suffix.'.pdf';
    }
}
