<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Domain\Model;

use App\Licensing\Domain\Exception\InvalidPayment;
use App\Licensing\Domain\ValueObject\DeclarationStatus;
use App\Licensing\Domain\ValueObject\DeclaredPayment;
use App\Licensing\Domain\ValueObject\PaymentMethod;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A payment a company says it made, waiting for an operator's decision (docs/SPEC.md § 7, 2026-09-17). Many are paid in
 * cash, so nothing here takes money: the company declares, the operator confirms or rejects, and only a confirmation
 * carries the subscription's covered time forward. While it waits, its company may withdraw it, typed wrong, to declare
 * the right one. Every declaration is kept, decided, withdrawn or waiting, as the ledger of what was said and answered.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment_declaration')]
#[ORM\Index(name: 'idx_payment_declaration_company', columns: ['company_id', 'declared_at'])]
#[ORM\Index(name: 'idx_payment_declaration_status', columns: ['status', 'declared_at'])]
// One declaration waits per company, held by the database and not only by the use case: two requests at once cannot
// both find none open. Partial, so the decided ones — the ledger — are free to repeat. The predicate is written the
// way PostgreSQL stores it, since that is what the schema comparison reads back (SchemaInSyncTest).
#[ORM\UniqueConstraint(name: 'uniq_payment_declaration_open', columns: ['company_id'], options: ['where' => "((status)::text = 'declared'::text)"])]
class PaymentDeclaration implements CompanyOwned
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column(type: Types::DECIMAL, precision: 13, scale: 3)]
    private string $amount;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(length: 16)]
    private string $method;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $paidOn;

    #[ORM\Column(length: DeclaredPayment::REFERENCE_MAX, nullable: true)]
    private ?string $reference;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note;

    #[ORM\Column(length: 16)]
    private string $status;

    #[ORM\Column(type: 'uuid')]
    private Uuid $declaredBy;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $declaredAt;

    /**
     * Where the hold it gives starts when it takes the place of one withdrawn: with that one, so withdrawing and
     * declaring again never keeps a company open longer than one declaration would. Null, it starts with this one.
     */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $holdSince;

    /** The operator who answered it, or the member who withdrew it. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $decidedBy = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $decisionNote = null;

    /** How many billing periods a confirmation covered; none while it waits, once rejected, or when nobody kept it. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $periodsCovered = null;

    /** @param \DateTimeImmutable|null $holdSince where its hold starts when it takes the place of one withdrawn */
    public function __construct(Company $company, DeclaredPayment $payment, Uuid $declaredBy, \DateTimeImmutable $now, ?\DateTimeImmutable $holdSince = null)
    {
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->amount = $payment->amount;
        $this->currency = $payment->currency;
        $this->method = $payment->method->value;
        $this->paidOn = $payment->paidOn;
        $this->reference = self::trimmed($payment->reference);
        $this->note = self::trimmed($payment->note);
        $this->status = DeclarationStatus::Declared->value;
        $this->declaredBy = $declaredBy;
        $this->declaredAt = $now;
        $this->holdSince = $holdSince;
    }

    /**
     * @param int $periods the billing periods the operator takes it for
     *
     * @throws InvalidPayment when it was already decided or withdrawn: a decision is made once
     */
    public function confirm(Uuid $operatorId, \DateTimeImmutable $now, ?string $note, int $periods): void
    {
        $this->decide(DeclarationStatus::Confirmed, $operatorId, $now, $note);
        $this->periodsCovered = $periods;
    }

    /** @throws InvalidPayment when it was already decided or withdrawn */
    public function reject(Uuid $operatorId, \DateTimeImmutable $now, ?string $note): void
    {
        $this->decide(DeclarationStatus::Rejected, $operatorId, $now, $note);
    }

    /**
     * Taken back by its company before any answer.
     *
     * @throws InvalidPayment when it was already decided or withdrawn
     */
    public function withdraw(Uuid $memberId, \DateTimeImmutable $now): void
    {
        $this->decide(DeclarationStatus::Withdrawn, $memberId, $now, null);
    }

    /**
     * Where the hold of the declaration that follows this one starts: with this one's when it was withdrawn since the
     * time paid for ended, else null, that declaration's own moment. An operator's answer starts afresh, and so does a
     * lapse this one came before.
     */
    public function holdHandedOn(\DateTimeImmutable $coveredUntil): ?\DateTimeImmutable
    {
        return DeclarationStatus::Withdrawn === $this->getStatus() && $this->getHeldSince() > $coveredUntil ? $this->getHeldSince() : null;
    }

    public function isOpen(): bool
    {
        return DeclarationStatus::Declared === $this->getStatus();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getAmount(): string
    {
        return $this->amount;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getMethod(): PaymentMethod
    {
        return PaymentMethod::from($this->method);
    }

    public function getPaidOn(): \DateTimeImmutable
    {
        return $this->paidOn;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getStatus(): DeclarationStatus
    {
        return DeclarationStatus::from($this->status);
    }

    public function getDeclaredBy(): Uuid
    {
        return $this->declaredBy;
    }

    public function getDeclaredAt(): \DateTimeImmutable
    {
        return $this->declaredAt;
    }

    /** The moment the hold it gives its company starts. */
    public function getHeldSince(): \DateTimeImmutable
    {
        return $this->holdSince ?? $this->declaredAt;
    }

    public function getDecidedBy(): ?Uuid
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function getDecisionNote(): ?string
    {
        return $this->decisionNote;
    }

    public function getPeriodsCovered(): ?int
    {
        return $this->periodsCovered;
    }

    private function decide(DeclarationStatus $status, Uuid $accountId, \DateTimeImmutable $now, ?string $note): void
    {
        if (!$this->isOpen()) {
            throw new InvalidPayment('', 'This payment was already decided or withdrawn.', InvalidPayment::ALREADY_DECIDED);
        }
        $note = self::trimmed($note);
        if (null !== $note && mb_strlen($note) > DeclaredPayment::NOTE_MAX) {
            throw new InvalidPayment('decisionNote', \sprintf('At most %d characters.', DeclaredPayment::NOTE_MAX), 'invalid_text', ['max' => DeclaredPayment::NOTE_MAX]);
        }
        $this->status = $status->value;
        $this->decidedBy = $accountId;
        $this->decidedAt = $now;
        $this->decisionNote = $note;
    }

    private static function trimmed(?string $value): ?string
    {
        $trimmed = TypedText::trimmed($value ?? '');

        return '' === $trimmed ? null : $trimmed;
    }
}
