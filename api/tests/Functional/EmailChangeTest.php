<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Application\Account\AccountChanges;
use App\Identity\Application\Account\Email\AskEmailChange;
use App\Identity\Application\Account\Email\ConfirmEmailChange;
use App\Identity\Application\Account\Email\PendingEmailChange;
use App\Identity\Application\Session\SessionChanges;
use App\Identity\Domain\Model\EmailChange;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Model\UserSession;
use App\Identity\Domain\Repository\EmailChangeRepository;
use App\Identity\Infrastructure\Account\EmailChangeToMail;
use App\Shared\Application\RealtimePublisher;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Support\RecordingRealtimePublisher;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/** A person signs in with another address, once a code mailed to it is typed where the change was asked. */
final class EmailChangeTest extends ApiTestCase
{
    private const string PASSWORD = 'a-long-enough-password';
    private const string CHANGE = '/api/auth/account/email-change';
    private const string CONFIRM = '/api/auth/account/email-change/confirm';
    private const string OLD = 'clerk@twes.local';
    private const string NEW = 'leila@twes.local';

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clerk = $this->createUser(self::OLD, self::PASSWORD, $this->createCompany('Acme'));
    }

    public function testTheCodeMailedToTheNewAddressMakesItTheOneThatSignsIn(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $code = $this->asked(self::NEW);

        $this->getJson('/api/auth/me');
        self::assertSame(self::OLD, $this->stringAt($this->section($this->json(), 'user'), 'email'), 'the old address stands until the code comes back');

        $this->postJson(self::CONFIRM, ['code' => $code]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->getJson('/api/auth/me');
        self::assertResponseIsSuccessful();
        self::assertSame(self::NEW, $this->stringAt($this->section($this->json(), 'user'), 'email'), 'the session still stands');
        self::assertNull($this->waiting());
        $this->postJson(self::CONFIRM, ['code' => $code]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a code works once');

        $this->client->getCookieJar()->clear();
        $this->login(self::OLD, self::PASSWORD);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->login(self::NEW, self::PASSWORD);
        self::assertResponseIsSuccessful();
    }

    public function testNothingIsAskedForUntilThePersonProvesWhoTheyAreAgain(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->withoutProof(self::PASSWORD);

        $this->postJson(self::CHANGE, ['email' => self::NEW]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));
        self::assertSame([], $this->queued());
        self::assertNull($this->waiting());
    }

    public function testAnAddressMistypedOrAlreadyTheOneIsRefusedOnItsField(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);

        foreach ([[[], 'invalid_email'], [['email' => 'leila'], 'invalid_email'], [['email' => 12], 'invalid_email'], [['email' => ' CLERK@twes.local '], 'unchanged']] as [$body, $reason]) {
            $this->postJson(self::CHANGE, $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame($reason, $this->refusalOf('email')[0]);
        }
        self::assertSame([], $this->queued());
    }

    public function testTheRequestQueuesTheChangeAloneAndTheWorkerMakesTheCode(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);

        $this->postJson(self::CHANGE, ['email' => self::NEW]);

        self::assertResponseIsSuccessful();
        $sent = array_values(array_filter($this->queued(), static fn (object $message): bool => $message instanceof EmailChangeToMail));
        self::assertCount(1, $sent);
        self::assertStringNotContainsString(self::NEW, serialize($sent), 'neither the address nor a code waits in the queue');
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT code_hash FROM email_change'), 'no code yet');

        $mark = self::mailMark();
        $this->deliverQueued();
        $mail = $this->mailTo(self::NEW, $mark);
        self::assertStringContainsString('15', (string) $mail->getHtmlBody());
        self::assertStringNotContainsString($this->codeIn($mail), (string) $mail->getSubject(), 'a phone\'s locked screen shows the subject');
    }

    /** Whether an address has an account is told to nobody but whoever reads its mail. */
    public function testAnAddressAlreadyTakenIsAnsweredAsAnyOtherAndToldToItsOwnMailbox(): void
    {
        $this->createUser('taken@twes.local', self::PASSWORD);
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $mark = self::mailMark();

        $this->postJson(self::CHANGE, ['email' => 'taken@twes.local']);
        self::assertResponseIsSuccessful();
        self::assertSame('taken@twes.local', $this->stringAt($this->section($this->json(), 'pending'), 'email'));
        $this->deliverQueued();

        $body = (string) $this->mailTo('taken@twes.local', $mark)->getHtmlBody();
        self::assertStringContainsString('qui en a déjà un', $body);
        self::assertSame(0, preg_match('/\\b\\d{6}\\b/', strip_tags($body)), 'no code is mailed for it');
        $this->postJson(self::CONFIRM, ['code' => '000000']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('invalid_code', $this->stringAt($this->json(), 'error'));
        // The time it takes tells nothing either: a code is kept to compare a wrong one with, though nobody was sent it.
        self::assertIsString($this->em()->getConnection()->fetchOne('SELECT code_hash FROM email_change'));
    }

    public function testAnAddressTakenWhileTheCodeTravelledIsRefusedAndNothingChanges(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $code = $this->asked(self::NEW);
        $this->createUser(self::NEW, self::PASSWORD);

        $this->postJson(self::CONFIRM, ['code' => $code]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('email_taken', $this->stringAt($this->json(), 'error'));
        self::assertNull($this->waiting());
        $this->getJson('/api/auth/me');
        self::assertSame(self::OLD, $this->stringAt($this->section($this->json(), 'user'), 'email'));
    }

    public function testAFewWrongCodesEndTheChangeEvenForTheRightOne(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $code = $this->asked(self::NEW);
        $wrong = '000000' === $code ? '000001' : '000000';

        for ($try = 1; $try < EmailChange::MOST_WRONG_CODES; ++$try) {
            $this->postJson(self::CONFIRM, ['code' => $wrong]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        foreach ([$wrong, $code] as $late) {
            $this->postJson(self::CONFIRM, ['code' => $late]);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertSame('email_change_over', $this->stringAt($this->json(), 'error'));
        }
        self::assertNull($this->waiting());
    }

    public function testTheChangeRunsOutAndItsAddressIsThenForgotten(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $code = $this->asked(self::NEW);

        $this->moveClock('+15 minutes');
        self::assertSame(self::NEW, $this->waiting(), 'open up to and including its last instant');
        $this->moveClock('+15 minutes 1 second');
        self::assertNull($this->waiting());
        $this->postJson(self::CONFIRM, ['code' => $code]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        self::assertSame(1, static::getContainer()->get(EmailChangeRepository::class)->removeExpiredBefore(self::heldNow()->modify('+1 minute')));
        self::assertSame(0, $this->counted('SELECT COUNT(*) FROM email_change'));
    }

    public function testAPasswordChangedMeanwhileEndsTheChange(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $code = $this->asked(self::NEW);

        $this->sendJson('PUT', '/api/auth/password', ['currentPassword' => self::PASSWORD, 'newPassword' => 'another-long-enough-password']);
        self::assertResponseIsSuccessful();
        $this->login(self::OLD, 'another-long-enough-password');
        self::assertNull($this->waiting());
        $this->postJson(self::CONFIRM, ['code' => $code]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('email_change_over', $this->stringAt($this->json(), 'error'));
    }

    public function testAskingAgainReplacesTheChangeAndItsCode(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $first = $this->asked('mistyped@twes.local');
        $second = $this->asked(self::NEW);

        self::assertSame(self::NEW, $this->waiting());
        if ($first !== $second) {
            $this->postJson(self::CONFIRM, ['code' => $first]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->postJson(self::CONFIRM, ['code' => $second]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    public function testTheChangeIsTakenBackAndNothingWaitsAnyMore(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $code = $this->asked(self::NEW);

        foreach (['taken back', 'pressed again'] as $press) {
            $this->sendJson('DELETE', self::CHANGE, []);
            self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, $press);
        }
        self::assertNull($this->waiting());
        $this->postJson(self::CONFIRM, ['code' => $code]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(1, $this->journalled(PendingEmailChange::TAKEN_BACK));
    }

    /** The mailbox left learns of the request and of the change; the new one is where it could no longer be stopped. */
    public function testTheAddressLeftIsToldTwice(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $mark = self::mailMark();
        $code = $this->asked(self::NEW);
        self::assertStringContainsString('Changer votre mot de passe annule la demande', (string) $this->mailTo(self::OLD, $mark)->getHtmlBody());

        $mark = self::mailMark();
        $this->postJson(self::CONFIRM, ['code' => $code]);
        $this->deliverQueued();

        $told = (string) $this->mailTo(self::OLD, $mark)->getHtmlBody();
        self::assertStringContainsString('celle-ci ne l’ouvre plus', $told);
        self::assertStringContainsString('écrivez tout de suite à la personne qui gère votre installation', $told);
        self::assertStringNotContainsString('Mot de passe oublié', $told, 'that address opens nothing any more');
    }

    public function testEveryOtherSessionEndsAndAResetLinkSentBeforeOpensNothing(): void
    {
        $elsewhere = new UserSession($this->clerk, 'a-session-on-the-lost-phone', 'phone', '192.0.2.7', self::heldNow());
        $this->em()->persist($elsewhere);
        $this->em()->flush();
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $this->postJson('/api/auth/password/forgot', ['email' => self::OLD]);
        $this->deliverQueued();
        $code = $this->asked(self::NEW);
        self::assertSame(1, $this->counted('SELECT COUNT(*) FROM password_reset'));

        $this->postJson(self::CONFIRM, ['code' => $code]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        self::assertSame(0, $this->counted('SELECT COUNT(*) FROM password_reset'));
        $this->em()->clear();
        self::assertTrue($this->em()->getRepository(UserSession::class)->find($elsewhere->getId())?->isRevoked());
        $this->getJson('/api/auth/me');
        self::assertResponseIsSuccessful();
    }

    public function testTheJournalAndTheScreensHearIt(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        $code = $this->asked(self::NEW);
        $publisher = new RecordingRealtimePublisher();
        $this->replacePort(RealtimePublisher::class, $publisher);

        $this->postJson(self::CONFIRM, ['code' => $code]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        foreach ([AskEmailChange::ASKED, ConfirmEmailChange::CHANGED] as $action) {
            self::assertSame(1, $this->journalled($action));
            self::assertSame(['fields' => ['email']], json_decode(Rows::text($this->em()->getConnection()->fetchOne('SELECT changes::text FROM audit_log WHERE action = ?', [$action])), true), 'the field, never an address');
        }
        $actions = \array_map(static fn (array $pushed): mixed => $pushed['data']['action'] ?? null, $publisher->pushed);
        self::assertContains(SessionChanges::EMAIL_CHANGED, $actions, 'the person\'s other tabs read the session again');
        self::assertContains(ConfirmEmailChange::CHANGED, \array_map(static fn (array $pushed): mixed => AccountChanges::KIND === ($pushed['data']['kind'] ?? null) ? $pushed['data']['action'] ?? null : null, $publisher->pushed), 'the members\' lists show it');
    }

    public function testOneAddressIsWrittenToThreeTimesAnHour(): void
    {
        $this->login(self::OLD, self::PASSWORD);
        $this->stepUp(self::PASSWORD);
        for ($ask = 1; $ask <= 3; ++$ask) {
            $this->postJson(self::CHANGE, ['email' => self::NEW]);
            self::assertResponseIsSuccessful();
        }

        $this->postJson(self::CHANGE, ['email' => self::NEW]);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertTheWaitIsSaid(3600);
        self::assertSame(self::NEW, $this->waiting(), 'the change that waited still waits');
    }

    public function testNobodySignedOutReadsOrChangesIt(): void
    {
        foreach ([['GET', self::CHANGE], ['POST', self::CHANGE], ['DELETE', self::CHANGE], ['POST', self::CONFIRM]] as [$method, $path]) {
            $this->sendJson($method, $path, []);
            self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED, "$method $path");
        }
    }

    /** Asks for the address and hands back the code mailed to it. */
    private function asked(string $email): string
    {
        $mark = self::mailMark();
        $this->postJson(self::CHANGE, ['email' => $email]);
        self::assertResponseIsSuccessful();
        $this->deliverQueued();

        return $this->codeIn($this->mailTo($email, $mark));
    }

    private function mailTo(string $address, int $mark): Email
    {
        foreach (self::mailsSince($mark) as $mail) {
            if ($mail instanceof Email && $address === $mail->getTo()[0]->getAddress()) {
                return $mail;
            }
        }
        self::fail("no mail to $address");
    }

    private function codeIn(Email $mail): string
    {
        return 1 === preg_match('/<bdi dir="ltr">(\d{6})<\/bdi>/', (string) $mail->getHtmlBody(), $found) ? $found[1] : self::fail('no code in the mail');
    }

    /** The address the account's screen says is waited on. */
    private function waiting(): ?string
    {
        $this->getJson(self::CHANGE);
        self::assertResponseIsSuccessful();

        return null === ($this->json()['pending'] ?? null) ? null : $this->stringAt($this->section($this->json(), 'pending'), 'email');
    }

    private function journalled(string $action): int
    {
        return $this->counted('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$action]);
    }

    /** @param list<string> $parameters */
    private function counted(string $sql, array $parameters = []): int
    {
        $count = $this->em()->getConnection()->fetchOne($sql, $parameters);
        self::assertIsInt($count);

        return $count;
    }
}
