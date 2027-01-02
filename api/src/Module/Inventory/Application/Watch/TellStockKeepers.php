<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Watch;

use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Telling\NotificationsTold;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Tells the people who keep a company's stock (its members whose role grants `stock.write`) what a delivery note did not
 * move: the note is already committed, so a log line alone would reach nobody. Each is
 * told on their own channel, so a member who cannot act on it never sees it. What a document did not move is said to
 * whoever issued, validated or cancelled it too: in their request's answer where it was found inside that request, and
 * otherwise, the move having run in the worker once the document was stored (the outbox), in their notifications, once,
 * unless they keep the stock and were told with the keepers already.
 */
final readonly class TellStockKeepers
{
    public const string PERMISSION = 'stock.write';
    /** Some lines of a validated note moved no stock: another unit than the product's, or no quantity. */
    public const string LINES_LEFT_OUT = 'stock.delivery_note_lines_left_out';
    /** Moving a note's stock failed and nothing moved; « À surveiller » leads to the note, whose page moves it again. */
    public const string MOVED_NO_STOCK = 'stock.delivery_note_moved_no_stock';

    /** Some lines of an issued invoice moved no stock, for the reasons a delivery note's lines may not. */
    public const string INVOICE_LINES_LEFT_OUT = 'stock.invoice_lines_left_out';
    /** Moving an invoice's stock failed and nothing moved; moved again from its page, as a note's. */
    public const string INVOICE_MOVED_NO_STOCK = 'stock.invoice_moved_no_stock';
    /** A credit note's returned lines brought back nothing, or less than they said. */
    public const string CREDIT_LINES_NOT_RETURNED = 'stock.credit_lines_not_returned';
    /** They all came back since, the sale they were returned from having been moved after: told to those told otherwise. */
    public const string CREDIT_LINES_RETURNED = 'stock.credit_lines_returned';
    /** Returning a credit note's goods failed and nothing came back. */
    public const string CREDIT_MOVED_NO_STOCK = 'stock.credit_moved_no_stock';

    /** A count found a different quantity from the one expected: told to the other keepers, the counter knowing. */
    public const string COUNT_DIFFERENCE = 'stock.count_difference';
    /** A product's stock fell to its reorder point in an establishment. */
    public const string LOW = 'stock.low';
    /** A file's counts found differences: told once for the file, the person who imported it knowing. */
    public const string IMPORTED = 'stock.imported';

    /** A document's stock did not all move (`outcome` left_out) or did not move at all (failed), said to whoever acted. */
    public const string DOCUMENT_NOT_MOVED = 'stock.document_not_moved';
    /** The same, told to whoever acted when no request answers it and they do not keep the stock: some lines moved none. */
    public const string DOCUMENT_LINES_LEFT_OUT = 'stock.document_lines_left_out';
    /** A credit note's goods all came back since: told to whoever acted, told otherwise before. */
    public const string DOCUMENT_LINES_RETURNED = 'stock.document_lines_returned';
    /** The same: nothing moved. */
    public const string DOCUMENT_MOVED_NO_STOCK = 'stock.document_moved_no_stock';

    public function __construct(private MembershipRepository $memberships, private Notifications $notifications, private Effects $effects, private NotificationsTold $told)
    {
    }

    /** @param array<string, scalar|null> $payload what the notification says, without the company */
    public function countDifference(Uuid $companyId, ?Uuid $counter, array $payload): void
    {
        $this->tellAll($companyId, self::COUNT_DIFFERENCE, $payload, $counter);
    }

    /** @param array<string, scalar|null> $payload what the notification says, without the company */
    public function imported(Uuid $companyId, ?Uuid $importer, array $payload): void
    {
        $this->tellAll($companyId, self::IMPORTED, $payload, $importer);
    }

    /** @param array<string, scalar|null> $payload what the notification says, without the company */
    public function low(Uuid $companyId, array $payload): void
    {
        $this->tellAll($companyId, self::LOW, $payload, null);
    }

    public function deliveryNoteLeftLinesOut(Uuid $companyId, Uuid $deliveryNoteId, string $number, ?Uuid $actor = null): void
    {
        $this->tell($companyId, self::LINES_LEFT_OUT, $deliveryNoteId, $number);
        $this->notMoved($companyId, $deliveryNoteId, 'delivery_note', 'left_out', $number, $actor);
    }

    public function deliveryNoteMovedNoStock(Uuid $companyId, Uuid $deliveryNoteId, string $number, ?Uuid $actor = null): void
    {
        $this->tell($companyId, self::MOVED_NO_STOCK, $deliveryNoteId, $number);
        $this->notMoved($companyId, $deliveryNoteId, 'delivery_note', 'failed', $number, $actor);
    }

    public function invoiceLeftLinesOut(Uuid $companyId, Uuid $invoiceId, string $number, ?Uuid $actor = null): void
    {
        $this->tellAll($companyId, self::INVOICE_LINES_LEFT_OUT, ['invoice_id' => $invoiceId->toRfc4122(), 'number' => $number], null);
        $this->notMoved($companyId, $invoiceId, 'invoice', 'left_out', $number, $actor);
    }

    public function invoiceMovedNoStock(Uuid $companyId, Uuid $invoiceId, string $number, ?Uuid $actor = null): void
    {
        $this->tellAll($companyId, self::INVOICE_MOVED_NO_STOCK, ['invoice_id' => $invoiceId->toRfc4122(), 'number' => $number], null);
        $this->notMoved($companyId, $invoiceId, 'invoice', 'failed', $number, $actor);
    }

    public function creditLinesNotReturned(Uuid $companyId, Uuid $creditNoteId, string $number, ?Uuid $actor = null): void
    {
        $this->tellAll($companyId, self::CREDIT_LINES_NOT_RETURNED, ['invoice_id' => $creditNoteId->toRfc4122(), 'number' => $number], null);
        $this->notMoved($companyId, $creditNoteId, 'credit_note', 'left_out', $number, $actor);
    }

    /** Follows what a credit note's return could not do once its goods all came back: to those told it, still members, once. */
    public function creditLinesReturned(Uuid $companyId, Uuid $creditNoteId, string $number): void
    {
        $id = $creditNoteId->toRfc4122();
        $this->follow($companyId, [self::CREDIT_LINES_NOT_RETURNED, self::CREDIT_MOVED_NO_STOCK], self::CREDIT_LINES_RETURNED, 'invoice_id', ['invoice_id' => $id, 'number' => $number]);
        $this->follow($companyId, [self::DOCUMENT_LINES_LEFT_OUT, self::DOCUMENT_MOVED_NO_STOCK], self::DOCUMENT_LINES_RETURNED, 'document_id', ['document' => 'credit_note', 'document_id' => $id, 'number' => $number]);
    }

    public function creditMovedNoStock(Uuid $companyId, Uuid $creditNoteId, string $number, ?Uuid $actor = null): void
    {
        $this->tellAll($companyId, self::CREDIT_MOVED_NO_STOCK, ['invoice_id' => $creditNoteId->toRfc4122(), 'number' => $number], null);
        $this->notMoved($companyId, $creditNoteId, 'credit_note', 'failed', $number, $actor);
    }

    /** Goods received against an order moved no stock for some of its lines: said in the answer, to whoever has them in hand. */
    public function orderLeftLinesOut(Uuid $orderId, string $number): void
    {
        $this->effects->said(new Effect(self::DOCUMENT_NOT_MOVED, $orderId, ['document' => 'purchase_order', 'outcome' => 'left_out', 'number' => $number]));
    }

    /**
     * @param 'invoice'|'credit_note'|'delivery_note' $document
     * @param 'left_out'|'failed'                     $outcome
     */
    private function notMoved(Uuid $companyId, Uuid $documentId, string $document, string $outcome, string $number, ?Uuid $actor): void
    {
        $this->effects->said(new Effect(self::DOCUMENT_NOT_MOVED, $documentId, ['document' => $document, 'outcome' => $outcome, 'number' => $number]));
        if (null === $actor) {
            return;
        }
        foreach ($this->memberships->ofCompany($companyId) as $membership) {
            if ($membership->getUser()->getId()->equals($actor) && !$membership->getRole()->grants(self::PERMISSION)) {
                $type = 'failed' === $outcome ? self::DOCUMENT_MOVED_NO_STOCK : self::DOCUMENT_LINES_LEFT_OUT;
                $this->notifications->publish(new Notification('user:'.$actor->toRfc4122(), $type, ['document' => $document, 'document_id' => $documentId->toRfc4122(), 'number' => $number, 'company' => self::company($membership)], $companyId->toRfc4122()));
            }
        }
    }

    /**
     * @param list<string>          $said    the kinds of the notices followed
     * @param array<string, string> $payload what the notice following them says, `$field` naming the record they are about
     */
    private function follow(Uuid $companyId, array $said, string $since, string $field, array $payload): void
    {
        $ids = fn (string $type): array => \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $this->told->toldOf($type, $companyId, [$field => $payload[$field]]));
        $waiting = array_diff(array_merge(...\array_map($ids, $said)), $ids($since));
        if ([] === $waiting) {
            return;
        }
        foreach ($this->memberships->ofCompany($companyId) as $membership) {
            $user = $membership->getUser()->getId()->toRfc4122();
            if (\in_array($user, $waiting, true)) {
                $this->notifications->publish(new Notification('user:'.$user, $since, [...$payload, 'company' => self::company($membership)], $companyId->toRfc4122()));
            }
        }
    }

    private function tell(Uuid $companyId, string $type, Uuid $deliveryNoteId, string $number): void
    {
        $this->tellAll($companyId, $type, ['delivery_note_id' => $deliveryNoteId->toRfc4122(), 'number' => $number], null);
    }

    /** @param array<string, scalar|null> $payload */
    private function tellAll(Uuid $companyId, string $type, array $payload, ?Uuid $except): void
    {
        foreach ($this->memberships->ofCompany($companyId) as $membership) {
            $user = $membership->getUser()->getId();
            if ($membership->getRole()->grants(self::PERMISSION) && !$user->equals($except)) {
                $this->notifications->publish(new Notification('user:'.$user->toRfc4122(), $type, [...$payload, 'company' => self::company($membership)], $companyId->toRfc4122()));
            }
        }
    }

    private static function company(Membership $membership): string
    {
        return $membership->getCompany()->getName();
    }
}
