<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Domain\Model;

use App\Files\Domain\Model\StoredFile;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\ValueObject\PrintedNames;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerSnapshot;
use App\Module\DeliveryNotes\Domain\Event\DeliveryNoteCancelled;
use App\Module\DeliveryNotes\Domain\Event\DeliveryNoteValidated;
use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteNotDraft;
use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteTransitionRefused;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveredQuantity;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteHeader;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteLineDetails;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNotePrint;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Module\DeliveryNotes\Domain\ValueObject\PrintedDelivery;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Domain\Service\CompanyOwned;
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
 * Goods an establishment of a company hands to a customer. A draft names its
 * establishment, its customer and its lines, every one of them its own company's, and changes freely; the number,
 * the issue day and what the customer was called that day arrive with validation.
 */
#[ORM\Entity]
#[ORM\Table(name: 'delivery_note')]
#[ORM\Index(name: 'idx_delivery_note_company', columns: ['company_id'])]
// The list's own order and its counts, as an invoice's: a page neither sorts nor reads the whole table.
#[ORM\Index(name: 'idx_delivery_note_company_created', columns: ['company_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_delivery_note_company_status', columns: ['company_id', 'status', 'customer_id', 'id'])]
#[ORM\Index(name: 'idx_delivery_note_establishment', columns: ['establishment_id'])]
#[ORM\Index(name: 'idx_delivery_note_customer', columns: ['customer_id'])]
#[ORM\Index(name: 'idx_delivery_note_pdf_file', columns: ['pdf_file_id'])]
#[ORM\Index(name: 'idx_delivery_note_logo_file', columns: ['logo_file_id'])]
#[ORM\Index(name: 'idx_delivery_note_invoiced_by_invoice', columns: ['invoiced_by_invoice_id'])]
#[ORM\UniqueConstraint(name: 'uniq_delivery_note_company_number', columns: ['company_id', 'number'])]
class DeliveryNote implements CompanyOwned
{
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

    #[ORM\Column(length: 16, enumType: DeliveryNoteStatus::class)]
    private DeliveryNoteStatus $status = DeliveryNoteStatus::Draft;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $number = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $issueDate = null;

    /**
     * The moment the goods arrived, in UTC to the second; on a note not yet delivered, the day it expects them, as the
     * company's midnight. One moment rather than a day, so several deliveries of one day keep their order and a dispute
     * has its time (docs/SPEC.md § 7, 2026-09-21 17:45).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deliveryDate = null;

    /** Whether the goods were handed over: a note invoiced straight from validated keeps the day it expected, no delivery. */
    #[ORM\Column(options: ['default' => false])]
    private bool $delivered = false;

    #[ORM\Embedded(class: PostalAddress::class, columnPrefix: 'delivery_')]
    private PostalAddress $deliveryAddress;

    #[ORM\Column(length: DeliveryNoteHeader::REFERENCE_MAX, nullable: true)]
    private ?string $customerReference = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $remarksPrinted = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notesInternal = null;

    /** Who received the goods, as the note prints it; with the contact it was copied from, when there was one. */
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

    /** Who received, as the note's issued print names them: the receiver when it was validated, kept as it was then. */
    #[ORM\Column(length: Receiver::NAME_MAX, nullable: true)]
    private ?string $printedReceiverName = null;

    /** @var array<string, mixed>|null CustomerSnapshot::toArray(), written by validation */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $customerSnapshot = null;

    /** @var array<string, mixed>|null SellerSnapshot::toArray(), written by validation */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $sellerSnapshot = null;

    /** Whether its prices were typed net of tax or tax included: the company's choice when it was made, whatever it chooses since. */
    #[ORM\Column(length: 16, enumType: TaxBasis::class, options: ['default' => 'exclusive'])]
    private TaxBasis $taxBasis;

    /** Where its VAT was rounded, kept when it was validated or given up; null on a draft and on one validated or given up before documents kept it. */
    #[ORM\Column(length: 16, nullable: true, enumType: RoundingPoint::class)]
    private ?RoundingPoint $vatRoundingPoint = null;

    /** @var array<string, mixed>|null DeliveryNotePrint::toArray(), written by validation */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $printSettings = null;

    /** The logo it printed when it was validated, kept while it names it; null with none that day, or before logos were kept. */
    #[ORM\ManyToOne(targetEntity: StoredFile::class)]
    #[ORM\JoinColumn(name: 'logo_file_id', nullable: true)]
    private ?StoredFile $logoFile = null;

    /** @var array<string, mixed>|null PrintedNames::toArray(), written by validation */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $printedNames = null;

    /** The PDF as the note was issued; null until it is stored. */
    #[ORM\ManyToOne(targetEntity: StoredFile::class)]
    #[ORM\JoinColumn(name: 'pdf_file_id', nullable: true)]
    private ?StoredFile $pdfFile = null;

    /** The issued invoice the note is on; null until one is. An id rather than an association: invoices are their own module. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $invoicedByInvoiceId = null;

    /** @var list<DomainEvent> recorded since they were last released; never stored */
    private array $events = [];

    /** @var Collection<int, DeliveryNoteLine> */
    #[ORM\OneToMany(targetEntity: DeliveryNoteLine::class, mappedBy: 'deliveryNote', cascade: ['persist'], orphanRemoval: true)]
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
     * @param list<DeliveryNoteLineDetails> $lines
     *
     * @throws InvalidDeliveryNote
     */
    public static function create(Company $company, Establishment $establishment, Customer $customer, DeliveryNoteHeader $header, array $lines, \DateTimeImmutable $now, TaxBasis $taxBasis = TaxBasis::Exclusive): self
    {
        $note = new self($company, $now, $taxBasis);
        $note->establishment = $note->establishmentOfThisCompany($establishment);
        $note->customer = $note->customerOfThisCompany($customer);
        $note->apply($header);
        $note->writeLines($note->linesOfThisCompany($lines));

        return $note;
    }

    /**
     * @param list<DeliveryNoteLineDetails> $lines
     *
     * @return list<string> the fields that changed, none when the revision says what the note already says
     *
     * @throws DeliveryNoteNotDraft
     * @throws InvalidDeliveryNote
     */
    public function revise(Establishment $establishment, Customer $customer, DeliveryNoteHeader $header, array $lines, \DateTimeImmutable $now): array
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
        $linesChanged = \array_map(static fn (DeliveryNoteLineDetails $line): array => $line->values(), $lines) !== \array_map(static fn (DeliveryNoteLine $line): array => $line->values(), $this->getLines());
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
     * Gives a draft with lines its number and issue day. From then on it prints what its customer was called that day,
     * the rates its taxes had that day, and, when it names no delivery address, where the customer takes goods
     * (its shipping address, else its billing one), it prints as its settings said that day (`$print`), and it keeps
     * what its units and taxes were called that day (`$names`). It prints who receives the goods as named then: the
     * draft's receiver, or `$receiver` when one is given as it is validated; nobody where its customer's documents name
     * nobody (`$rule` off), which refuses a receiver given and drops one the draft kept from before, as a delivery does.
     * Records `delivery_note.validated`.
     *
     * @throws DeliveryNoteNotDraft
     * @throws InvalidDeliveryNote
     */
    public function validate(string $number, \DateTimeImmutable $issueDate, DeliveryNotePrint $print, PrintedNames $names, \DateTimeImmutable $now, ?Receiver $receiver = null, ReceiverRule $rule = ReceiverRule::Optional, ?Uuid $actorId = null, ?RoundingPoint $vatRoundingPoint = null, ?StoredFile $logo = null, KeptWording $wording = new KeptWording()): void
    {
        if (null !== $logo && !$logo->getCompany()->getId()->equals($this->company->getId())) {
            throw new \LogicException('A delivery note keeps a logo of its own company.');
        }
        $this->assertDraft('is validated', validating: true);
        $refused = ReceiverRule::Off === $rule ? $rule->refusal($receiver) : null;
        if (null !== $refused) {
            throw new InvalidDeliveryNote('receivedBy', $refused->message, $refused->reason, $refused->params);
        }
        if ($this->lines->isEmpty()) {
            throw new InvalidDeliveryNote('lines', 'A delivery note is validated with at least one line.', 'lines_required');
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
        if ($this->deliveryAddress->isEmpty()) {
            $profile = $this->customer->getProfile();
            $address = null === $profile->shippingAddress || $profile->shippingAddress->isEmpty() ? $profile->billingAddress : $profile->shippingAddress;
            $this->deliveryAddress = new PostalAddress(...$address->parts());
        }
        $this->customerSnapshot = CustomerSnapshot::of($this->customer)->toArray();
        $this->sellerSnapshot = SellerSnapshot::of($this->company, $this->establishment)->toArray();
        $this->printSettings = [...$print->toArray(), KeptLogo::KEPT => true, KeptWording::KEPT => $wording->labels, PrintedDelivery::EXPECTED => $this->getHeader()->deliveryDate?->format('Y-m-d')];
        $this->logoFile = $logo;
        $this->printedNames = $names->toArray();
        if (null !== $receiver || ReceiverRule::Off === $rule) {
            $this->receive($receiver);
        }
        $this->printedReceiverName = $this->receivedByName;
        $this->vatRoundingPoint = $vatRoundingPoint;
        $this->status = DeliveryNoteStatus::Validated;
        $this->number = $number;
        $this->issueDate = self::day($issueDate);
        $this->updatedAt = $now;
        $this->events[] = new DeliveryNoteValidated(
            $this->id,
            $this->company->getId(),
            $this->establishment->getId(),
            $number,
            $this->issueDate,
            $this->deliveredQuantities(),
            $actorId,
        );
    }

    /**
     * @return list<DeliveredQuantity> what each line takes out of stock, in order: what `DeliveryNoteValidated` carries.
     *                                 A line handing over an issued invoice's goods takes nothing: the invoice took them.
     */
    public function deliveredQuantities(): array
    {
        return array_values(\array_map(
            static fn (DeliveryNoteLine $line): DeliveredQuantity => new DeliveredQuantity($line->getProduct()?->getId(), $line->getQuantity(), $line->getUnit()->getId(), $line->getLotCode()),
            array_filter($this->getLines(), static fn (DeliveryNoteLine $line): bool => null === $line->getSourceInvoiceLineId()),
        ));
    }

    /** Whether it hands over an issued invoice's goods, which that invoice billed: such a note is never invoiced. */
    public function deliversInvoice(): bool
    {
        return array_any($this->getLines(), static fn (DeliveryNoteLine $line): bool => null !== $line->getSourceInvoiceLineId());
    }

    /**
     * A validated note's goods reached the customer at a moment from its issue day, the company's, to now; a note invoiced
     * before they left records that moment afterwards and stays invoiced, its delivered copy then printable. Stamped now
     * unless told otherwise, and correctable: the deliveries of a round are often recorded together at its end. Who
     * received them is the one given, null for nobody, which the rule may require or refuse; whoever the draft named is
     * the caller's to pass on when the person said nothing of it.
     *
     * @param bool $asIssued whether it is handed over as it is validated, so the print it is issued with says when
     *
     * @throws DeliveryNoteTransitionRefused
     * @throws InvalidDeliveryNote
     */
    public function deliver(\DateTimeImmutable $deliveredAt, \DateTimeImmutable $now, ReceiverRule $rule, ?Receiver $receiver = null, bool $asIssued = false): void
    {
        // A note invoiced before its goods left records their delivery afterwards, and stays invoiced.
        $invoicedFirst = DeliveryNoteStatus::Invoiced === $this->status && !$this->delivered;
        if (DeliveryNoteStatus::Validated !== $this->status && !$invoicedFirst) {
            $refused = \sprintf('The delivery note %s is %s: only a validated note, or one invoiced before its delivery, is delivered.', $this->reference(), $this->status->value);
            throw match (true) {
                null === $this->number => new DeliveryNoteTransitionRefused($refused, DeliveryNoteStatus::Cancelled === $this->status ? 'note_draft_cancelled' : 'note_draft_not_validated'),
                $this->delivered => new DeliveryNoteTransitionRefused($refused, 'note_delivered_already', ['reference' => $this->number]),
                default => new DeliveryNoteTransitionRefused($refused, 'note_not_validated', ['reference' => $this->number]),
            };
        }
        $issued = $this->issueDate ?? throw new \LogicException('A validated delivery note has an issue day.');
        if ($this->localDay($deliveredAt) < $issued) {
            throw new InvalidDeliveryNote('deliveredAt', \sprintf('Goods are delivered on or after the issue day, %s.', $issued->format('Y-m-d')), 'on_or_after', ['day' => $issued->format('Y-m-d')]);
        }
        if ($deliveredAt > $now) {
            throw new InvalidDeliveryNote('deliveredAt', 'A delivery is confirmed once it happened, now at the latest.', 'after_today');
        }
        $refused = $rule->refusal($receiver);
        if (null !== $refused) {
            throw new InvalidDeliveryNote('receivedBy', $refused->message, $refused->reason, $refused->params);
        }
        $this->receive($receiver);

        $this->deliveryDate = $deliveredAt->setTimezone(new \DateTimeZone('UTC'));
        $this->delivered = true;
        if ($asIssued && null !== $this->printSettings) {
            $this->printSettings = array_diff_key($this->printSettings, [PrintedDelivery::EXPECTED => true]);
        }
        if (!$invoicedFirst) {
            $this->status = DeliveryNoteStatus::Delivered;
        }
        $this->updatedAt = $now;
    }

    /**
     * Who received a numbered note's goods, put right: a name misspelt, the wrong contact, or someone recorded by mistake.
     * The PDF the note was issued with stays as it was; the note's page and its delivered copy say the corrected name.
     * The receiver it replaced is kept beside it, with when and by whom.
     *
     * @return bool whether it changed
     *
     * @throws DeliveryNoteTransitionRefused
     */
    public function correctReceiver(?Receiver $receiver, \DateTimeImmutable $now, ?Uuid $by): bool
    {
        if (DeliveryNoteStatus::Draft === $this->status || DeliveryNoteStatus::Cancelled === $this->status) {
            throw new DeliveryNoteTransitionRefused(\sprintf('The delivery note %s is %s: a draft names its receiver as it is revised, and a cancelled note delivers nothing.', $this->reference(), $this->status->value), 'receiver_named_as_drafted');
        }
        if (null === $receiver ? null === $this->receivedByName : $receiver->equals($this->receiver())) {
            return false;
        }
        $this->receiverCorrections[] = ReceiverCorrection::entry($this->receiver(), $now, $by);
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
     * A validated or delivered note an invoice was issued for. It is then never cancelled nor invoiced again, unless that
     * invoice is credited whole (`leftToInvoiceAgain`); one invoiced before its goods left still records their delivery, and stays invoiced.
     *
     * @throws DeliveryNoteTransitionRefused
     */
    public function markInvoiced(Uuid $invoiceId, \DateTimeImmutable $now): void
    {
        if (DeliveryNoteStatus::Validated !== $this->status && DeliveryNoteStatus::Delivered !== $this->status) {
            $refused = \sprintf('The delivery note %s is %s: only a validated or delivered note is invoiced.', $this->reference(), $this->status->value);
            throw null === $this->number ? new DeliveryNoteTransitionRefused($refused, DeliveryNoteStatus::Cancelled === $this->status ? 'note_draft_cancelled' : 'note_draft_not_invoiceable') : new DeliveryNoteTransitionRefused($refused, 'note_not_invoiceable', ['reference' => $this->number]);
        }

        $this->status = DeliveryNoteStatus::Invoiced;
        $this->invoicedByInvoiceId = $invoiceId;
        $this->updatedAt = $now;
    }

    /**
     * The invoice it was on was credited whole and leaves some of it to invoice: the note reads as it did before it was
     * invoiced, delivered or not.
     *
     * @throws \LogicException when it is not invoiced
     */
    public function leftToInvoiceAgain(\DateTimeImmutable $now): void
    {
        if (DeliveryNoteStatus::Invoiced !== $this->status) {
            throw new \LogicException(\sprintf('The delivery note %s is %s: only an invoiced one is left to invoice again.', $this->reference(), $this->status->value));
        }

        $this->status = $this->delivered ? DeliveryNoteStatus::Delivered : DeliveryNoteStatus::Validated;
        $this->invoicedByInvoiceId = null;
        $this->updatedAt = $now;
    }

    /**
     * A draft or a validated note that will not be delivered, or one said delivered by mistake: a press on the wrong
     * draft validates and delivers at once, and an invoice for goods never sold is no way back. A numbered note keeps its
     * number, which is never given again, and records `delivery_note.cancelled`, which brings its goods back. Each keeps
     * where its VAT was rounded, so it goes on reading what it came to.
     *
     * @throws DeliveryNoteTransitionRefused
     */
    public function cancel(\DateTimeImmutable $now, ?Uuid $actorId = null, ?RoundingPoint $vatRoundingPoint = null): void
    {
        $was = $this->status;
        if (!\in_array($was, [DeliveryNoteStatus::Draft, DeliveryNoteStatus::Validated, DeliveryNoteStatus::Delivered], true)) {
            $refused = \sprintf('The delivery note %s is %s: only a note no invoice carries is cancelled.', $this->reference(), $was->value);
            throw match (true) {
                null === $this->number => new DeliveryNoteTransitionRefused($refused, 'note_draft_cancelled'),
                DeliveryNoteStatus::Cancelled === $was => new DeliveryNoteTransitionRefused($refused, 'note_cancelled_already', ['reference' => $this->number]),
                default => new DeliveryNoteTransitionRefused($refused, 'note_not_cancellable', ['reference' => $this->number]),
            };
        }

        $this->vatRoundingPoint ??= $vatRoundingPoint;
        $this->status = DeliveryNoteStatus::Cancelled;
        $this->updatedAt = $now;
        if (DeliveryNoteStatus::Draft !== $was) {
            $this->events[] = new DeliveryNoteCancelled($this->id, $this->company->getId(), $this->establishment->getId(), $this->number ?? throw new \LogicException('A numbered delivery note has a number.'), $actorId);
        }
    }

    /**
     * Keeps what each line gives of its quote's or its invoice's line's discount, as the note says it when it is validated or cancelled:
     * from then on nothing beside it, another note, a draft put back or the quote erased, changes what it reads. What a
     * line already keeps stays.
     *
     * @param array<string, array{?string, ?string}> $discounts the rate or the amount by line id; a line absent gives none
     */
    public function keepDiscounts(array $discounts): void
    {
        foreach ($this->getLines() as $line) {
            $line->keepDiscount(...$discounts[$line->getId()->toRfc4122()] ?? [null, null]);
        }
    }

    /** Keeps the PDF a numbered note was issued with; a note keeps one, and never replaces it. */
    public function attachPdf(StoredFile $file): void
    {
        if (null === $this->number) {
            throw new \LogicException('Only a numbered delivery note keeps the PDF it was issued with.');
        }
        if (null !== $this->pdfFile) {
            throw new \LogicException(\sprintf('The delivery note %s already keeps the PDF it was issued with.', $this->number));
        }
        if (!$file->getCompany()->getId()->equals($this->company->getId())) {
            throw new \LogicException('A delivery note keeps a file of its own company.');
        }
        $this->pdfFile = $file;
    }

    public function getPdfFile(): ?StoredFile
    {
        return $this->pdfFile;
    }

    /** @return list<DomainEvent> what happened since the last call, each once */
    public function releaseEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    /** What its customer was called the day the note was validated; null while it is a draft or was cancelled as one. */
    public function getCustomerSnapshot(): ?CustomerSnapshot
    {
        return null === $this->customerSnapshot ? null : CustomerSnapshot::fromArray($this->customerSnapshot);
    }

    /** Who received, as the issued print names them; null for a draft, or when nobody was named at validation. */
    public function getPrintedReceiverName(): ?string
    {
        return $this->printedReceiverName;
    }

    /**
     * The names its units and the company's taxes had in its language the day it was validated; null while it is a draft,
     * or for one validated before they were kept, which prints them as they are.
     */
    public function getPrintedNames(): ?PrintedNames
    {
        return null === $this->printedNames ? null : PrintedNames::fromArray($this->printedNames);
    }

    /** How the note printed the day it was validated; null while it is a draft, or for a note validated before this was kept. */
    public function getPrintSettings(): ?DeliveryNotePrint
    {
        if (null === $this->printSettings) {
            return null;
        }
        $print = DeliveryNotePrint::fromArray($this->printSettings);

        if (true === ($this->printSettings[KeptLogo::KEPT] ?? null)) {
            $print = $print->withLogo(new KeptLogo($this->logoFile?->getId()));
        }
        $wording = KeptWording::fromStored($this->printSettings[KeptWording::KEPT] ?? null);

        return null === $wording ? $print : $print->withWording($wording);
    }

    /** The seller as the document printed it the day the note was validated; null while it is a draft or was cancelled as one. */
    public function getSellerSnapshot(): ?SellerSnapshot
    {
        return null === $this->sellerSnapshot ? null : SellerSnapshot::fromArray($this->sellerSnapshot);
    }

    /** When the goods arrived; null until they were, an invoiced note included. */
    public function getDeliveredAt(): ?\DateTimeImmutable
    {
        return $this->delivered ? $this->deliveryDate : null;
    }

    /** What the note says of its delivery today. */
    public function getDelivery(): PrintedDelivery
    {
        return new PrintedDelivery($this->getDeliveredAt(), $this->getHeader()->deliveryDate);
    }

    /**
     * What its issued print says of its delivery: what validation knew, however late that print is rendered. A note
     * handed over as it was validated, or validated before this was kept, says what it says today.
     */
    public function getDeliveryAsIssued(): PrintedDelivery
    {
        if (!\array_key_exists(PrintedDelivery::EXPECTED, $this->printSettings ?? [])) {
            return $this->getDelivery();
        }
        $expected = $this->printSettings[PrintedDelivery::EXPECTED];

        return new PrintedDelivery(null, \is_string($expected) ? new \DateTimeImmutable($expected, new \DateTimeZone('UTC')) : null);
    }

    /** The header as a form holds it: the delivery as the company's day. */
    public function getHeader(): DeliveryNoteHeader
    {
        return new DeliveryNoteHeader(null === $this->deliveryDate ? null : $this->localDay($this->deliveryDate), $this->deliveryAddress, $this->customerReference, $this->remarksPrinted, $this->notesInternal, $this->receiver());
    }

    /** @return list<DeliveryNoteLine> in order */
    public function getLines(): array
    {
        return array_values($this->lines->toArray());
    }

    private function apply(DeliveryNoteHeader $header): void
    {
        // A day a draft expects is the company's midnight, so it reads back as the same day wherever it is read.
        $this->deliveryDate = null === $header->deliveryDate ? null : new \DateTimeImmutable($header->deliveryDate->format('Y-m-d'), $this->zone())->setTimezone(new \DateTimeZone('UTC'));
        $this->deliveryAddress = $header->deliveryAddress;
        $this->customerReference = $header->customerReference;
        $this->remarksPrinted = $header->remarksPrinted;
        $this->notesInternal = $header->notesInternal;
        $this->receive($header->receivedBy);
    }

    private function receiver(): ?Receiver
    {
        return null === $this->receivedByName ? null : Receiver::named($this->receivedByName, $this->receivedByContactId);
    }

    private function receive(?Receiver $receiver): void
    {
        $this->receivedByName = $receiver?->name;
        $this->receivedByContactId = $receiver?->contactId;
    }

    /** @param list<DeliveryNoteLineDetails> $lines */
    private function writeLines(array $lines): void
    {
        $this->lines->clear();
        foreach ($lines as $index => $details) {
            $this->lines->add(new DeliveryNoteLine($this, $index + 1, $details));
        }
    }

    /**
     * A numbered note is named by its number; an abandoned draft never had one, and is said as abandoned whatever was asked.
     *
     * @param bool $validating whether the note is being validated, which a screen says as validated already rather than as changed
     */
    public function assertDraft(string $what, bool $validating = false): void
    {
        if (DeliveryNoteStatus::Draft !== $this->status) {
            $refused = \sprintf('The delivery note %s is %s: only a draft %s.', $this->reference(), $this->status->value, $what);
            throw match (true) {
                null === $this->number => new DeliveryNoteNotDraft($refused, 'note_draft_cancelled'),
                $validating => new DeliveryNoteNotDraft($refused, 'note_validated_already', ['reference' => $this->number]),
                default => new DeliveryNoteNotDraft($refused, 'note_no_longer_draft', ['reference' => $this->number]),
            };
        }
    }

    private function reference(): string
    {
        return $this->number ?? $this->id->toRfc4122();
    }

    /** A moment's day where the company is, as the days here are held: midnight in UTC. */
    private function localDay(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return self::day($moment->setTimezone($this->zone()));
    }

    private function zone(): \DateTimeZone
    {
        return new \DateTimeZone($this->company->getTimezone());
    }

    private static function day(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment->format('Y-m-d'), new \DateTimeZone('UTC'));
    }

    private function establishmentOfThisCompany(Establishment $establishment): Establishment
    {
        if (!$establishment->getCompany()->getId()->equals($this->company->getId())) {
            throw new InvalidDeliveryNote('establishmentId', 'A delivery note leaves an establishment of its own company.', 'unknown_choice');
        }

        return $establishment;
    }

    private function customerOfThisCompany(Customer $customer): Customer
    {
        if (!$customer->getCompany()->getId()->equals($this->company->getId())) {
            throw new InvalidDeliveryNote('customerId', 'A delivery note goes to a customer of its own company.', 'unknown_choice');
        }

        return $customer;
    }

    /**
     * @param list<DeliveryNoteLineDetails> $lines
     *
     * @return list<DeliveryNoteLineDetails>
     */
    private function linesOfThisCompany(array $lines): array
    {
        $companyId = $this->company->getId();
        // A serial is one piece: named on two lines it would be handed over twice, and found missing only once the stock is moved.
        $serials = [];
        foreach ($lines as $index => $line) {
            if (null !== $line->product && null !== $line->lotCode && ProductTracking::Serial === $line->product->getTracking()) {
                $serial = $line->product->getId()->toRfc4122().' '.$line->lotCode;
                if (isset($serials[$serial])) {
                    throw new InvalidDeliveryNote("lines[$index].lotCode", \sprintf('The serial number %s is already on a line of this note: a serial is one piece.', $line->lotCode), 'serial_named_once', ['serial' => $line->lotCode]);
                }
                $serials[$serial] = true;
            }
            if (null !== $line->product && !$line->product->getCompany()->getId()->equals($companyId)) {
                throw new InvalidDeliveryNote("lines[$index].productId", 'A line delivers a product of its own company.', 'unknown_choice');
            }
            if (!$line->unit->getCompany()->getId()->equals($companyId)) {
                throw new InvalidDeliveryNote("lines[$index].unitId", 'A line counts in a unit of its own company.', 'unknown_choice');
            }
            foreach ($line->taxes as $tax) {
                if (!$tax->getCompany()->getId()->equals($companyId)) {
                    throw new InvalidDeliveryNote("lines[$index].taxComponentIds", 'A line carries taxes of its own company.', 'unknown_tax');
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

    public function getStatus(): DeliveryNoteStatus
    {
        return $this->status;
    }

    /** The issued invoice the note is on; null until one is. */
    public function getInvoicedByInvoiceId(): ?Uuid
    {
        return $this->invoicedByInvoiceId;
    }

    public function getNumber(): ?string
    {
        return $this->number;
    }

    public function getIssueDate(): ?\DateTimeImmutable
    {
        return $this->issueDate;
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

    /** Where its VAT was rounded when it was validated; null on a draft and on one validated before documents kept it. */
    public function getVatRoundingPoint(): ?RoundingPoint
    {
        return $this->vatRoundingPoint;
    }
}
