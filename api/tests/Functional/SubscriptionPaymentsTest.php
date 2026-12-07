<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Licensing\Application\ManagePayments;
use App\Licensing\Application\PaymentMails;
use App\Licensing\Domain\Exception\InvalidPayment;
use App\Licensing\Domain\Model\PaymentDeclaration;
use App\Licensing\Domain\Model\Subscription;
use App\Licensing\Domain\ValueObject\DeclaredPayment;
use App\Licensing\Domain\ValueObject\PaymentMethod;
use App\Licensing\Infrastructure\ApiPlatform\Resource\PaymentDeclarationResource;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use App\Tests\Support\MailServerDown;
use App\Tests\Support\ShippedLanguages;
use App\Texts\Application\OverrideText;
use App\Texts\Domain\ValueObject\TextAddress;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email as MimeEmail;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Cash payments (docs/SPEC.md § 7, 2026-09-17): the company declares what it paid, which keeps it open for the hold
 * days, the operator hears of it and confirms or rejects it, and only a confirmation carries the covered time forward.
 * One declaration waits at a time.
 */
final class SubscriptionPaymentsTest extends ApiTestCase
{
    private ?\DateTimeImmutable $today = null;

    private bool $operatorCreated = false;

    public function testACompanyDeclaresAPaymentWhichKeepsItOpenUntilTheOperatorDecides(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'unpaidMode' => 'locked']);

        $this->login('owner@twes.local', 'password-1234');
        // Locked, and the way out is open: the subscription is read and a payment declared.
        $this->getJson($this->profileOf($company));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->getJson($this->subscriptionOf($company));
        self::assertResponseIsSuccessful();
        self::assertSame('unpaid', $this->json()['stage']);
        // The key is THERE and null, not left out: assertNull alone passes on a missing key, and a reader that
        // cannot tell the two apart is what broke the locked company's own page (2026-09-17).
        self::assertArrayHasKey('openPayment', $this->json());
        self::assertNull($this->json()['openPayment']);
        self::assertArrayHasKey('trialEndsOn', $this->json());

        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('declared', $this->json()['status']);

        // The operator was told, at the address they signed up with, by the worker the declaration queued the mail for.
        $this->deliverQueued();
        $message = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $message);
        self::assertSame('op@twes.local', $message->getTo()[0]->getAddress());
        self::assertStringContainsString('Acme', (string) $message->getSubject());

        // Held: the company works again while the operator has not answered.
        $this->getJson($this->subscriptionOf($company));
        self::assertSame('held', $this->json()['stage']);
        self::assertSame('full', $this->json()['access']);
        self::assertSame('600.000', $this->section($this->json(), 'openPayment')['amount']);
        $this->getJson($this->profileOf($company));
        self::assertResponseIsSuccessful();

        // One waits at a time.
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testTheOperatorSeesTheHoldOnTheCompaniesListToo(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0]);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        // The list reads every company's open declaration in ONE query, keyed by company: a different path from the
        // one every other case here takes, and the operator's own page is its only caller.
        $this->signInOperator();
        $this->getJson('/api/platform/companies');
        self::assertResponseIsSuccessful();
        $rows = array_column($this->jsonList(), null, 'name');
        self::assertArrayHasKey('Acme', $rows);
        $standing = $rows['Acme']['subscription'] ?? null;
        self::assertIsArray($standing);
        self::assertSame('held', $standing['stage']);
        self::assertSame('full', $standing['access']);
    }

    public function testTheHoldLastsAsLongAsTheOperatorSaysAndNoLonger(): void
    {
        // Nothing holds when the hold is zero days: the declaration is recorded and the company stays as it was.
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'holdDays' => 0]);

        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->subscriptionOf($company));
        self::assertSame('unpaid', $this->json()['stage']);
        self::assertSame('read_only', $this->json()['access']);
        self::assertNotNull($this->json()['openPayment']);
    }

    public function testACompanyWithoutItsOwnHoldFollowsThePlatformSetting(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'holdDays' => null]);
        $this->sendJson('PUT', '/api/platform/settings/licensing.hold_days', ['value' => 0]);
        self::assertResponseIsSuccessful();

        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->subscriptionOf($company));
        self::assertSame('unpaid', $this->json()['stage'], 'the platform hold of zero days holds nothing');
    }

    public function testTheOperatorConfirmsThePaymentWhichCarriesTheCoveredTimeForward(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'periodCount' => 1, 'periodUnit' => 'month']);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $declarationId = $this->stringAt($this->json(), 'id');

        $this->signInOperator();
        $this->getJson('/api/platform/payment-declarations');
        self::assertResponseIsSuccessful();
        $waiting = $this->jsonList();
        self::assertCount(1, $waiting);
        self::assertSame('Acme', $waiting[0]['companyName']);
        // The bound the screen says a count past before the operator proves who is there.
        self::assertSame(60, $waiting[0]['periodsMax']);

        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/confirm', ['periods' => 2, 'note' => 'reçu en espèces']);
        self::assertResponseIsSuccessful();
        self::assertSame('confirmed', $this->json()['status']);

        $this->getJson('/api/platform/payment-declarations');
        self::assertSame([], $this->jsonList());

        // An operator is no member of the company, so its own endpoint is read by its owner.
        $this->login('owner@twes.local', 'password-1234');
        $this->getJson($this->subscriptionOf($company));
        self::assertSame('paid', $this->json()['stage']);
        // Two periods from today, since the covered time was long past: paying buys the time ahead, never time spent.
        self::assertSame($this->inMonths(2), $this->json()['paidThrough']);
        self::assertNull($this->json()['openPayment']);
        self::assertSame('confirmed', $this->jsonPayments()[0]['status']);
    }

    /** The operator's confirmation covers the subscription as it is held, terms saved since it was read included. */
    public function testAConfirmationCoversTheSubscriptionAsItIsHeldNow(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'periodCount' => 1, 'periodUnit' => 'month']);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $declarationId = Uuid::fromString($this->stringAt($this->json(), 'id'));
        $operator = $this->createUser('other-op@twes.local', 'password-1234', operator: true);

        $id = $company->getId()->toRfc4122();
        $read = $this->em()->getRepository(Subscription::class)->findOneBy(['company' => $company->getId()]);
        self::assertNotNull($read, 'read as the request would');
        $this->em()->getConnection()->executeStatement('UPDATE subscription SET version = version + 1, grace_days = 4 WHERE company_id = ?', [$id]);

        static::getContainer()->get(ManagePayments::class)->decide($declarationId, true, $operator->getId());

        self::assertSame([4, 3], [$this->em()->getConnection()->fetchOne('SELECT grace_days FROM subscription WHERE company_id = ?', [$id]), $this->seen($company)]);
    }

    /** Rejected since it was read: the declaration held says so, and it is not confirmed over the rejection. */
    public function testADecisionIsTakenOnTheDeclarationItHolds(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'periodCount' => 1, 'periodUnit' => 'month']);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $declarationId = $this->stringAt($this->json(), 'id');
        $operator = $this->createUser('other-op@twes.local', 'password-1234', operator: true);
        $paidThrough = $this->em()->getConnection()->fetchOne('SELECT paid_until FROM subscription WHERE company_id = ?', [$company->getId()->toRfc4122()]);

        $this->em()->find(PaymentDeclaration::class, Uuid::fromString($declarationId)) ?? throw new \LogicException('no declaration');
        $this->em()->getConnection()->executeStatement("UPDATE payment_declaration SET status = 'rejected', decided_at = ? WHERE id = ?", [self::apiNow(), $declarationId]);

        try {
            static::getContainer()->get(ManagePayments::class)->decide(Uuid::fromString($declarationId), true, $operator->getId());
            self::fail('a declaration rejected since it was read is confirmed');
        } catch (InvalidPayment) {
        }
        self::assertSame('rejected', $this->em()->getConnection()->fetchOne('SELECT status FROM payment_declaration WHERE id = ?', [$declarationId]));
        self::assertSame($paidThrough, $this->em()->getConnection()->fetchOne('SELECT paid_until FROM subscription WHERE company_id = ?', [$company->getId()->toRfc4122()]), 'and nothing is covered');
    }

    public function testARejectedPaymentEndsTheHoldAtOnceAndTheOwnerIsTold(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'unpaidMode' => 'read_only']);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        $declarationId = $this->stringAt($this->json(), 'id');

        $this->signInOperator();
        $mark = self::mailMark();
        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/reject', ['note' => 'rien reçu']);
        self::assertResponseIsSuccessful();
        self::assertSame('rejected', $this->json()['status']);

        $this->deliverQueued();
        $message = self::mailsSince($mark)[0] ?? null;
        self::assertInstanceOf(MimeEmail::class, $message);
        self::assertSame('owner@twes.local', $message->getTo()[0]->getAddress());

        $this->login('owner@twes.local', 'password-1234');
        $this->getJson($this->subscriptionOf($company));
        self::assertSame('unpaid', $this->json()['stage']);
        self::assertSame('read_only', $this->json()['access']);
        $this->sendJson('PUT', $this->profileOf($company), ['version' => $this->storedVersion('company', $company->getId()->toRfc4122()), 'legalName' => 'Acme SARL']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Rejected, so the way is open to declare again.
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testAPaymentIsDecidedOnceAndOnlyByAnOperator(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30)]);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        $declarationId = $this->stringAt($this->json(), 'id');

        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/confirm', []);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->signInOperator();
        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/confirm', []);
        self::assertResponseIsSuccessful();
        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/reject', []);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['payment_already_decided', []], $this->refusalOf(''), 'a second decision is refused as a whole, with why');
    }

    /** The operator's number of periods is said under its field, as the queue's form shows it. */
    public function testADecisionOutsideThePeriodsTheApiDecidesOnSaysSoUnderItsField(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30)]);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        $declarationId = $this->stringAt($this->json(), 'id');
        $this->signInOperator();

        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/confirm', ['periods' => PaymentDeclarationResource::MAX_PERIODS + 1]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['whole_number_between', ['min' => 1, 'max' => PaymentDeclarationResource::MAX_PERIODS]], $this->refusalOf('periods'));
    }

    /** A payment's notices carry its currency's decimals, so the bell writes its amount as the screen writes amounts. */
    /**
     * A declaration and its decision are stored before their mails are sent: a mail server out of reach then must not
     * turn either answer into a failure after the change was made. Each mail waits for the worker, which tries again.
     */
    public function testAMailServerOutOfReachDelaysThePaymentsMailsNotThePayment(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'unpaidMode' => 'read_only']);
        $this->login('owner@twes.local', 'password-1234');
        $server = $this->mailServerDown();

        $this->postJson($this->paymentsOf($company), $this->payment());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'the payment is declared and said so, whatever the mail server does');
        $declarationId = $this->stringAt($this->json(), 'id');
        self::assertSame(0, $server->refused, 'the declaration sends no mail itself');
        self::assertSame(['op@twes.local'], $this->sentOnceTheServerAnswers($server), 'the operator\'s mail kept for the next try, and sent once');

        $server->down = true;
        $refusedBefore = $server->refused;
        $this->signInOperator();
        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/reject', ['note' => 'rien reçu']);

        self::assertResponseIsSuccessful('the decision is made and said so, whatever the mail server does');
        self::assertSame($refusedBefore, $server->refused, 'the decision sends no mail itself');
        self::assertSame(['owner@twes.local'], $this->sentOnceTheServerAnswers($server), 'the owner\'s mail kept for the next try, and sent once');
    }

    public function testAPaymentsMailsAreQueuedWithTheDeclarationAndTheDecisionThemselves(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'unpaidMode' => 'read_only']);
        $this->login('owner@twes.local', 'password-1234');
        $this->replacePort(PaymentMails::class, self::unwritableQueue());

        $this->postJson($this->paymentsOf($company), $this->payment());

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM payment_declaration WHERE company_id = ?', [$company->getId()->toRfc4122()]), 'a mail that cannot be queued takes the declaration back with it');

        $this->client->enableReboot();
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $declarationId = $this->stringAt($this->json(), 'id');
        $this->signInOperator();
        $this->replacePort(PaymentMails::class, self::unwritableQueue());

        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/reject', ['note' => 'rien reçu']);

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame('declared', $this->em()->getConnection()->fetchOne('SELECT status FROM payment_declaration WHERE id = ?', [$declarationId]), 'nor the decision');
    }

    public function testAPaymentsNotificationsAreToldWithinTheDeclarationAndTheDecisionThemselves(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'unpaidMode' => 'read_only']);
        $this->login('owner@twes.local', 'password-1234');
        $this->inboxDown();

        $this->postJson($this->paymentsOf($company), $this->payment());

        // Refused whole, never « made, answer lost ».
        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM payment_declaration WHERE company_id = ?', [$company->getId()->toRfc4122()]), 'a notification that cannot be written takes the declaration back with it');

        $this->client->enableReboot();
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $declarationId = $this->stringAt($this->json(), 'id');
        $this->signInOperator();
        $this->inboxDown();

        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/reject', ['note' => 'rien reçu']);

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertSame('declared', $this->em()->getConnection()->fetchOne('SELECT status FROM payment_declaration WHERE id = ?', [$declarationId]), 'nor the decision');
    }

    private static function unwritableQueue(): PaymentMails
    {
        return new class implements PaymentMails {
            public function declared(Uuid $declarationId, Uuid $operatorId): void
            {
                throw new \RuntimeException('The queue cannot be written.');
            }

            public function decided(Uuid $declarationId, Uuid $ownerId, ?\DateTimeImmutable $paidThrough): void
            {
                throw new \RuntimeException('The queue cannot be written.');
            }
        };
    }

    public function testADeclarationDecidedBeforeItsMailLeftIsNotMailedToTheOperator(): void
    {
        $company = $this->createCompany('Acme');
        $owner = $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'unpaidMode' => 'read_only']);
        $operator = $this->createUser('other-op@twes.local', 'password-1234', operator: true);
        // Both through the use case in one kernel: the test's in-memory queue is emptied between requests, where the
        // worker's database keeps it, and here the declaration's mail must still wait when the decision is made.
        $payments = static::getContainer()->get(ManagePayments::class);
        $company = $this->em()->find(Company::class, $company->getId());
        self::assertNotNull($company, 're-read after the requests, as the kernel was rebooted');
        $declaration = $payments->declare($company, new DeclaredPayment('600.000', 'TND', PaymentMethod::Cash, self::dayAsDate($company, '-1 day')), $owner->getId());
        $payments->decide($declaration->getId(), false, $operator->getId(), 'rien reçu');
        $mark = self::mailMark();

        $this->deliverQueued();

        $to = $this->addressesSince($mark);
        self::assertSame([], array_values(array_intersect($to, ['op@twes.local', 'other-op@twes.local'])), 'a payment already decided is no longer said to wait');
        self::assertContains('owner@twes.local', $to, 'the decision is still said to the owner');
    }

    /** @return list<string> who the worker mailed once the server answered again, having failed while it did not */
    private function sentOnceTheServerAnswers(MailServerDown $server): array
    {
        try {
            $this->deliverQueued();
            self::fail('the worker could not send it while the server was out of reach');
        } catch (\Throwable $failure) {
            self::assertStringContainsString('smtp:25', $failure->getMessage());
        }
        $server->down = false;
        $mark = self::mailMark();
        $this->deliverQueued();

        return $this->addressesSince($mark);
    }

    /** @return list<string> */
    private function addressesSince(int $mark): array
    {
        $to = array_map(
            static fn (MimeEmail $mail): string => $mail->getTo()[0]->getAddress(),
            array_values(array_filter(self::mailsSince($mark), static fn ($mail): bool => $mail instanceof MimeEmail)),
        );
        sort($to);

        return $to;
    }

    public function testAPaymentsNoticesCarryTheDecimalsOfItsCurrency(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        // The owner reads English, the operator French: each mail is written in its own reader's language.
        $this->em()->getConnection()->executeStatement('UPDATE "user" SET locale = ? WHERE email = ?', ['en', 'owner@twes.local']);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'unpaidMode' => 'read_only', 'price' => '1234.50', 'currency' => 'EUR']);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment(['amount' => '1234.50', 'currency' => 'EUR']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $declarationId = $this->stringAt($this->json(), 'id');
        // French groups thousands with a no-break space and writes a decimal comma; English, a comma and a decimal point.
        $this->deliverQueued();
        $declared = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $declared);
        self::assertSame("Acme a déclaré un règlement de 1\u{a0}234,50 EUR", $declared->getSubject());
        self::assertStringContainsString("Acme a déclaré 1\u{a0}234,50 EUR réglés le", (string) $declared->getHtmlBody());
        $this->signInOperator();
        $mark = self::mailMark();
        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/reject', ['note' => 'rien reçu']);
        self::assertResponseIsSuccessful();
        $this->deliverQueued();
        $rejected = self::mailsSince($mark)[0] ?? null;
        self::assertInstanceOf(MimeEmail::class, $rejected);
        self::assertStringContainsString('Payment of 1,234.50 EUR not confirmed', (string) $rejected->getHtmlBody());
        // The subject names the company, among several an owner may have, and a refusal says what to do next.
        self::assertSame('Your payment for Acme could not be confirmed', $rejected->getSubject());
        self::assertStringContainsString('You may declare another payment.', (string) $rejected->getHtmlBody());
        $decided = json_decode(\is_string($raw = $this->em()->getConnection()->fetchOne('SELECT payload FROM inbox_item WHERE type = ?', ['subscription.payment_decided'])) ? $raw : '', true);
        self::assertIsArray($decided);
        self::assertSame('refused', $decided['decision'] ?? null, 'the bell says which answer it was');
        foreach (['subscription.payment_declared', 'subscription.payment_decided'] as $type) {
            $raw = $this->em()->getConnection()->fetchOne('SELECT payload FROM inbox_item WHERE type = ?', [$type]);
            self::assertIsString($raw, $type);
            $payload = json_decode($raw, true);
            self::assertIsArray($payload, $type);
            self::assertSame(['EUR', 2], [$payload['currency'] ?? null, $payload['scale'] ?? null], $type);
        }
    }

    public function testAConfirmedPaymentsMailWritesItsAmountAsItsReadersLanguageDoes(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->em()->getConnection()->executeStatement('UPDATE "user" SET locale = ? WHERE email = ?', ['en', 'owner@twes.local']);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'price' => '1234.50', 'currency' => 'EUR']);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment(['amount' => '1234.50', 'currency' => 'EUR']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $declarationId = $this->stringAt($this->json(), 'id');

        $this->signInOperator();
        $mark = self::mailMark();
        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/confirm', []);
        self::assertResponseIsSuccessful();
        $this->deliverQueued();
        $confirmed = self::mailsSince($mark)[0] ?? null;
        self::assertInstanceOf(MimeEmail::class, $confirmed);
        self::assertSame('owner@twes.local', $confirmed->getTo()[0]->getAddress());
        self::assertStringContainsString('Payment of 1,234.50 EUR confirmed', (string) $confirmed->getHtmlBody());
        self::assertSame('Your payment for Acme has been confirmed', $confirmed->getSubject());
        $decided = json_decode(\is_string($raw = $this->em()->getConnection()->fetchOne('SELECT payload FROM inbox_item WHERE type = ?', ['subscription.payment_decided'])) ? $raw : '', true);
        self::assertIsArray($decided);
        self::assertSame('confirmed', $decided['decision'] ?? null);
    }

    public function testEachPaymentMailWritesItsDayAndAmountAsItsOwnReaderChose(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->em()->getConnection()->executeStatement('UPDATE "user" SET locale = ? WHERE email = ?', ['en', 'owner@twes.local']);
        // The operator exists before the declaration, which is mailed to every operator; they sign in only to confirm.
        $this->createUser('op@twes.local', 'password-1234', operator: true);
        $this->operatorCreated = true;
        $this->choose('op@twes.local', $company, 'presentation.date-format', 'mdy');
        $this->choose('op@twes.local', $company, 'presentation.number-format', 'comma-dot');
        $this->choose('owner@twes.local', $company, 'presentation.date-format', 'dmy-dots');
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0, 'price' => '1234.50', 'currency' => 'EUR']);
        $this->login('owner@twes.local', 'password-1234');
        $paidOn = $this->day(-1);
        $this->postJson($this->paymentsOf($company), $this->payment(['amount' => '1234.50', 'currency' => 'EUR', 'method' => 'transfer', 'paidOn' => $paidOn]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $declarationId = $this->stringAt($this->json(), 'id');
        $declared = $this->mailTo('op@twes.local');
        self::assertStringContainsString('Acme a déclaré 1,234.50 EUR réglés le '.new \DateTimeImmutable($paidOn)->format('m/d/Y').'.', $declared);
        self::assertStringContainsString("Moyen\u{a0}: virement.", $declared);

        $this->signInOperator();
        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/confirm', []);
        self::assertResponseIsSuccessful();
        $paidUntil = $this->em()->getConnection()->fetchOne('SELECT paid_until FROM subscription WHERE company_id = ?', [$company->getId()->toRfc4122()]);
        self::assertIsString($paidUntil);
        $through = new \DateTimeImmutable($paidUntil);
        $day = $through->setTimezone(new \DateTimeZone($company->getTimezone()))->format('d.m.Y');
        self::assertStringContainsString("Acme is paid through $day.", $this->mailTo('owner@twes.local'));
    }

    /**
     * The decision tells the owner about their company, in its own wording; the declaration tells the platform's
     * operators, whose mails keep the installation's.
     */
    public function testTheOwnersDecisionMailTakesTheCompanysWordingAndTheOperatorsMailDoesNot(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->createUser('op@twes.local', 'password-1234', operator: true);
        $this->operatorCreated = true;
        $texts = static::getContainer()->get(OverrideText::class);
        $texts->override($company, new TextAddress('fr', 'emails', 'payment_decided.confirmed_heading'), 'Merci, %amount% %currency% bien reçus', 0, null);
        $texts->override($company, new TextAddress('fr', 'emails', 'payment_declared.heading'), '%company% dit avoir payé', 0, null);
        $this->subscribe($company, ['paidThrough' => $this->day(-30), 'graceDays' => 0]);
        $this->login('owner@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment(['paidOn' => $this->day(-1)]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $declarationId = $this->stringAt($this->json(), 'id');
        self::assertStringNotContainsString('Acme dit avoir payé', $this->mailTo('op@twes.local'));

        $this->signInOperator();
        $this->postJson('/api/platform/payment-declarations/'.$declarationId.'/confirm', []);
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/Merci, \S.* bien reçus/u', $this->mailTo('owner@twes.local'));
    }

    public function testEveryPaymentMethodIsNamedInEveryMailLanguage(): void
    {
        $translator = static::getContainer()->get(TranslatorInterface::class);
        foreach (PaymentMethod::cases() as $method) {
            foreach (ShippedLanguages::catalogue()->interface() as $language) {
                $key = 'payment_declared.methods.'.$method->value;
                self::assertNotSame($key, $translator->trans($key, [], 'emails', $language), "$method->value in $language");
            }
        }
    }

    public function testACompanyWithoutASubscriptionHasNothingToDeclare(): void
    {
        $company = $this->createCompany('Globex');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->login('owner@twes.local', 'password-1234');

        $this->getJson($this->subscriptionOf($company));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAMemberWhoDoesNotPayTheBillsDeclaresNothing(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->createUser('member@twes.local', 'password-1234', $company, ['invoice.read'], Role::MEMBER);
        $this->subscribe($company, ['paidThrough' => $this->day(-30)]);

        $this->login('member@twes.local', 'password-1234');
        $this->postJson($this->paymentsOf($company), $this->payment());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAPaymentThatCannotBeTrueIsUnprocessable(): void
    {
        $company = $this->createCompany('Acme');
        $this->createUser('owner@twes.local', 'password-1234', $company);
        $this->subscribe($company, ['paidThrough' => $this->day(-30)]);
        $this->login('owner@twes.local', 'password-1234');

        foreach ([
            'amount' => [['amount' => '0'], ['invalid_amount', ['decimals' => 3]]],
            'currency' => [['currency' => 'dinar'], ['invalid_value', []]],
            'method' => [['method' => 'barter'], ['invalid_value', []]],
            'paidOn' => [['paidOn' => '16/09/2026'], ['not_a_date', []]],
            'reference' => [['reference' => str_repeat('R', DeclaredPayment::REFERENCE_MAX + 1)], ['invalid_text', ['max' => DeclaredPayment::REFERENCE_MAX]]],
            'note' => [['note' => str_repeat('n', DeclaredPayment::NOTE_MAX + 1)], ['invalid_text', ['max' => DeclaredPayment::NOTE_MAX]]],
        ] as $field => [$overrides, $refusal]) {
            $this->postJson($this->paymentsOf($company), $this->payment($overrides));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertSame($refusal, $this->refusalOf($field), $field.': said under its field, with why');
        }
    }

    /** @return list<array<string, mixed>> the declarations the company-side answer carries, newest first */
    private function jsonPayments(): array
    {
        $rows = [];
        foreach ($this->arrayAt($this->json(), 'payments') as $row) {
            self::assertIsArray($row);
            $declaration = [];
            foreach ($row as $key => $value) {
                $declaration[(string) $key] = $value;
            }
            $rows[] = $declaration;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function payment(array $overrides = []): array
    {
        return [
            'amount' => '600.000',
            'currency' => 'TND',
            'method' => 'cash',
            'paidOn' => $this->day(-1),
            'reference' => 'REC-12',
            'note' => null,
            ...$overrides,
        ];
    }

    /** @param array<string, mixed> $terms */
    private function subscribe(Company $company, array $terms): void
    {
        $this->signInOperator();
        $this->sendJson('PUT', '/api/platform/companies/'.$company->getId()->toRfc4122().'/subscription', [
            'periodCount' => 1,
            'periodUnit' => 'month',
            'trialEndsOn' => null,
            'paidThrough' => null,
            'price' => null,
            'currency' => null,
            'graceDays' => null,
            'unpaidMode' => null,
            'holdDays' => null,
            'version' => $this->seen($company),
            ...$terms,
        ]);
        self::assertResponseIsSuccessful();
    }

    /** The version of the company's subscription, 0 while it has none: what an operator who just read it sends. */
    private function seen(Company $company): int
    {
        $version = $this->em()->getConnection()->fetchOne('SELECT version FROM subscription WHERE company_id = ?', [$company->getId()->toRfc4122()]);

        if (false === $version) {
            return 0;
        }
        self::assertIsInt($version);

        return $version;
    }

    /** The person's own choice of a presentation key, as « Mon compte » writes it. */
    private function choose(string $email, Company $company, string $key, string $value): void
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id FROM "user" WHERE email = ?', [$email]);
        self::assertIsString($id);
        $id = Uuid::fromString($id);
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company, userId: $id), $key, SettingLevel::User, $value, $id);
    }

    /** The body of the last mail sent to that address, once the worker sent what was queued. */
    private function mailTo(string $address): string
    {
        $this->deliverQueued();
        $found = null;
        foreach (self::getMailerMessages() as $mail) {
            if ($mail instanceof MimeEmail && $address === $mail->getTo()[0]->getAddress()) {
                $found = (string) $mail->getHtmlBody();
            }
        }
        self::assertIsString($found, "a mail went to $address");

        return $found;
    }

    private function signInOperator(): void
    {
        if (!$this->operatorCreated) {
            $this->createUser('op@twes.local', 'password-1234', operator: true);
            $this->operatorCreated = true;
        }
        $this->login('op@twes.local', 'password-1234');
        $this->stepUp('password-1234');
    }

    private function inMonths(int $months): string
    {
        // The company's day: createCompany makes every company of this file Tunisian, and the helper has none at hand.
        return self::heldNow()->setTimezone(new \DateTimeZone('Africa/Tunis'))->modify(\sprintf('+%d months', $months))->format('Y-m-d');
    }

    private function day(int $days): string
    {
        return $this->today()->modify(\sprintf('%+d days', $days))->format('Y-m-d');
    }

    /**
     * The test's own day, read once: a test crossing midnight between the request it sends and what it expects would
     * otherwise compare two days, as one did at 23:00 UTC, midnight in Tunis.
     */
    private function today(): \DateTimeImmutable
    {
        // The company's day: createCompany makes every company of this file Tunisian, and the helper has none at hand
        return $this->today ??= self::heldNow()->setTimezone(new \DateTimeZone('Africa/Tunis'))->modify('today');
    }

    private function subscriptionOf(Company $company): string
    {
        return '/api/companies/'.$company->getId()->toRfc4122().'/subscription';
    }

    private function paymentsOf(Company $company): string
    {
        return $this->subscriptionOf($company).'/payments';
    }

    private function profileOf(Company $company): string
    {
        return '/api/companies/'.$company->getId()->toRfc4122().'/profile';
    }
}
