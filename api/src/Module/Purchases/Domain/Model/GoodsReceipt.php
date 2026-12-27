<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Domain\Model;

use App\Module\Purchases\Domain\ValueObject\ReceivedGoods;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\ValueObject\Receiver;
use App\Shared\Domain\ValueObject\ReceiverCorrection;
use App\Tenancy\Domain\Model\Company;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Goods that arrived against an order on one day: the vendor's own number for the delivery when the paper gives one,
 * who of the shop received them, and what came, line by line. What came is never changed: a receipt recorded by mistake is
 * cancelled whole, through the order, which takes its goods off the shelves; it stays, marked, and counts for nothing.
 * Who received is put right in place, through the order, and audited: it moves nothing.
 */
#[ORM\Entity]
#[ORM\Table(name: 'goods_receipt')]
#[ORM\Index(name: 'idx_goods_receipt_order', columns: ['purchase_order_id'])]
#[ORM\Index(name: 'idx_goods_receipt_company', columns: ['company_id'])]
class GoodsReceipt implements CompanyOwned
{
    public const int REFERENCE_MAX = 60;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\ManyToOne(targetEntity: PurchaseOrder::class, inversedBy: 'receipts')]
    #[ORM\JoinColumn(name: 'purchase_order_id', nullable: false, onDelete: 'CASCADE')]
    private PurchaseOrder $order;

    /** The company's day the goods arrived. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $receivedOn;

    #[ORM\Column(length: self::REFERENCE_MAX, nullable: true)]
    private ?string $supplierReference;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $recordedBy;

    /**
     * Who received the goods, as the receipt names them: a name copied as it read then, so renaming the member it came
     * from or their leaving the company never changes what the receipt says; the member's account kept beside it, or
     * none for a name typed. No foreign key: the name, not the account, is who received. A receipt is no issued document,
     * so once that account is deleted its name is forgotten and the account alone stays (`forgetMember`).
     */
    #[ORM\Column(length: Receiver::NAME_MAX, nullable: true)]
    private ?string $receivedByName = null;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $receivedByMemberId = null;

    /**
     * Whom each correction of who received replaced, oldest first, with when and by whose account (ReceiverCorrection):
     * the journal names the field alone.
     *
     * @var list<array{previous: string|null, previousContactId: string|null, correctedAt: string, correctedBy: string|null}>
     */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    private array $receiverCorrections = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** When the receipt was cancelled, recorded by mistake; null while it stands. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $cancelledBy = null;

    /** @var Collection<int, GoodsReceiptLine> */
    #[ORM\OneToMany(targetEntity: GoodsReceiptLine::class, mappedBy: 'receipt', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    private Collection $lines;

    /**
     * @internal a receipt is recorded by PurchaseOrder, which checked every line against what it ordered
     *
     * @param list<array{PurchaseOrderLine, ReceivedGoods}> $lines
     */
    public function __construct(PurchaseOrder $order, \DateTimeImmutable $receivedOn, ?string $supplierReference, array $lines, ?Uuid $recordedBy, \DateTimeImmutable $now, ?Receiver $receiver = null)
    {
        $this->id = Uuid::v7();
        $this->company = $order->getCompany();
        $this->order = $order;
        $this->receivedOn = $receivedOn;
        $this->supplierReference = $supplierReference;
        $this->recordedBy = $recordedBy;
        $this->createdAt = $now;
        $this->name($receiver);
        $this->lines = new ArrayCollection();
        foreach ($lines as $position => [$orderLine, $goods]) {
            $this->lines->add(new GoodsReceiptLine($this, $position, $orderLine, $goods));
        }
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getOrder(): PurchaseOrder
    {
        return $this->order;
    }

    public function getReceivedOn(): \DateTimeImmutable
    {
        return $this->receivedOn;
    }

    public function getSupplierReference(): ?string
    {
        return $this->supplierReference;
    }

    public function getRecordedBy(): ?Uuid
    {
        return $this->recordedBy;
    }

    /** Who received the goods, as the receipt names them; null when nobody was named, or the one named was forgotten. */
    public function receiver(): ?Receiver
    {
        return null === $this->receivedByName ? null : Receiver::named($this->receivedByName, $this->receivedByMemberId);
    }

    /** Whether a member received the goods whose account was deleted since, their name forgotten. */
    public function receivedByDeletedAccount(): bool
    {
        return null === $this->receivedByName && null !== $this->receivedByMemberId;
    }

    /**
     * @internal the order forgets a deleted account's name on every receipt of its own: where it received, the account
     * alone stays; where a correction replaced it, the name the correction kept goes, the account beside it stays
     *
     * @return bool whether a name was forgotten
     */
    public function forgetMember(Uuid $memberId): bool
    {
        $forgotten = false;
        if (null !== $this->receivedByName && null !== $this->receivedByMemberId && $this->receivedByMemberId->equals($memberId)) {
            $this->receivedByName = null;
            $forgotten = true;
        }
        foreach ($this->receiverCorrections as $at => $correction) {
            if (null !== $correction['previous'] && $memberId->toRfc4122() === $correction['previousContactId']) {
                $this->receiverCorrections[$at]['previous'] = null;
                $forgotten = true;
            }
        }

        return $forgotten;
    }

    /**
     * @internal who received is put right by PurchaseOrder, which checks it against the company's rule; the receiver it
     * replaced is kept beside it, with when and by whom
     *
     * @return bool whether it changed
     */
    public function correctReceiver(?Receiver $receiver, \DateTimeImmutable $at, ?Uuid $by): bool
    {
        $previous = $this->receiver();
        if (!$this->name($receiver)) {
            return false;
        }
        $this->receiverCorrections[] = ReceiverCorrection::entry($previous, $at, $by);

        return true;
    }

    /** @return list<array{previous: string|null, previousContactId: string|null, correctedAt: string, correctedBy: string|null}> */
    public function getReceiverCorrections(): array
    {
        return $this->receiverCorrections;
    }

    /**
     * @internal who received is named by PurchaseOrder, which checks it against the company's rule
     *
     * @return bool whether it changed
     */
    public function name(?Receiver $receiver): bool
    {
        if (null === $receiver ? null === $this->receivedByName && null === $this->receivedByMemberId : $receiver->equals($this->receiver())) {
            return false;
        }
        $this->receivedByName = $receiver?->name;
        $this->receivedByMemberId = $receiver?->contactId;

        return true;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @internal a receipt is cancelled by PurchaseOrder, which gives back what it brought */
    public function cancel(\DateTimeImmutable $at, ?Uuid $by): void
    {
        $this->cancelledAt = $at;
        $this->cancelledBy = $by;
    }

    public function getCancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function getCancelledBy(): ?Uuid
    {
        return $this->cancelledBy;
    }

    /** @return list<GoodsReceiptLine> */
    public function getLines(): array
    {
        return array_values($this->lines->toArray());
    }
}
