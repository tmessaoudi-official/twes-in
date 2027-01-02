<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Application\Account\AccountChanges;
use App\Identity\Application\Account\RenameAccount;
use App\Identity\Application\Session\SessionChanges;
use App\Identity\Domain\Model\User;
use App\Shared\Application\RealtimePublisher;
use App\Tests\Support\RecordingRealtimePublisher;
use Symfony\Component\HttpFoundation\Response;

/**
 * « Votre nom » in « Mon compte »: a name typed wrong when joining, or changed since, is put right by its person, with
 * no operator and no proof asked; it is held to the rule it met when joining, and said wherever the account is listed.
 */
final class AccountNameTest extends ApiTestCase
{
    private const string PASSWORD = 'password-1234';
    private const string NAME = '/api/auth/account/name';

    public function testAPersonChangesTheirOwnName(): void
    {
        $user = $this->createUser('clerk@twes.local', self::PASSWORD, $this->createCompany('Acme'));
        $this->login('clerk@twes.local', self::PASSWORD);

        $this->sendJson('PUT', self::NAME, ['displayName' => "\u{00A0} Leïla Ben Amor \u{200F}"]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame('Leïla Ben Amor', $this->reload($user)->getDisplayName(), 'what sits at the ends unseen goes, as at joining');
        $this->getJson('/api/auth/me');
        self::assertResponseIsSuccessful();
        self::assertSame('Leïla Ben Amor', $this->stringAt($this->section($this->json(), 'user'), 'displayName'), 'the session still stands');
    }

    public function testANameWithNothingInItOrLongerThanAtJoiningIsRefusedOnItsField(): void
    {
        $user = $this->createUser('clerk@twes.local', self::PASSWORD, $this->createCompany('Acme'));
        $before = $user->getDisplayName();
        $this->login('clerk@twes.local', self::PASSWORD);

        foreach ([[], ['displayName' => null], ['displayName' => 12], ['displayName' => " \u{00A0}\u{200F}"]] as $body) {
            $this->sendJson('PUT', self::NAME, $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame('value_required', $this->refusalOf('displayName')[0]);
        }

        $this->sendJson('PUT', self::NAME, ['displayName' => str_repeat('é', 121)]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('too_long', $this->refusalOf('displayName')[0]);
        self::assertSame($before, $this->reload($user)->getDisplayName());

        $this->sendJson('PUT', self::NAME, ['displayName' => str_repeat('é', 120)]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    public function testTheJournalSaysTheFieldAndNeverTheNames(): void
    {
        $user = $this->createUser('clerk@twes.local', self::PASSWORD, $this->createCompany('Acme'));
        $before = $user->getDisplayName();
        $this->login('clerk@twes.local', self::PASSWORD);

        $this->sendJson('PUT', self::NAME, ['displayName' => 'Leïla Ben Amor']);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $rows = $this->em()->getConnection()->fetchAllAssociative('SELECT changes, actor_user_id, company_id FROM audit_log WHERE action = ? AND entity_id = ?', [RenameAccount::RENAMED, $user->getId()->toRfc4122()]);
        self::assertCount(1, $rows);
        self::assertSame($user->getId()->toRfc4122(), $rows[0]['actor_user_id']);
        self::assertIsString($rows[0]['changes']);
        self::assertStringContainsString('display_name', $rows[0]['changes']);
        self::assertStringNotContainsString('Leïla', (string) json_encode(json_decode($rows[0]['changes'], true), \JSON_UNESCAPED_UNICODE));
        self::assertStringNotContainsString($before, $rows[0]['changes']);
    }

    public function testTheSameNameAgainChangesNothingAndWritesNothing(): void
    {
        $user = $this->createUser('clerk@twes.local', self::PASSWORD, $this->createCompany('Acme'));
        $this->login('clerk@twes.local', self::PASSWORD);
        $publisher = $this->listening();

        $this->sendJson('PUT', self::NAME, ['displayName' => $user->getDisplayName().' ']);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ?', [RenameAccount::RENAMED]));
        self::assertSame([], $this->saidOfTheAccount($publisher, $user));
    }

    /** The members' list of each company, the platform's accounts and the person's other tabs show the name. */
    public function testTheNewNameIsSaidWhereverTheAccountIsShown(): void
    {
        $acme = $this->createCompany('Acme');
        $globex = $this->createCompany('Globex');
        $user = $this->createUser('clerk@twes.local', self::PASSWORD, $acme);
        $this->addMembership($user, $globex);
        $this->login('clerk@twes.local', self::PASSWORD);
        $publisher = $this->listening();

        $this->sendJson('PUT', self::NAME, ['displayName' => 'Leïla Ben Amor']);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $channels = array_keys($this->saidOfTheAccount($publisher, $user));
        $expected = ['company:'.$acme->getId()->toRfc4122(), 'company:'.$globex->getId()->toRfc4122(), 'platform'];
        sort($expected);
        self::assertSame($expected, $channels);
        self::assertContains(SessionChanges::RENAMED, \array_map(static fn (array $pushed): mixed => $pushed['data']['action'] ?? null, $publisher->pushed), 'the person\'s other tabs read the session again');
    }

    public function testNobodySignedOutChangesAName(): void
    {
        $this->sendJson('PUT', self::NAME, ['displayName' => 'Leïla Ben Amor']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function listening(): RecordingRealtimePublisher
    {
        $publisher = new RecordingRealtimePublisher();
        $this->replacePort(RealtimePublisher::class, $publisher);

        return $publisher;
    }

    /** @return array<string, true> the channels told of this account's row, sorted */
    private function saidOfTheAccount(RecordingRealtimePublisher $publisher, User $user): array
    {
        $channels = [];
        foreach ($publisher->pushed as $pushed) {
            if (AccountChanges::KIND === ($pushed['data']['kind'] ?? null) && RenameAccount::RENAMED === ($pushed['data']['action'] ?? null) && $user->getId()->toRfc4122() === ($pushed['data']['id'] ?? null)) {
                $channels[$pushed['channel']] = true;
            }
        }
        ksort($channels);

        return $channels;
    }
}
