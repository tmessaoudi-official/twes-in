<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Inventory\Application;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Module\Inventory\Application\Watch\TellStockKeepers;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\ValueObject\Permission;
use App\Tests\Support\InMemoryEffects;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\InMemoryNotifications;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class TellStockKeepersTest extends TestCase
{
    public function testOnlyTheMembersWhoKeepTheCompanysStockAreTold(): void
    {
        $memberships = new InMemoryMemberships();
        $notifications = new InMemoryNotifications();
        $acme = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $owner = $this->member($memberships, 'owner@acme.test', $acme, [Permission::WILDCARD]);
        $keeper = $this->member($memberships, 'keeper@acme.test', $acme, ['stock.read', 'stock.write']);
        $this->member($memberships, 'reader@acme.test', $acme, ['stock.read', 'delivery_note.validate']);
        $this->member($memberships, 'keeper@globex.test', $globex, ['stock.write']);
        $tell = new TellStockKeepers($memberships, $notifications, new InMemoryEffects(), $notifications);
        $noteId = Uuid::v7();

        $tell->deliveryNoteLeftLinesOut($acme->getId(), $noteId, 'BL-2026-00007');
        $tell->deliveryNoteMovedNoStock($acme->getId(), $noteId, 'BL-2026-00008');

        self::assertSame([
            ['user:'.$owner->toRfc4122(), TellStockKeepers::LINES_LEFT_OUT, 'BL-2026-00007'],
            ['user:'.$keeper->toRfc4122(), TellStockKeepers::LINES_LEFT_OUT, 'BL-2026-00007'],
            ['user:'.$owner->toRfc4122(), TellStockKeepers::MOVED_NO_STOCK, 'BL-2026-00008'],
            ['user:'.$keeper->toRfc4122(), TellStockKeepers::MOVED_NO_STOCK, 'BL-2026-00008'],
        ], \array_map(static fn ($n) => [$n->channel, $n->type, $n->payload['number']], $notifications->published));
        self::assertSame(['delivery_note_id' => $noteId->toRfc4122(), 'number' => 'BL-2026-00008', 'company' => 'Acme'], $notifications->published[3]->payload);
    }

    /**
     * A move the worker ran has no request to answer: whoever acted hears it in their notifications, once. A keeper is
     * told with the keepers already; anyone else who acted is told on their own, and a stranger to the company never.
     */
    public function testWhoeverActedWithoutKeepingTheStockIsToldOnceInTheirNotifications(): void
    {
        $memberships = new InMemoryMemberships();
        $notifications = new InMemoryNotifications();
        $acme = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $keeper = $this->member($memberships, 'keeper@acme.test', $acme, ['stock.write']);
        $clerk = $this->member($memberships, 'clerk@acme.test', $acme, ['invoice.issue', 'delivery_note.validate']);
        $stranger = $this->member($memberships, 'clerk@globex.test', $globex, ['invoice.issue']);
        $effects = new InMemoryEffects();
        $tell = new TellStockKeepers($memberships, $notifications, $effects, $notifications);
        $invoiceId = Uuid::v7();
        $noteId = Uuid::v7();

        $tell->invoiceMovedNoStock($acme->getId(), $invoiceId, 'FAC-2026-00003', $clerk);
        $tell->deliveryNoteLeftLinesOut($acme->getId(), $noteId, 'BL-2026-00009', $keeper);
        $tell->creditLinesNotReturned($acme->getId(), $invoiceId, 'AV-2026-00001', $stranger);

        self::assertSame([
            ['user:'.$keeper->toRfc4122(), TellStockKeepers::INVOICE_MOVED_NO_STOCK, 'FAC-2026-00003'],
            ['user:'.$clerk->toRfc4122(), TellStockKeepers::DOCUMENT_MOVED_NO_STOCK, 'FAC-2026-00003'],
            ['user:'.$keeper->toRfc4122(), TellStockKeepers::LINES_LEFT_OUT, 'BL-2026-00009'],
            ['user:'.$keeper->toRfc4122(), TellStockKeepers::CREDIT_LINES_NOT_RETURNED, 'AV-2026-00001'],
        ], \array_map(static fn ($n) => [$n->channel, $n->type, $n->payload['number']], $notifications->published));
        self::assertSame(['document' => 'invoice', 'document_id' => $invoiceId->toRfc4122(), 'number' => 'FAC-2026-00003', 'company' => 'Acme'], $notifications->published[1]->payload);
        self::assertSame($acme->getId()->toRfc4122(), $notifications->published[1]->companyId);
        self::assertCount(3, $effects->told(), 'said in the answer too, where a request is there to answer it');
    }

    /** Goods come back after all: said to those who were told they had not, and to nobody else, once each. */
    public function testWhoeverWasToldTheGoodsHadNotComeBackIsToldOnceThatTheyDid(): void
    {
        $memberships = new InMemoryMemberships();
        $notifications = new InMemoryNotifications();
        $acme = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $keeper = $this->member($memberships, 'keeper@acme.test', $acme, ['stock.write']);
        $clerk = $this->member($memberships, 'clerk@acme.test', $acme, ['invoice.issue']);
        $tell = new TellStockKeepers($memberships, $notifications, new InMemoryEffects(), $notifications);
        $creditNote = Uuid::v7();

        $tell->creditLinesReturned($acme->getId(), $creditNote, 'AV-2026-00001');
        self::assertSame([], $notifications->published, 'nobody was told anything to correct');

        $tell->creditLinesNotReturned($acme->getId(), $creditNote, 'AV-2026-00001', $clerk);
        $this->member($memberships, 'newcomer@acme.test', $acme, ['stock.write']);
        $tell->creditLinesReturned($acme->getId(), $creditNote, 'AV-2026-00001');
        $tell->creditLinesReturned($acme->getId(), $creditNote, 'AV-2026-00001');

        self::assertSame([
            ['user:'.$keeper->toRfc4122(), TellStockKeepers::CREDIT_LINES_NOT_RETURNED],
            ['user:'.$clerk->toRfc4122(), TellStockKeepers::DOCUMENT_LINES_LEFT_OUT],
            ['user:'.$keeper->toRfc4122(), TellStockKeepers::CREDIT_LINES_RETURNED],
            ['user:'.$clerk->toRfc4122(), TellStockKeepers::DOCUMENT_LINES_RETURNED],
        ], \array_map(static fn ($n) => [$n->channel, $n->type], $notifications->published));
        self::assertSame([
            ['invoice_id' => $creditNote->toRfc4122(), 'number' => 'AV-2026-00001', 'company' => 'Acme'],
            ['document' => 'credit_note', 'document_id' => $creditNote->toRfc4122(), 'number' => 'AV-2026-00001', 'company' => 'Acme'],
        ], \array_map(static fn ($n) => $n->payload, \array_slice($notifications->published, 2)));
    }

    /** @param list<string> $permissions */
    private function member(InMemoryMemberships $memberships, string $email, Company $company, array $permissions): Uuid
    {
        $user = new User(Email::fromString($email), 'Someone', 'fr', new \DateTimeImmutable());
        $memberships->save(new Membership($user, $company, new Role(Role::MEMBER, $permissions, $company, new \DateTimeImmutable()), new \DateTimeImmutable()));

        return $user->getId();
    }
}
