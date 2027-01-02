<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Domain\Model;

use App\Files\Domain\Model\StoredFile;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\ValueObject\PrintedNames;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerSnapshot;
use App\Module\Quotes\Domain\Exception\InvalidQuote;
use App\Module\Quotes\Domain\Exception\QuoteNotDraft;
use App\Module\Quotes\Domain\Exception\QuoteTransitionRefused;
use App\Module\Quotes\Domain\ValueObject\QuoteHeader;
use App\Module\Quotes\Domain\ValueObject\QuoteLineDetails;
use App\Module\Quotes\Domain\ValueObject\QuotePrint;
use App\Module\Quotes\Domain\ValueObject\QuoteStatus;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\KeptLogo;
use App\Shared\Domain\ValueObject\KeptWording;
use App\Shared\Domain\ValueObject\Receiver;
use App\Shared\Domain\ValueObject\ReceiverCorrection;
use App\Shared\Domain\ValueObject\ReceiverRule;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\ValueObject\SellerSnapshot;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A price an establishment of a company offers a customer, binding until its validity date: a devis, its own record
 * with its own numbering, never the order (docs/SPEC.md § 7, 2026-09-21 14:55). A draft names its establishment, its
 * customer and its lines, every one of them its own company's, and changes freely; sending it gives it its number, its
 * issue and validity days, and what the customer and the seller were called that day. The customer then accepts or
 * refuses it, naming who answered when the company knows, and an accepted quote is invoiced.
 */
#[ORM\Entity]
#[ORM\Table(name: 'quote')]
#[ORM\Index(name: 'idx_quote_company', columns: ['company_id'])]
// The list's own order and its counts, as an invoice's: a page neither sorts nor reads the whole table.
#[ORM\Index(name: 'idx_quote_company_created', columns: ['company_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_quote_company_status', columns: ['company_id', 'status', 'customer_id', 'id'])]
#[ORM\Index(name: 'idx_quote_establishment', columns: ['establishment_id'])]
#[ORM\Index(name: 'idx_quote_customer', columns: ['customer_id'])]
#[ORM\Index(name: 'idx_quote_logo_file', columns: ['logo_file_id'])]
#[ORM\UniqueConstraint(name: 'uniq_quote_company_number', columns: ['company_id', 'number'])]
class Quote implements CompanyOwned
{
    public const int REASON_MAX = 500;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\ManyToOne(targetEntity: Establishment::class)]
    #[ORM\JoinColumn(name: 'establishment_id', nullable: false)]
    private Establishment $establishment;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'customer_id', nullable: false)]
    private Customer $customer;

    #[ORM\Column(length: 16, enumType: QuoteStatus::class)]
    private QuoteStatus $status = QuoteStatus::Draft;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $number = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $issueDate = null;

    /** The last day its price binds; null while it is a draft. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validUntil = null;

    #[ORM\Column(length: QuoteHeader::REFERENCE_MAX, nullable: true)]
    private ?string $customerReference = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notesPrinted = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notesInternal = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $discountAmount = null;

    /** @var array<string, mixed>|null CustomerSnapshot::toArray(), written by sending */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $customerSnapshot = null;

    /** @var array<string, mixed>|null SellerSnapshot::toArray(), written by sending */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $sellerSnapshot = null;

    /** Whether its prices were typed net of tax or tax included: the company's choice when it was made, whatever it chooses since. */
    #[ORM\Column(length: 16, enumType: TaxBasis::class, options: ['default' => 'exclusive'])]
    private TaxBasis $taxBasis;

    /** Where its VAT was rounded, kept when it was sent or given up; null on a draft and on one sent or given up before documents kept it. */
    #[ORM\Column(length: 16, nullable: true, enumType: RoundingPoint::class)]
    private ?RoundingPoint $vatRoundingPoint = null;

    /** @var array<string, mixed>|null QuotePrint::toArray(), written by sending */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $printSettings = null;

    /** The logo it printed when it was sent, kept while it names it; null with none that day, or before logos were kept. */
    #[ORM\ManyToOne(targetEntity: StoredFile::class)]
    #[ORM\JoinColumn(name: 'logo_file_id', nullable: true)]
    private ?StoredFile $logoFile = null;

    /** @var array<string, mixed>|null PrintedNames::toArray(), written by sending */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $printedNames = null;

    /** The day the customer agreed or declined; null before. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $answeredOn = null;

    /** Why the customer declined, when the company was told. */
    #[ORM\Column(length: self::REASON_MAX, nullable: true)]
    private ?string $refusalReason = null;

    /** Who answered for the customer, as the quote copied the name; with the contact it was copied from, when there was one. */
    #[ORM\Column(length: Receiver::NAME_MAX, nullable: true)]
    private ?string $receivedByName = null;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $receivedByContactId = null;

    /**
     * Whom each correction of who received replaced, oldest first, with when and by whose account (ReceiverCorrection):
     * the journal names the field alone.
     *
     * @var list<array{previous: string|null, previousContactId: string|null, correctedAt: string, correctedBy: string|null}>
     */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    private array $receiverCorrections = [];

    /** The invoice the accepted quote was drafted into. An id rather than an association: invoices are their own module. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $invoiceId = null;

    /**
     * The invoices it was given before that one, given up or credited whole since, the first one first: an invoice it was
     * added to does not name it back, and its goods may have left with it. The id of a draft erased since names nothing.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    private array $earlierInvoiceIds = [];

    /** @var Collection<int, QuoteLine> */
    #[ORM\OneToMany(targetEntity: QuoteLine::class, mappedBy: 'quote', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    private Collection $lines;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** Doctrine counts each save, so an editor of an older version is told rather than overwriting it. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    private function __construct(Company $company, \DateTimeImmutable $now, TaxBasis $taxBasis)
    {
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->taxBasis = $taxBasis;
        $this->lines = new ArrayCollection();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * @param list<QuoteLineDetails> $lines
     *
     * @throws InvalidQuote
     */
    public static function create(Company $company, Establishment $establishment, Customer $customer, QuoteHeader $header, array $lines, \DateTimeImmutable $now, TaxBasis $taxBasis = TaxBasis::Exclusive): self
    {
        $quote = new self($company, $now, $taxBasis);
        $quote->establishment = $quote->establishmentOfThisCompany($establishment);
        $quote->customer = $quote->customerOfThisCompany($customer);
        $quote->apply($header);
        $quote->writeLines($quote->linesOfThisCompany($lines));

        return $quote;
    }

    /**
     * @param list<QuoteLineDetails> $lines
     *
     * @return list<string> the fields that changed, none when the revision says what the quote already says
     *
     * @throws QuoteNotDraft
     * @throws InvalidQuote
     */
    public function revise(Establishment $establishment, Customer $customer, QuoteHeader $header, array $lines, \DateTimeImmutable $now): array
    {
        $this->assertDraft('changes');
        $establishment = $this->establishmentOfThisCompany($establishment);
        $customer = $this->customerOfThisCompany($customer);
        $lines = $this->linesOfThisCompany($lines);

        $changed = [];
        if (!$establishment->getId()->equals($this->establishment->getId())) {
            $changed[] = 'establishmentId';
        }
        if (!$customer->getId()->equals($this->customer->getId())) {
            $changed[] = 'customerId';
        }
        $changed = [...$changed, ...$header->differencesFrom($this->getHeader())];
        $linesChanged = \array_map(static fn (QuoteLineDetails $line): array => $line->values(), $lines) !== \array_map(static fn (QuoteLine $line): array => $line->values(), $this->getLines());
        if ($linesChanged) {
            $changed[] = 'lines';
        }
        if ([] === $changed) {
            return [];
        }

        $this->establishment = $establishment;
        $this->customer = $customer;
        $this->apply($header);
        if ($linesChanged) {
            $this->writeLines($lines);
        }
        $this->updatedAt = $now;

        return $changed;
    }

    /**
     * Hands a draft with lines to its customer: its number, its issue day and the last day its price binds. From then
     * on it prints what its customer and its seller were called that day, the rates its taxes had that day, as its
     * settings said that day (`$print`), and keeps what its units and taxes were called that day (`$names`).
     *
     * @throws QuoteNotDraft
     * @throws InvalidQuote
     */
    public function send(string $number, \DateTimeImmutable $issueDate, int $validityDays, QuotePrint $print, PrintedNames $names, \DateTimeImmutable $now, ?RoundingPoint $vatRoundingPoint = null, ?StoredFile $logo = null, KeptWording $wording = new KeptWording()): void
    {
        if (null !== $logo && !$logo->getCompany()->getId()->equals($this->company->getId())) {
            throw new \LogicException('A quote keeps a logo of its own company.');
        }
        $this->assertDraft('is sent', sending: true);
        if ($this->lines->isEmpty()) {
            throw new InvalidQuote('lines', 'A quote is sent with at least one line.', 'lines_required');
        }
        if ($validityDays < 1) {
            throw new InvalidQuote('validityDays', 'A quote binds its price for one day at least.', 'validity_days');
        }
        // Every unit it prints is named before anything is fixed, so a refusal leaves the draft as it was.
        foreach ($this->getLines() as $line) {
            $names->unit($line->getUnit());
        }
        foreach ($this->getLines() as $line) {
            $line->assertCountedByItsUnit();
        }
        foreach ($this->getLines() as $line) {
            $line->retakeTaxes();
        }

        $this->customerSnapshot = CustomerSnapshot::of($this->customer)->toArray();
        $this->sellerSnapshot = SellerSnapshot::of($this->company, $this->establishment)->toArray();
        $this->printSettings = [...$print->toArray(), KeptLogo::KEPT => true, KeptWording::KEPT => $wording->labels];
        $this->logoFile = $logo;
        $this->printedNames = $names->toArray();
        $this->vatRoundingPoint = $vatRoundingPoint;
        $this->status = QuoteStatus::Sent;
        $this->number = $number;
        $this->issueDate = self::day($issueDate);
        $this->validUntil = $this->issueDate->modify(\sprintf('+%d days', $validityDays));
        $this->updatedAt = $now;
    }

    /**
     * Whether a sent quote's price no longer binds: its validity date is before the company's today. Never stored, and
     * never true of a quote already answered.
     */
    public function isExpired(\DateTimeImmutable $today): bool
    {
        return QuoteStatus::Sent === $this->status && null !== $this->validUntil && $this->validUntil < self::day($today);
    }

    /**
     * The customer agreed, on a day from the issue day to the company's today, through whoever answered for them, whom
     * the rule may require or refuse. An expired quote may still be accepted: the company's own gesture, once the
     * customer agreed to it.
     *
     * @throws QuoteTransitionRefused
     * @throws InvalidQuote
     */
    public function accept(\DateTimeImmutable $acceptedOn, \DateTimeImmutable $today, \DateTimeImmutable $now, ReceiverRule $rule, ?Receiver $receiver = null): void
    {
        $this->answer(QuoteStatus::Accepted, $acceptedOn, $today, 'accepted', $rule, $receiver);
        $this->updatedAt = $now;
    }

    /**
     * The customer declined, on a day from the issue day to the company's today, why when the company was told, and who
     * answered for them as the rule says.
     *
     * @throws QuoteTransitionRefused
     * @throws InvalidQuote
     */
    public function refuse(\DateTimeImmutable $refusedOn, ?string $reason, \DateTimeImmutable $today, \DateTimeImmutable $now, ReceiverRule $rule, ?Receiver $receiver = null): void
    {
        $reason = TypedText::trimmed($reason ?? '');
        if (mb_strlen($reason) > self::REASON_MAX) {
            throw new InvalidQuote('reason', \sprintf('At most %d characters.', self::REASON_MAX), 'invalid_text', ['max' => self::REASON_MAX]);
        }
        $this->answer(QuoteStatus::Refused, $refusedOn, $today, 'refused', $rule, $receiver);
        $this->refusalReason = '' === $reason ? null : $reason;
        $this->updatedAt = $now;
    }

    /**
     * Who answered for the customer, put right once the quote is answered: a name misspelt, the wrong contact, or someone
     * named by mistake. Nobody answers a draft or a sent quote, and a cancelled one was never answered. The receiver it
     * replaced is kept beside it, with when and by whom.
     *
     * @return bool whether it changed
     *
     * @throws QuoteTransitionRefused
     */
    public function correctReceiver(?Receiver $receiver, \DateTimeImmutable $now, ?Uuid $by): bool
    {
        $this->assertAnswered();
        if (null === $receiver ? null === $this->receivedByName : $receiver->equals($this->getReceivedBy())) {
            return false;
        }
        $this->receiverCorrections[] = ReceiverCorrection::entry($this->getReceivedBy(), $now, $by);
        $this->receive($receiver);
        $this->updatedAt = $now;

        return true;
    }

    /** @return list<array{previous: string|null, previousContactId: string|null, correctedAt: string, correctedBy: string|null}> */
    public function getReceiverCorrections(): array
    {
        return $this->receiverCorrections;
    }

    /**
     * The answer taken back, one recorded on the wrong quote or one the customer went back on: the quote is sent again,
     * waiting for its answer. Its day, its reason and who gave it go with it; whoever was named stays kept, as one put
     * right does.
     *
     * @throws QuoteTransitionRefused
     */
    public function takeAnswerBack(\DateTimeImmutable $now, ?Uuid $by): void
    {
        $this->assertAnswered('is taken back');
        $receiver = $this->getReceivedBy();
        if (null !== $receiver) {
            $this->receiverCorrections[] = ReceiverCorrection::entry($receiver, $now, $by);
        }
        $this->status = QuoteStatus::Sent;
        $this->answeredOn = null;
        $this->refusalReason = null;
        $this->receive(null);
        $this->updatedAt = $now;
    }

    /** @throws QuoteTransitionRefused unless the customer accepted or refused the quote */
    public function assertAnswered(string $what = 'names who answered'): void
    {
        if (QuoteStatus::Accepted !== $this->status && QuoteStatus::Refused !== $this->status) {
            throw new QuoteTransitionRefused(\sprintf('The quote %s is %s: only an accepted or refused quote %s.', $this->reference(), $this->status->value, $what), ...$this->unlessAbandoned('quote_not_answered'));
        }
    }

    /** Who answered for the customer, as the quote copied them; null before an answer, or when nobody was named. */
    public function getReceivedBy(): ?Receiver
    {
        return null === $this->receivedByName ? null : Receiver::named($this->receivedByName, $this->receivedByContactId);
    }

    /**
     * A draft that will not be sent, or a sent quote no longer pursued before the customer answered, as a validated
     * delivery note is cancelled: a sent one keeps its number, which is never given again. An answer is kept, and so is
     * where its VAT was rounded, so it goes on reading what it came to.
     *
     * @throws QuoteNotDraft
     */
    public function cancel(\DateTimeImmutable $now, ?RoundingPoint $vatRoundingPoint = null): void
    {
        if (QuoteStatus::Sent !== $this->status) {
            $this->assertDraft('or a sent quote is classed without follow-up', cancelling: true);
        }
        $this->vatRoundingPoint ??= $vatRoundingPoint;
        $this->status = QuoteStatus::Cancelled;
        $this->updatedAt = $now;
    }

    /**
     * An accepted quote drafted into an invoice. Whether an earlier invoice of it still stands is the caller's to say,
     * since invoices are their own module.
     *
     * @throws QuoteTransitionRefused
     */
    public function markInvoiced(Uuid $invoiceId, \DateTimeImmutable $now): void
    {
        $this->assertInvoiceable();
        if (null !== $this->invoiceId) {
            $this->earlierInvoiceIds[] = $this->invoiceId->toRfc4122();
        }
        $this->invoiceId = $invoiceId;
        $this->updatedAt = $now;
    }

    /** @throws QuoteTransitionRefused unless the quote is accepted */
    public function assertInvoiceable(): void
    {
        if (QuoteStatus::Accepted !== $this->status) {
            throw new QuoteTransitionRefused(\sprintf('The quote %s is %s: only an accepted quote is invoiced.', $this->reference(), $this->status->value), ...$this->unlessAbandoned('quote_invoice_not_accepted'));
        }
    }

    /** What its customer was called the day the quote was sent; null while it is a draft or was cancelled as one. */
    public function getCustomerSnapshot(): ?CustomerSnapshot
    {
        return null === $this->customerSnapshot ? null : CustomerSnapshot::fromArray($this->customerSnapshot);
    }

    /** The seller as the quote printed it the day it was sent; null while it is a draft. */
    public function getSellerSnapshot(): ?SellerSnapshot
    {
        return null === $this->sellerSnapshot ? null : SellerSnapshot::fromArray($this->sellerSnapshot);
    }

    /**
     * The names its units and the company's taxes had in its language the day it was sent; null while it is a draft,
     * or for one sent before they were kept, which prints them as they are.
     */
    public function getPrintedNames(): ?PrintedNames
    {
        return null === $this->printedNames ? null : PrintedNames::fromArray($this->printedNames);
    }

    /** How the quote printed the day it was sent; null while it is a draft. */
    public function getPrintSettings(): ?QuotePrint
    {
        if (null === $this->printSettings) {
            return null;
        }
        $print = QuotePrint::fromArray($this->printSettings);

        if (true === ($this->printSettings[KeptLogo::KEPT] ?? null)) {
            $print = $print->withLogo(new KeptLogo($this->logoFile?->getId()));
        }
        $wording = KeptWording::fromStored($this->printSettings[KeptWording::KEPT] ?? null);

        return null === $wording ? $print : $print->withWording($wording);
    }

    public function getHeader(): QuoteHeader
    {
        return new QuoteHeader($this->customerReference, $this->notesPrinted, $this->notesInternal, $this->discountAmount);
    }

    /** @return list<QuoteLine> in order */
    public function getLines(): array
    {
        return array_values($this->lines->toArray());
    }

    /**
     * A sent quote is named by its number; an abandoned draft never had one, and is said as abandoned whatever was asked.
     *
     * @throws QuoteNotDraft
     */
    public function assertDraft(string $what, bool $sending = false, bool $cancelling = false): void
    {
        if (QuoteStatus::Draft !== $this->status) {
            $refused = \sprintf('The quote %s is %s: only a draft %s.', $this->reference(), $this->status->value, $what);
            throw match (true) {
                null === $this->number => new QuoteNotDraft($refused, 'quote_draft_cancelled'),
                QuoteStatus::Cancelled === $this->status => new QuoteNotDraft($refused, 'quote_cancelled', ['reference' => $this->number]),
                $sending => new QuoteNotDraft($refused, 'quote_sent_already', ['reference' => $this->number]),
                $cancelling => new QuoteNotDraft($refused, 'quote_not_cancellable', ['reference' => $this->number]),
                default => new QuoteNotDraft($refused, 'quote_no_longer_draft', ['reference' => $this->number]),
            };
        }
    }

    /**
     * @throws QuoteTransitionRefused
     * @throws InvalidQuote
     */
    private function answer(QuoteStatus $answer, \DateTimeImmutable $on, \DateTimeImmutable $today, string $what, ReceiverRule $rule, ?Receiver $receiver): void
    {
        if (QuoteStatus::Sent !== $this->status) {
            $refused = \sprintf('The quote %s is %s: only a sent quote is %s.', $this->reference(), $this->status->value, $what);
            throw match ($this->status) {
                QuoteStatus::Draft => new QuoteTransitionRefused($refused, 'quote_not_sent'),
                QuoteStatus::Cancelled => new QuoteTransitionRefused($refused, ...$this->unlessAbandoned('quote_draft_cancelled')),
                default => new QuoteTransitionRefused($refused, 'quote_answered_already', ['reference' => $this->reference()]),
            };
        }
        $issued = $this->issueDate ?? throw new \LogicException('A sent quote has an issue day.');
        $day = self::day($on);
        if ($day < $issued) {
            throw new InvalidQuote('answeredOn', \sprintf('A quote is answered on or after its issue day, %s.', $issued->format('Y-m-d')), 'on_or_after', ['day' => $issued->format('Y-m-d')]);
        }
        if ($day > self::day($today)) {
            throw new InvalidQuote('answeredOn', 'A quote is answered once the customer did, today at the latest.', 'after_today');
        }
        $refused = $rule->refusal($receiver);
        if (null !== $refused) {
            throw new InvalidQuote('receivedBy', $refused->message, $refused->reason, $refused->params);
        }

        $this->status = $answer;
        $this->answeredOn = $day;
        $this->receive($receiver);
    }

    private function receive(?Receiver $receiver): void
    {
        $this->receivedByName = $receiver?->name;
        $this->receivedByContactId = $receiver?->contactId;
    }

    private function apply(QuoteHeader $header): void
    {
        $this->customerReference = $header->customerReference;
        $this->notesPrinted = $header->notesPrinted;
        $this->notesInternal = $header->notesInternal;
        $this->discountAmount = $header->discountAmount;
    }

    /** @param list<QuoteLineDetails> $lines */
    private function writeLines(array $lines): void
    {
        $this->lines->clear();
        foreach ($lines as $index => $details) {
            $this->lines->add(new QuoteLine($this, $index + 1, $details));
        }
    }

    private function reference(): string
    {
        return $this->number ?? $this->id->toRfc4122();
    }

    /**
     * The reason a refusal of this quote is said with: its own, or that it was classed without follow-up, which is all
     * there is to say of one, by its number once it was sent.
     *
     * @return array{0: string, 1?: array{reference: string}}
     */
    private function unlessAbandoned(string $reason): array
    {
        return match (true) {
            QuoteStatus::Cancelled !== $this->status => [$reason],
            null === $this->number => ['quote_draft_cancelled'],
            default => ['quote_cancelled', ['reference' => $this->number]],
        };
    }

    private static function day(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment->format('Y-m-d'), new \DateTimeZone('UTC'));
    }

    private function establishmentOfThisCompany(Establishment $establishment): Establishment
    {
        if (!$establishment->getCompany()->getId()->equals($this->company->getId())) {
            throw new InvalidQuote('establishmentId', 'A quote is made by an establishment of its own company.', 'unknown_choice');
        }

        return $establishment;
    }

    private function customerOfThisCompany(Customer $customer): Customer
    {
        if (!$customer->getCompany()->getId()->equals($this->company->getId())) {
            throw new InvalidQuote('customerId', 'A quote goes to a customer of its own company.', 'unknown_choice');
        }

        return $customer;
    }

    /**
     * @param list<QuoteLineDetails> $lines
     *
     * @return list<QuoteLineDetails>
     */
    private function linesOfThisCompany(array $lines): array
    {
        $companyId = $this->company->getId();
        foreach ($lines as $index => $line) {
            if (null !== $line->product && !$line->product->getCompany()->getId()->equals($companyId)) {
                throw new InvalidQuote("lines[$index].productId", 'A line offers a product of its own company.', 'unknown_choice');
            }
            if (!$line->unit->getCompany()->getId()->equals($companyId)) {
                throw new InvalidQuote("lines[$index].unitId", 'A line counts in a unit of its own company.', 'unknown_choice');
            }
            foreach ($line->taxes as $tax) {
                if (!$tax->getCompany()->getId()->equals($companyId)) {
                    throw new InvalidQuote("lines[$index].taxComponentIds", 'A line carries taxes of its own company.', 'unknown_tax');
                }
            }
        }

        return $lines;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getEstablishment(): Establishment
    {
        return $this->establishment;
    }

    public function getCustomer(): Customer
    {
        return $this->customer;
    }

    public function getStatus(): QuoteStatus
    {
        return $this->status;
    }

    public function getNumber(): ?string
    {
        return $this->number;
    }

    public function getIssueDate(): ?\DateTimeImmutable
    {
        return $this->issueDate;
    }

    public function getValidUntil(): ?\DateTimeImmutable
    {
        return $this->validUntil;
    }

    public function getAnsweredOn(): ?\DateTimeImmutable
    {
        return $this->answeredOn;
    }

    public function getRefusalReason(): ?string
    {
        return $this->refusalReason;
    }

    /** The invoice the accepted quote was drafted into; null until it is. */
    public function getInvoiceId(): ?Uuid
    {
        return $this->invoiceId;
    }

    /** @return list<Uuid> every invoice it was given, the first one first */
    public function getInvoiceIds(): array
    {
        return [...\array_map(Uuid::fromString(...), $this->earlierInvoiceIds), ...(null === $this->invoiceId ? [] : [$this->invoiceId])];
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** Whether its prices are typed net of tax or tax included. */
    public function getTaxBasis(): TaxBasis
    {
        return $this->taxBasis;
    }

    /** Where its VAT was rounded when it was sent; null on a draft and on one sent before documents kept it. */
    public function getVatRoundingPoint(): ?RoundingPoint
    {
        return $this->vatRoundingPoint;
    }
}
