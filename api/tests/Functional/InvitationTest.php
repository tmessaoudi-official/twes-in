<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\RealtimePublisher;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\MemberResource;
use App\Tenancy\Infrastructure\Invitation\InvitationToMail;
use App\Tests\Support\RecordingRealtimePublisher;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Mime\Email as MimeEmail;
use Symfony\Component\Uid\Uuid;

/**
 * The invitation, end to end through the API: an admin invites an address with no account, the mail carries a
 * link, and the link is opened logged out. Under SameSite=Strict a link from a mail client arrives with no
 * session cookie at all, so every one of these requests is made without signing in first.
 */
final class InvitationTest extends ApiTestCase
{
    private const string PASSWORD = 'a-long-enough-password';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBuiltInRoles();
        $this->company = $this->createCompany('Acme');
    }

    public function testTheLinkDescribesWhatItOffersWithoutAnySession(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();

        $this->getJson('/api/invitations/'.$token);

        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame('stranger@twes.local', $body['email']);
        self::assertSame('Acme', $body['companyName']);
        self::assertSame(Role::MEMBER, $body['roleName']);
        self::assertFalse($body['hasAccount']);
    }

    public function testTheLinkOfAnAddressWithAnAccountSaysSo(): void
    {
        $this->createUser('stranger@twes.local', 'their-own-password');
        $token = $this->inviteAndReadTheToken();
        $this->signOut();

        $this->getJson('/api/invitations/'.$token);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['hasAccount']);
    }

    public function testAnExistingAccountAcceptsWithNothingFilledInAndKeepsItsPassword(): void
    {
        $existing = $this->createUser('stranger@twes.local', 'their-own-password');
        $token = $this->inviteAndReadTheToken();
        $this->signOut();

        // Whatever the body says, a link never names or re-keys an account that exists.
        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'Impostor', 'password' => 'an-attacker-password']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame($existing->getId()->toRfc4122(), $this->json()['userId']);
        self::assertNotNull($this->em()->getRepository(Membership::class)->findOneBy(['user' => $existing->getId(), 'company' => $this->company->getId()]));
        $this->login('stranger@twes.local', 'an-attacker-password');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->login('stranger@twes.local', 'their-own-password');
        self::assertResponseIsSuccessful();
    }

    public function testAnExistingAccountNeedsNoBodyAtAll(): void
    {
        $this->createUser('stranger@twes.local', 'their-own-password');
        $token = $this->inviteAndReadTheToken();
        $this->signOut();

        $this->postJson('/api/invitations/'.$token.'/accept', []);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testANewAddressAcceptingWithNothingFilledInIsRefusedAndTheLinkStillWorks(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();

        $this->postJson('/api/invitations/'.$token.'/accept', []);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['value_required', []], $this->refusalOf('displayName'), 'said on the first field left empty');
        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'New Person']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['value_required', []], $this->refusalOf('password'));
        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]));
        $this->getJson('/api/invitations/'.$token);
        self::assertResponseIsSuccessful();
    }

    /**
     * The role an invitation was sent for can go between the deletion's check and the acceptance (nothing locks the
     * invitation's row): the person accepting is told the role has gone and to ask again, and no account is made.
     */
    public function testAnInvitationWhoseRoleHasGoneIsRefusedOnItsRoleAndMakesNoAccount(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();
        $this->em()->getConnection()->executeStatement('UPDATE invitation SET role_id = NULL WHERE company_id = ?', [$this->company->getId()->toRfc4122()]);

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'New Person', 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['role_gone', []], $this->refusalOf('role'));
        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]));
    }

    /** A name nobody can read, spaces a paste brings included, is no name; what sits at a name's ends is no part of it. */
    public function testANameOfSpacesIsRefusedAndANameKeepsNothingAtItsEnds(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();

        foreach ([' ', "\u{00A0}", "\u{200B} "] as $blank) {
            $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => $blank, 'password' => self::PASSWORD]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame(['value_required', []], $this->refusalOf('displayName'));
        }
        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]));

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => "  Sonia\u{00A0}", 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('Sonia', $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')])?->getDisplayName());
    }

    public function testAnUnknownLinkIsNotFound(): void
    {
        $this->getJson('/api/invitations/'.str_repeat('a', 64));

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAMalformedLinkIsNotFoundTheSameWay(): void
    {
        $this->getJson('/api/invitations/not-a-token');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testOneClientOpeningLinkAfterLinkIsTurnedAwayPastItsBudget(): void
    {
        for ($i = 0; $i < 20; ++$i) {
            $this->getJson('/api/invitations/'.str_repeat('a', 63).dechex($i % 16));
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        $this->getJson('/api/invitations/'.str_repeat('b', 64));

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertTheWaitIsSaid(900);
    }

    /**
     * The link's budget is its parameter's, counted per client address: the address the edge forwards for a client
     * behind it, never one a client on the open network claims, so a second shop behind the same edge keeps its own
     * budget and a client past its budget cannot escape it by naming another. Past it, « Too many attempts. », which the
     * screen reads by its status as « Trop de tentatives ».
     */
    public function testTheLinksBudgetIsItsParameterCountedPerClientAddress(): void
    {
        $budget = static::getContainer()->getParameter('app.rate_limit.invitation_link.limit');
        $this->client->setServerParameter('REMOTE_ADDR', '10.0.0.5');
        $this->client->setServerParameter('HTTP_X_FORWARDED_FOR', '41.226.10.9');
        for ($i = 0; $i < $budget; ++$i) {
            $this->getJson('/api/invitations/'.str_repeat('a', 64));
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, "read $i of $budget");
        }

        $this->getJson('/api/invitations/'.str_repeat('a', 64));
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSame('Too many attempts.', $this->json()['detail'] ?? null);

        // Another client behind the same edge has a budget of its own.
        $this->client->setServerParameter('HTTP_X_FORWARDED_FOR', '41.226.10.10');
        $this->getJson('/api/invitations/'.str_repeat('a', 64));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'its own budget');

        // A client on the open network spends its own address's budget, whatever address it names.
        $this->client->setServerParameter('REMOTE_ADDR', '41.226.20.7');
        for ($i = 0; $i < $budget; ++$i) {
            $this->client->setServerParameter('HTTP_X_FORWARDED_FOR', '41.226.30.'.(1 + $i));
            $this->getJson('/api/invitations/'.str_repeat('a', 64));
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, "open-network read $i of $budget");
        }
        $this->client->setServerParameter('HTTP_X_FORWARDED_FOR', '41.226.30.250');
        $this->getJson('/api/invitations/'.str_repeat('a', 64));
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS, 'a forwarded address from the open network is not believed');
    }

    public function testAcceptingSpendsTheSameBudgetAndIsRefusedBeforeTheLinkIsRead(): void
    {
        $token = $this->inviteAndReadTheToken();
        for ($i = 0; $i < 20; ++$i) {
            $this->getJson('/api/invitations/'.str_repeat('a', 64));
        }

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'New Person', 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertTheWaitIsSaid(900);
        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]), 'nothing was accepted');
    }

    public function testAcceptingCreatesTheAccountAndJoinsTheCompany(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();

        $this->postJson('/api/invitations/'.$token.'/accept', [
            'displayName' => 'New Person',
            'password' => self::PASSWORD,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('Acme', $this->json()['companyName']);
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]);
        self::assertNotNull($user);
        self::assertSame('New Person', $user->getDisplayName());
        // The company is told somebody joined; the one who joined is not told of their own act.
        $told = $this->em()->getConnection()->fetchFirstColumn("SELECT recipient_id FROM inbox_item WHERE type = 'invitation.accepted'");
        self::assertNotSame([], $told, 'the members already there are told');
        self::assertNotContains($user->getId()->toRfc4122(), \array_map(static function (mixed $id): string {
            self::assertIsString($id);

            return Uuid::fromString($id)->toRfc4122();
        }, $told));
    }

    public function testAnInvitationToAnAccountIsToldWithinItsOwnUnit(): void
    {
        $this->createUser('stranger@twes.local', 'their-own-password');
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], Role::OWNER);
        $this->login('owner@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->inboxDown();

        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/members', ['email' => 'stranger@twes.local', 'role' => Role::MEMBER]);

        // Refused whole, never « made, answer lost »: the invitation is not stored, and nothing was mailed for it.
        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame(0, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM invitation WHERE email = 'stranger@twes.local'"));
    }

    public function testAJoinIsToldWithinItsOwnUnit(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();
        $this->inboxDown();

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'New Person', 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame(0, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM \"user\" WHERE email = 'stranger@twes.local'"), 'no account is made');
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM membership WHERE company_id = ?', [$this->company->getId()->toRfc4122()]), 'nobody joined but the owner');
    }

    public function testAnInvitationJoinsTheRoleItWasSentForEvenOnceAnotherRoleTakesItsName(): void
    {
        // Resolving the role by name at the link let an editor invite a second address of their own into a role they
        // may give, rename it away, rename a role holding what they lack onto that name, and join holding it.
        $em = $this->em();
        $company = $em->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $low = new Role('low', ['customer.read'], $company, self::heldNow());
        $cashier = new Role('cashier', ['customer.read', 'invoice.issue'], $company, self::heldNow());
        $em->persist($low);
        $em->persist($cashier);
        $em->flush();
        $this->createUser('editor@twes.local', 'password-1234', $this->company, ['company.read', 'company.settings', 'user.write', 'customer.read'], 'editor');
        $this->login('editor@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        self::assertResponseIsSuccessful();
        $companyPath = '/api/companies/'.$this->company->getId()->toRfc4122();
        $this->postJson($companyPath.'/members', ['email' => 'stranger@twes.local', 'role' => 'low']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->deliverQueued();
        $message = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $message);
        $token = self::tokenIn((string) $message->getHtmlBody());

        $this->sendJson('PUT', $companyPath.'/roles/'.$low->getId()->toRfc4122(), ['name' => 'away', 'permissions' => ['customer.read'], 'version' => 1]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $companyPath.'/roles/'.$cashier->getId()->toRfc4122(), ['name' => 'low', 'permissions' => ['customer.read', 'invoice.issue'], 'version' => 1]);
        self::assertResponseIsSuccessful();
        $this->signOut();

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'Second Me', 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]);
        self::assertNotNull($user);
        $membership = $this->em()->getRepository(Membership::class)->findOneBy(['user' => $user->getId(), 'company' => $this->company->getId()]);
        self::assertNotNull($membership);
        self::assertSame('away', $membership->getRole()->getName(), 'the role it was sent for, under its new name, never the one that took its name');
    }

    public function testTheNewAccountCanSignIn(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();
        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'New Person', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->login('stranger@twes.local', self::PASSWORD);

        self::assertResponseIsSuccessful();
        self::assertSame('Acme', $this->section($this->json(), 'company')['name']);
    }

    public function testTheSameLinkCannotBeUsedTwice(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();
        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'First', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'Second', 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAUsedLinkNoLongerDescribesAnything(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();
        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'First', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->getJson('/api/invitations/'.$token);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAPasswordTooShortOrTooLongIsRefusedWithItsReasonAndNoAccountIsMade(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'New Person', 'password' => 'short']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['password_too_short', ['min' => 12]], $this->refusalOf('password'));

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'New Person', 'password' => str_repeat('é', 2049)]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['password_too_long', []], $this->refusalOf('password'));
        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]));
    }

    public function testABlankNameIsRefused(): void
    {
        $token = $this->inviteAndReadTheToken();
        $this->signOut();

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => '', 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testTheLinkOfARefusedCompanySaysItAndWhyBeforeAnythingIsFilledIn(): void
    {
        $refused = $this->createPendingCompany();
        $token = $this->inviteAndReadTheToken($refused, Role::OWNER);
        $company = $this->em()->find(Company::class, $refused->getId());
        self::assertNotNull($company);
        $company->suspend(self::heldNow(), 'Matricule fiscal introuvable');
        $this->em()->flush();
        $this->signOut();

        $this->getJson('/api/invitations/'.$token);

        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame([true, false, 'Matricule fiscal introuvable'], [$body['companyRefused'], $body['companySuspended'], $body['companyReason']]);
    }

    public function testAnOwnerAcceptingActivatesThePendingCompany(): void
    {
        $pending = $this->em()->getRepository(Company::class)->findOneBy(['name' => 'Waiting'])
            ?? $this->createPendingCompany();
        $token = $this->inviteAndReadTheToken($pending, Role::OWNER);
        $this->signOut();

        $this->postJson('/api/invitations/'.$token.'/accept', ['displayName' => 'The Owner', 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $fresh = $this->em()->getRepository(Company::class)->findOneBy(['name' => 'Waiting']);
        self::assertNotNull($fresh);
        self::assertSame(Company::STATUS_ACTIVE, $fresh->getStatus());
    }

    public function testTheRequestQueuesTheInvitationAndTheWorkerMakesItsLinkAndMailsIt(): void
    {
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], Role::OWNER);
        $this->login('owner@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/members', ['email' => 'stranger@twes.local', 'role' => Role::MEMBER]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $invitation = $this->em()->getRepository(Invitation::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]);
        self::assertInstanceOf(Invitation::class, $invitation);
        // What waits in the queue is the invitation's id: a link's secret is never stored, the queue included.
        self::assertEquals([new InvitationToMail($invitation->getId()->toRfc4122())], $this->queued());
        self::assertEmailCount(0);
        $placeholder = $invitation->getTokenHash();

        self::assertSame(1, $this->deliverQueued());
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $message);
        $token = self::tokenIn((string) $message->getHtmlBody());
        self::assertNotSame($placeholder, hash('sha256', $token), 'the link is made by the worker, not kept from the request');

        $this->signOut();
        $this->getJson('/api/invitations/'.$token);
        self::assertResponseIsSuccessful();
    }

    /** The deadline is written as the company writes its days, as every other mail writes one through MailFigures. */
    public function testTheMailWritesItsDeadlineInTheCompanysOrderOfADay(): void
    {
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->company), 'presentation.date-format', SettingLevel::Company, 'ymd', null);
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], Role::OWNER);
        $this->login('owner@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/members', ['email' => 'stranger@twes.local', 'role' => Role::MEMBER]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $invitation = $this->em()->getRepository(Invitation::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]);
        self::assertInstanceOf(Invitation::class, $invitation);
        $mark = self::mailMark();

        $this->deliverQueued();

        $mail = self::mailsSince($mark)[0] ?? null;
        self::assertInstanceOf(MimeEmail::class, $mail);
        $deadline = $invitation->getExpiresAt()->setTimezone(new \DateTimeZone($this->company->getTimezone()))->format('Y-m-d H:i');
        self::assertStringContainsString($deadline, (string) $mail->getHtmlBody());
    }

    /** The mark is written by the worker, which no screen hears unless it is said: « À surveiller » kept its old count. */
    public function testAMailFailedForGoodIsSaidToTheCompanyAsAChangeOfItsInvitation(): void
    {
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], Role::OWNER);
        $this->login('owner@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/members', ['email' => 'stranger@twes.local', 'role' => Role::MEMBER]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        [$message] = $this->queued();
        self::assertInstanceOf(InvitationToMail::class, $message);
        // A kernel of its own, as the worker's, whose live changes the recorder hears.
        static::ensureKernelShutdown();
        $publisher = new RecordingRealtimePublisher();
        static::getContainer()->set(RealtimePublisher::class, $publisher);

        static::getContainer()->get(EventDispatcherInterface::class)->dispatch(new WorkerMessageFailedEvent(
            new Envelope($message, [new ReceivedStamp('async'), new RedeliveryStamp(3)]),
            'async',
            new \RuntimeException('The mail server is unreachable.'),
        ));

        $said = array_values(array_filter($publisher->pushed, static fn (array $push): bool => 'invitation.mail_failed' === ($push['data']['action'] ?? null)));
        // The company's members, and the operators, whose /platform lists the owners it invited.
        $channels = array_column($said, 'channel');
        sort($channels);
        self::assertSame(['company:'.$this->company->getId()->toRfc4122(), 'platform'], $channels);
        self::assertSame(['invitation', $message->invitationId], [$said[0]['data']['kind'] ?? null, $said[0]['data']['id'] ?? null]);
    }

    public function testAnInvitationWhoseMailFailedForGoodIsWatchedUntilItIsMailed(): void
    {
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], Role::OWNER);
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['company.read'], Role::MEMBER);
        $this->login('owner@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $company = '/api/companies/'.$this->company->getId()->toRfc4122();
        $this->postJson($company.'/members', ['email' => 'stranger@twes.local', 'role' => Role::MEMBER]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        [$message] = $this->queued();
        self::assertInstanceOf(InvitationToMail::class, $message);
        // What the worker says when a message fails, after the retries it has made: Symfony's retry listener runs first and
        // decides from the envelope's redelivery count (`max_retries: 3`), so a first failure is tried again and a fourth is
        // for good.
        $failed = static fn (int $retries): WorkerMessageFailedEvent => new WorkerMessageFailedEvent(
            new Envelope($message, [new ReceivedStamp('async'), ...(0 === $retries ? [] : [new RedeliveryStamp($retries)])]),
            'async',
            new \RuntimeException('The mail server is unreachable.'),
        );
        $unsent = $company.'/watch/members.invitation_unsent';

        static::getContainer()->get(EventDispatcherInterface::class)->dispatch($failed(0));
        $this->getJson($unsent);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList(), 'a mail the worker will try again is not a failure yet');

        static::getContainer()->get(EventDispatcherInterface::class)->dispatch($failed(3));
        $this->getJson($unsent);
        self::assertResponseIsSuccessful();
        $rows = $this->jsonList();
        self::assertCount(1, $rows);
        self::assertSame($message->invitationId, $rows[0]['subjectId'] ?? null);
        self::assertSame('stranger@twes.local', $this->arrayAt($rows[0], 'params')['email'] ?? null);
        // Both days are the company's: half past eleven in the evening UTC is the next day in Tunis.
        $evening = self::heldNow()->setTimezone(new \DateTimeZone('UTC'))->setTime(23, 30);
        $this->em()->getConnection()->executeStatement('UPDATE invitation SET created_at = ?, expires_at = ? WHERE id = ?', [$evening->modify('-3 days')->format('Y-m-d H:i:s'), $evening->modify('+3 days')->format('Y-m-d H:i:s'), $message->invitationId]);
        $this->getJson($unsent);
        $days = $this->arrayAt($this->jsonList()[0] ?? [], 'params');
        self::assertSame([$evening->modify('-2 days')->format('Y-m-d'), $evening->modify('+4 days')->format('Y-m-d')], [$days['invitedOn'] ?? null, $days['expiresOn'] ?? null]);

        // Lapsing within the day, it leaves the subject with nothing written: the summary says to read it again just after,
        // in seconds from the API's clock, held still here.
        $now = new \DateTimeImmutable(self::apiNow(), new \DateTimeZone('UTC'));
        Clock::set(new MockClock($now));
        $lapses = $now->modify('+10 minutes');
        $this->em()->getConnection()->executeStatement('UPDATE invitation SET expires_at = ? WHERE id = ?', [$lapses->format('Y-m-d H:i:s'), $message->invitationId]);
        $nextDay = new \DateTimeImmutable(self::dayOf($this->company, '+1 day').' 00:00:00', new \DateTimeZone($this->company->getTimezone()));
        $this->getJson($company.'/watch');
        self::assertResponseIsSuccessful();
        self::assertSame(
            min($lapses->modify('+1 second'), $nextDay)->getTimestamp() - $now->getTimestamp(),
            $this->json()['readAgainIn'] ?? null,
            'a second after it lapses, unless the day turns first',
        );

        $this->login('reader@twes.local', 'password-1234');
        $this->getJson($unsent);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the subject is for whoever may invite');

        // Sent again (`messenger:failed:retry`), the mail goes out and the invitation leaves the subject.
        $this->login('owner@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope($message, [new ReceivedStamp('async')]));
        self::assertEmailCount(1);
        $this->getJson($unsent);
        self::assertSame([], $this->jsonList());

        // Failed for good again, then invited again from the members page, as the subject's hint says: the open invitation
        // is replaced, and the one nobody received leaves the subject.
        static::getContainer()->get(EventDispatcherInterface::class)->dispatch($failed(3));
        $this->getJson($unsent);
        self::assertCount(1, $this->jsonList());
        $this->postJson($company.'/members', ['email' => 'stranger@twes.local', 'role' => Role::MEMBER]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($unsent);
        self::assertSame([], $this->jsonList());
    }

    public function testAnInvitationWhoseMailFailedForGoodIsSaidAsNotSentInTheMembersList(): void
    {
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], Role::OWNER);
        $this->login('owner@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $company = '/api/companies/'.$this->company->getId()->toRfc4122();
        $this->postJson($company.'/members', ['email' => 'stranger@twes.local', 'role' => Role::MEMBER]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        [$message] = $this->queued();
        self::assertInstanceOf(InvitationToMail::class, $message);
        // Read anew each time: the list changes between the reads.
        $invited = /** @phpstan-impure */ function () use ($company): array {
            $this->getJson($company.'/members');
            self::assertResponseIsSuccessful();
            $rows = array_values(array_filter($this->jsonList(), static fn (array $row): bool => 'stranger@twes.local' === ($row['email'] ?? null)));
            self::assertCount(1, $rows);

            return $rows[0];
        };
        self::assertFalse($invited()['mailFailed'] ?? null, 'an invitation on its way reads as sent');

        static::getContainer()->get(EventDispatcherInterface::class)->dispatch(new WorkerMessageFailedEvent(
            new Envelope($message, [new ReceivedStamp('async'), new RedeliveryStamp(3)]),
            'async',
            new \RuntimeException('The mail server is unreachable.'),
        ));
        $row = $invited();
        self::assertSame([MemberResource::INVITED, true], [$row['status'] ?? null, $row['mailFailed'] ?? null]);

        // Sent again from the list, the open invitation is replaced by one on its way.
        $this->postJson($company.'/members', ['email' => 'stranger@twes.local', 'role' => Role::MEMBER]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $replaced = $invited();
        self::assertFalse($replaced['mailFailed'] ?? null);
    }

    public function testAnInvitationReplacedBeforeTheWorkerRanIsNotMailed(): void
    {
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], Role::OWNER);
        $this->login('owner@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/members', ['email' => 'stranger@twes.local', 'role' => Role::MEMBER]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $first = $this->queued();
        // The test client's kernel starts afresh with each request, its in-memory queue with it: the first invitation's
        // message is kept here and handed over after the second request, as a worker that lagged would.
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/members', ['email' => 'stranger@twes.local', 'role' => Role::ADMIN]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        self::assertCount(1, $first);
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope($first[0], [new ReceivedStamp('async')]));
        self::assertEmailCount(0);
        self::assertSame(1, $this->deliverQueued());

        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $message);
        $this->signOut();
        $this->getJson('/api/invitations/'.self::tokenIn((string) $message->getHtmlBody()));
        self::assertResponseIsSuccessful();
        self::assertSame(Role::ADMIN, $this->json()['roleName'], 'the one mailed is the invitation that is still open');
    }

    public function testTheMailCarriesTheCompanyAndALink(): void
    {
        $this->inviteAndReadTheToken();

        $message = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $message);
        self::assertSame('stranger@twes.local', $message->getTo()[0]->getAddress());
        self::assertStringContainsString('Acme', (string) $message->getSubject());
        self::assertStringContainsString('Acme', (string) $message->getHtmlBody());

        // The deadline is read by a person. Every timestamp is stored UTC, and Acme is Africa/Tunis (+1
        // all year), so the rendered wall-clock time must be the company's, never the stored one.
        $invitation = $this->em()->getRepository(Invitation::class)->findOneBy(['email' => Email::fromString('stranger@twes.local')]);
        self::assertInstanceOf(Invitation::class, $invitation);
        $expiresAt = $invitation->getExpiresAt();
        $html = (string) $message->getHtmlBody();

        self::assertStringContainsString(
            $expiresAt->setTimezone(new \DateTimeZone('Africa/Tunis'))->format('d/m/Y H:i'),
            $html,
        );
        self::assertStringNotContainsString(
            $expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('d/m/Y H:i'),
            $html,
        );
    }

    private function createPendingCompany(): Company
    {
        $company = Company::pending('Waiting', 'TN', 'TND', 'fr', 'Africa/Tunis', self::heldNow());
        $this->em()->persist($company);
        $this->em()->flush();

        return $company;
    }

    /**
     * Invites through the API and pulls the raw token out of the mail that went out: an owner invitation the way an
     * operator sends one from the platform, any other role the way the company's own owner does.
     */
    private function inviteAndReadTheToken(?Company $company = null, string $role = Role::MEMBER): string
    {
        $company ??= $this->company;
        if (Role::OWNER === $role) {
            $this->createUser('op@twes.local', 'password-1234', operator: true);
            $this->login('op@twes.local', 'password-1234');
            self::assertResponseIsSuccessful();
            $this->stepUp('password-1234');
            $this->postJson('/api/platform/companies/'.$company->getId()->toRfc4122().'/owners', ['email' => 'stranger@twes.local']);
        } else {
            $this->createUser('owner@twes.local', 'password-1234', $company, ['*'], Role::OWNER);
            $this->login('owner@twes.local', 'password-1234');
            $this->stepUp('password-1234');
            self::assertResponseIsSuccessful();
            $this->postJson('/api/companies/'.$company->getId()->toRfc4122().'/members', [
                'email' => 'stranger@twes.local',
                'role' => $role,
            ]);
        }
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('invited', $this->json()['status']);

        // The worker's part: the request only queued the invitation, and the worker makes its link and mails it.
        $this->deliverQueued();
        $message = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $message);

        return self::tokenIn((string) $message->getHtmlBody());
    }

    /** The raw token exists only in the mail, so this is the only way a test can get hold of one. */
    private static function tokenIn(string $html): string
    {
        $found = [];
        if (1 !== preg_match('#/invitations/([0-9a-f]{64})#', $html, $found)) {
            self::fail('the invitation mail carries no usable link');
        }

        return $found[1];
    }

    /** A link opened from a mail client carries no session cookie; this is how that is reproduced. */
    private function signOut(): void
    {
        $this->client->getCookieJar()->clear();
    }
}
