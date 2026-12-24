<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\Model\User;
use App\Inbox\Domain\Model\InboxItem;
use App\Shared\Application\RealtimePublisher;
use App\Shared\Infrastructure\Realtime\LiveChangesAnswer;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\RecordingRealtimePublisher;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * A change made through the API reaches the company's open screens once its transaction has committed, naming who
 * made it and from which tab (docs/SPEC.md § 7, 2026-09-17); a refused change says nothing.
 */
final class LiveChangesTest extends ApiTestCase
{
    private Company $company;
    private RecordingRealtimePublisher $publisher;
    private string $salesId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        $this->publisher = new RecordingRealtimePublisher();
        static::getContainer()->set(RealtimePublisher::class, $this->publisher);
        $this->company = $this->createCompany('Acme');
        $this->salesId = $this->createUser('sales@twes.local', 'password-1234', $this->company, ['customer.read', 'customer.write'], 'member')->getId()->toRfc4122();
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        // The sign-in is said too, as every action on record is: what each case reads is its own request's.
        $this->publisher->pushed = [];
    }

    /** The switcher of a member working in another of their companies offers this one as closed, then as open again. */
    public function testEachMemberHearsTheClosingAndTheReopeningWhereverTheyWork(): void
    {
        $owner = $this->createUser('owner@twes.local', 'password-1234', $this->company);
        $this->login('owner@twes.local', 'password-1234');
        $this->stepUp('password-1234');

        foreach (['close-down', 'reopen'] as $act) {
            $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/'.$act, []);
            self::assertResponseIsSuccessful();
        }

        foreach ([$this->salesId, $owner->getId()->toRfc4122()] as $member) {
            $said = array_filter($this->publisher->pushed, static fn (array $push): bool => "user:$member" === $push['channel'] && 'company' === ($push['data']['kind'] ?? null));
            self::assertSame(['company.closed_down', 'company.reopened'], array_column(array_column($said, 'data'), 'action'));
        }
    }

    public function testACreatedGroupIsSaidToTheCompanyAfterItsRowIsStored(): void
    {
        $stored = null;
        $this->publisher->onPush = function () use (&$stored): void {
            $stored = $this->em()->getConnection()->fetchOne("SELECT count(*) FROM customer_group WHERE name = 'Grossistes'");
        };

        $this->postJson($this->path(), ['name' => 'Grossistes'], server: ['HTTP_X_TAB' => 'tab-1']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $changes = array_values(array_filter($this->publisher->pushed, static fn (array $push) => 'changed' === ($push['data']['type'] ?? null)));
        self::assertCount(1, $changes);
        self::assertSame('company:'.$this->company->getId()->toRfc4122(), $changes[0]['channel']);
        self::assertSame('customer_group', $changes[0]['data']['kind']);
        self::assertSame($this->json()['id'], $changes[0]['data']['id']);
        self::assertSame('tab-1', $changes[0]['data']['origin']);
        self::assertSame(['id' => $this->salesId, 'name' => 'Sales'], $changes[0]['data']['actor']);
        self::assertSame(1, is_numeric($stored) ? (int) $stored : null, 'the row was stored when the change was said');
    }

    /**
     * The connection says a change to every tab but the one that made it, so the answer names it to that tab, whose
     * other panels (a count, the bell, another list) hear it as they would hear another tab's.
     */
    public function testTheAnswerNamesWhatTheRequestChangedToTheTabThatMadeIt(): void
    {
        $this->postJson($this->path(), ['name' => 'Grossistes'], server: ['HTTP_X_TAB' => 'tab-1']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $header = $this->client->getResponse()->headers->get(LiveChangesAnswer::HEADER);
        self::assertNotNull($header);
        self::assertSame([['kind' => 'customer_group', 'id' => $this->json()['id'], 'action' => 'customer_group.created']], json_decode($header, true));
    }

    public function testARequestNamingNoTabIsAnsweredWithoutTheList(): void
    {
        $this->postJson($this->path(), ['name' => 'Grossistes']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertFalse($this->client->getResponse()->headers->has(LiveChangesAnswer::HEADER));
    }

    public function testARefusedChangeSaysNothing(): void
    {
        $this->postJson($this->path(), ['name' => '  '], server: ['HTTP_X_TAB' => 'tab-1']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([], $this->publisher->pushed);
        self::assertFalse($this->client->getResponse()->headers->has(LiveChangesAnswer::HEADER));
    }

    /** What a person read, or chose not to be rung for, moves the count on their other tabs and devices, and on nobody else's. */
    public function testWhatAPersonReadsInTheirNotificationsIsSaidToTheirOtherTabs(): void
    {
        $sales = $this->em()->find(User::class, Uuid::fromString($this->salesId));
        self::assertNotNull($sales);
        $item = static fn (): InboxItem => new InboxItem($sales, null, 'invitation.received', [], self::heldNow());
        $items = [$item(), $item(), $item()];
        foreach ($items as $each) {
            $this->em()->persist($each);
        }
        $this->em()->flush();
        $first = $items[0]->getId()->toRfc4122();

        foreach ([
            'one read' => [['POST', "/api/me/notifications/$first/read", null], ['inbox_item', $first, 'inbox_item.read']],
            'the same read again' => [['POST', "/api/me/notifications/$first/read", null], null],
            'all read' => [['POST', '/api/me/notifications/read-all', null], ['inbox_item', null, 'inbox_item.all_read']],
            'none left to read' => [['POST', '/api/me/notifications/read-all', null], null],
            'a kind silenced' => [['PUT', '/api/me/notification-preferences', ['companyId' => null, 'type' => 'invitation.received', 'bell' => false, 'email' => true]], ['notification_preference', null, 'notification_preference.changed']],
        ] as $act => [$request, $said]) {
            $this->publisher->pushed = [];
            $this->sendJson($request[0], $request[1], $request[2], server: ['HTTP_X_TAB' => 'tab-1']);
            self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, $act);
            self::assertSame(null === $said ? [] : [[
                'channel' => 'user:'.$this->salesId,
                'data' => ['type' => 'changed', 'kind' => $said[0], 'id' => $said[1], 'action' => $said[2], 'actor' => null, 'origin' => 'tab-1'],
            ]], $this->publisher->pushed, $act);
        }
    }

    private function path(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/customer-groups';
    }
}
