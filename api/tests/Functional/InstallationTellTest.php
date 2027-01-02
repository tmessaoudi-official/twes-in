<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Identity\Domain\Repository\UserRepository;
use App\Inbox\Application\MailedApart;
use App\Inbox\Application\NotificationAudience;
use App\Inbox\Application\NotificationKinds;
use App\Inbox\Application\NotificationReach;
use App\Inbox\Domain\Repository\InboxRepository;
use App\Installation\Application\TellInstallation;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Company\DemoCompanies;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * What a shop's installation script (scripts/onprem/twes) tells the application about itself: a release out goes to
 * each company's owners, who decide when it is applied; what went wrong goes to the platform's operators, who mend it.
 * The script mails its own alerts too, since the application may be the one down; here they reach the bell.
 */
final class InstallationTellTest extends ApiTestCase
{
    use MakesSandboxes;

    private const string PASSWORD = 'password-1234';

    public function testAReleaseOutIsToldToEachCompanysOwnersAndToNobodyElseNotEvenADemoVisitor(): void
    {
        $shop = $this->createCompany('Quincaillerie');
        $other = $this->createCompany('Atelier');
        $owner = $this->createUser('owner@shop.test', self::PASSWORD, $shop);
        $this->createUser('clerk@shop.test', self::PASSWORD, $shop, ['company.read'], Role::MEMBER);
        $second = $this->createUser('owner@atelier.test', self::PASSWORD, $other);
        $this->createUser('operator@twes.local', self::PASSWORD, operator: true);
        // A visitor trying the demo owns a sandbox's company and decides nothing about the installation.
        $this->readySandbox('TN');
        $this->em()->flush();

        $tester = $this->tell('installation.update_available', 'version=v2026.10.21.1', 'previous=v2026.10.20.1');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $told = $this->told('installation.update_available');
        self::assertEqualsCanonicalizing([
            [$owner->getId()->toRfc4122(), $shop->getId()->toRfc4122()],
            [$second->getId()->toRfc4122(), $other->getId()->toRfc4122()],
        ], \array_map(static fn (array $row): array => [$row['recipient_id'], $row['company_id']], $told));
        self::assertSame(['version' => 'v2026.10.21.1', 'previous' => 'v2026.10.20.1'], json_decode($this->stringAt($told[0], 'payload'), true));
    }

    /** The script tells a line again until it is taken: one told to half of the companies would ring twice for them. */
    public function testALineIsToldToEveryoneOrToNobody(): void
    {
        foreach (['Quincaillerie' => 'owner@shop.test', 'Atelier' => 'owner@atelier.test'] as $name => $email) {
            $this->createUser($email, self::PASSWORD, $this->createCompany($name));
        }
        $services = static::getContainer();
        $bell = $services->get(Notifications::class);
        $failing = new class($bell) implements Notifications {
            private int $told = 0;

            public function __construct(private readonly Notifications $bell)
            {
            }

            public function publish(Notification $notification): void
            {
                if (++$this->told > 1) {
                    throw new \RuntimeException('The database went away.');
                }
                $this->bell->publish($notification);
            }
        };
        $tell = new TellInstallation($services->get(UserRepository::class), $services->get(CompanyRepository::class), $failing, $services->get(DemoCompanies::class), $services->get(Transactions::class));

        try {
            $tell->handle('installation.security_updated', ['version=v2026.10.21.1', 'previous=v2026.10.20.1']);
            self::fail('The second company was told.');
        } catch (\RuntimeException) {
        }

        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM inbox_item'));
    }

    public function testWhatWentWrongIsToldToTheOperatorsAndToNoCompany(): void
    {
        $shop = $this->createCompany('Quincaillerie');
        $this->createUser('owner@shop.test', self::PASSWORD, $shop);
        $operator = $this->createUser('operator@twes.local', self::PASSWORD, operator: true);

        $cases = [
            ['installation.rolled_back', ['version=v2026.10.21.1', 'previous=v2026.10.20.1', 'label=20261021-090000F_20261021-093000D']],
            ['installation.update_failed', ['version=v2026.10.21.1', 'previous=-', 'label=-']],
            ['installation.unhealthy', ['check=database,worker']],
            ['installation.unhealthy', ['check=api (502)']],
            ['installation.backup_failed', ['step=copy']],
            ['installation.backup_failed', ['version=v2026.10.21.1', 'step=before-update']],
            ['installation.backup_stopped', ['step=due']],
            ['installation.update_refused', ['version=v2026.10.22.1']],
            ['installation.update_behind', ['version=v2026.10.22.1', 'running=v2026.10.21.1']],
            ['installation.clock_off', ['seconds=95']],
        ];
        foreach ($cases as [$kind, $parameters]) {
            $tester = $this->tell($kind, ...$parameters);
            self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $kind.': '.$tester->getDisplay());
        }

        $rows = $this->em()->getConnection()->fetchAllAssociative("SELECT recipient_id, company_id, type, payload FROM inbox_item WHERE type LIKE 'installation.%' ORDER BY type");
        self::assertCount(\count($cases), $rows);
        foreach ($rows as $row) {
            self::assertSame($operator->getId()->toRfc4122(), $row['recipient_id']);
            self::assertNull($row['company_id']);
        }
        self::assertContains(['check' => 'api (502)'], \array_map(fn (array $row): mixed => json_decode($this->stringAt($row, 'payload'), true), $rows));
    }

    /** A line the script could not have meant is refused whole, so nothing half-said reaches anyone. */
    public function testAnUnknownKindOrAParameterItDoesNotTakeIsRefusedAndTellsNobody(): void
    {
        $this->createUser('operator@twes.local', self::PASSWORD, operator: true);

        foreach ([
            ['installation.reboot'],
            ['data.check_failed', 'check=x'],
            ['installation.unhealthy'],
            ['installation.unhealthy', 'check=database', 'version=v1'],
            ['installation.unhealthy', 'check'],
            ['installation.unhealthy', 'check='],
            ['installation.unhealthy', "check=database\nworker"],
            ['installation.unhealthy', 'check=<b>database</b>'],
            ['installation.unhealthy', 'check='.str_repeat('a', 121)],
            ['installation.backup_stopped', 'step=due', 'step=copy'],
            ['installation.update_refused'],
            ['installation.update_behind', 'version=v2026.10.22.1'],
            ['installation.clock_off'],
            ['installation.clock_off', 'seconds=95', 'from=192.168.1.20'],
        ] as $line) {
            $tester = $this->tell(...$line);
            self::assertSame(Command::INVALID, $tester->getStatusCode(), implode(' ', $line).' '.$tester->getDisplay());
        }
        self::assertSame([], $this->em()->getConnection()->fetchFirstColumn("SELECT type FROM inbox_item WHERE type LIKE 'installation.%' OR type = 'data.check_failed'"));
    }

    /** A phone saved the old address: whoever hands phones out at the shop, its owners, and the operators learn the new one. */
    public function testAMovedAddressIsToldToEachCompanysOwnersAndToTheOperatorsButNotToADemoVisitor(): void
    {
        $shop = $this->createCompany('Quincaillerie');
        $owner = $this->createUser('owner@shop.test', self::PASSWORD, $shop);
        $this->createUser('clerk@shop.test', self::PASSWORD, $shop, ['company.read'], Role::MEMBER);
        $operator = $this->createUser('operator@twes.local', self::PASSWORD, operator: true);
        $this->readySandbox('TN');
        $this->em()->flush();

        $tester = $this->tell('installation.address_moved', 'from=192.168.1.20', 'to=192.168.1.42');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $told = $this->told('installation.address_moved');
        self::assertEqualsCanonicalizing([
            [$owner->getId()->toRfc4122(), $shop->getId()->toRfc4122()],
            [$operator->getId()->toRfc4122(), null],
        ], \array_map(static fn (array $row): array => [$row['recipient_id'], $row['company_id']], $told));
        self::assertSame(['from' => '192.168.1.20', 'to' => '192.168.1.42'], json_decode($this->stringAt($told[0], 'payload'), true));

        $refused = $this->tell('installation.address_moved', 'from=192.168.1.42', 'to=https://evil.example/x');
        self::assertSame(Command::INVALID, $refused->getStatusCode(), $refused->getDisplay());
    }

    /**
     * A release mending a security defect is applied at the shop's next tick, outside the window its owners chose: they
     * are told, and mailed, which no other installation kind is here, since they did not pick that moment; the
     * operators are told too. A demo visitor decides nothing here and hears nothing.
     */
    public function testASecurityReleaseAppliedIsToldAndMailedToEachCompanysOwnersAndToldToTheOperators(): void
    {
        $shop = $this->createCompany('Quincaillerie');
        $owner = $this->createUser('owner@shop.test', self::PASSWORD, $shop);
        $this->createUser('clerk@shop.test', self::PASSWORD, $shop, ['company.read'], Role::MEMBER);
        $operator = $this->createUser('operator@twes.local', self::PASSWORD, operator: true);
        $this->readySandbox('TN');
        $this->em()->flush();

        $tester = $this->tell('installation.security_updated', 'version=v2026.10.21.1', 'previous=v2026.10.20.1');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $told = $this->told('installation.security_updated');
        self::assertEqualsCanonicalizing([
            [$owner->getId()->toRfc4122(), $shop->getId()->toRfc4122()],
            [$operator->getId()->toRfc4122(), null],
        ], \array_map(static fn (array $row): array => [$row['recipient_id'], $row['company_id']], $told));
        self::assertSame(['version' => 'v2026.10.21.1', 'previous' => 'v2026.10.20.1'], json_decode($this->stringAt($told[0], 'payload'), true));

        self::assertGreaterThan(0, $this->deliverQueued());
        $toOwner = array_values(array_filter(self::getMailerMessages(), static fn (RawMessage $mail): bool => $mail instanceof Email
            && \in_array('owner@shop.test', \array_map(static fn ($address): string => $address->getAddress(), $mail->getTo()), true)));
        self::assertCount(1, $toOwner);
        $body = (string) $toOwner[0]->getHtmlBody();
        self::assertStringContainsString('v2026.10.21.1', $body);
        self::assertStringContainsString('sécurité', $body);
        self::assertStringNotContainsString('notification.', $body);

        $refused = $this->tell('installation.security_updated', 'version=v2026.10.21.1');
        self::assertSame(Command::INVALID, $refused->getStatusCode(), $refused->getDisplay());
    }

    /**
     * Each kind an operator is told, they may silence: a release and an address told to the companies' owners as well, in
     * the bell alone, since only the owners are mailed one.
     */
    public function testAnOperatorMayChooseHowEachKindToldToThemIsTold(): void
    {
        $operator = $this->createUser('operator@twes.local', self::PASSWORD, operator: true);
        $told = [];
        foreach (['security_updated' => ['version=v2', 'previous=v1'], 'address_moved' => ['from=192.168.1.20', 'to=192.168.1.42'], 'unhealthy' => ['check=api']] as $name => $line) {
            self::assertSame(Command::SUCCESS, $this->tell('installation.'.$name, ...$line)->getStatusCode(), $name);
            self::assertCount(1, $this->told('installation.'.$name), $name);
            $told[] = 'installation.'.$name;
        }
        self::assertSame([], array_filter($this->deliveredMails(), static fn (Email $mail): bool => 'operator@twes.local' === $mail->getTo()[0]->getAddress()));

        $this->login('operator@twes.local', self::PASSWORD);
        $this->getJson('/api/me/notification-preferences');
        $offered = [];
        foreach ($this->arrayAt($this->json(), 'preferences') as $choice) {
            self::assertIsArray($choice);
            self::assertNull($choice['companyId']);
            self::assertIsString($choice['type']);
            $offered[$choice['type']] = [$choice['bell'], $choice['mailed'], $choice['mailedApart']];
        }
        self::assertSame([true, false, 'none'], $offered['installation.security_updated'] ?? null, 'the bell alone');
        self::assertSame([true, false, 'none'], $offered['installation.address_moved'] ?? null);
        self::assertArrayNotHasKey('installation.update_available', $offered, 'told to the owners alone');
        foreach ($told as $type) {
            $this->sendJson('PUT', '/api/me/notification-preferences', ['companyId' => null, 'type' => $type, 'bell' => false, 'email' => false]);
            self::assertResponseStatusCodeSame(204, $type);
        }
        self::assertSame(0, static::getContainer()->get(InboxRepository::class)->unreadCountFor($operator->getId()));
    }

    /** The bell's preferences offer each kind to whom it is told; none but a security release is mailed here, the script mails on its own. */
    public function testTheKindsAreDeclaredForTheirAudienceAndMailedByTheScriptAlone(): void
    {
        $kinds = static::getContainer()->get(NotificationKinds::class);
        $release = $kinds->get('installation.update_available');
        self::assertNotNull($release);
        self::assertSame(NotificationAudience::Company, $release->audience);
        self::assertSame(NotificationReach::Owners, $release->reach);
        self::assertFalse($release->mailed);
        $moved = $kinds->get('installation.address_moved');
        self::assertNotNull($moved);
        self::assertSame(NotificationAudience::Company, $moved->audience);
        self::assertSame(NotificationReach::Owners, $moved->reach);
        self::assertFalse($moved->mailed);
        $security = $kinds->get('installation.security_updated');
        self::assertNotNull($security);
        self::assertSame(NotificationAudience::Company, $security->audience);
        self::assertSame(NotificationReach::Owners, $security->reach);
        self::assertTrue($security->mailed, 'the owners did not choose the moment a security release is applied: they are mailed it');
        foreach (['rolled_back', 'update_failed', 'update_refused', 'update_behind', 'unhealthy', 'backup_failed', 'backup_stopped', 'clock_off'] as $name) {
            $kind = $kinds->get('installation.'.$name);
            self::assertNotNull($kind, $name);
            self::assertSame(NotificationAudience::Platform, $kind->audience, $name);
            self::assertFalse($kind->mailed, $name);
        }
    }

    /**
     * Where the e-mail switch would be, « Mon compte › Notifications » says how each installation kind reaches its reader
     * instead, and that follows the script: a kind it raises with `alert` is mailed to the installation's alert address,
     * one it only `tell`s is not mailed at all. The owners never read that address, so theirs say no mail.
     */
    public function testEachInstallationKindSaysHowTheScriptMailsIt(): void
    {
        $script = file_get_contents(\dirname(__DIR__, 3).'/scripts/onprem/twes');
        self::assertIsString($script);
        // A call is the verb as a word of its own, so mail_alert, which mails no kind, is not one.
        self::assertGreaterThanOrEqual(15, preg_match_all('/(?<![\w-])(alert|tell) (installation\.[a-z_]+)\b/', $script, $calls, \PREG_SET_ORDER), 'the script\'s calls are no longer found');
        $verbs = [];
        foreach ($calls as [, $verb, $type]) {
            $verbs[$type][$verb] = true;
        }

        $kinds = static::getContainer()->get(NotificationKinds::class);
        $read = 0;
        foreach ($kinds->all() as $kind) {
            if (!str_starts_with($kind->type, 'installation.')) {
                continue;
            }
            ++$read;
            $said = array_keys($verbs[$kind->type] ?? []);
            self::assertCount(1, $said, $kind->type.' is raised by alert or by tell, once a way');
            $verb = $said[0] ?? self::fail($kind->type.' is raised by neither');
            if ($kind->mailed) {
                self::assertNull($kind->apart, $kind->type);
                continue;
            }
            $expected = NotificationAudience::Platform === $kind->audience && 'alert' === $verb ? MailedApart::AlertAddress : MailedApart::None;
            self::assertSame($expected, $kind->apart, $kind->type);
        }
        self::assertGreaterThanOrEqual(11, $read);
    }

    /** @return list<Email> what the queue sends once delivered */
    private function deliveredMails(): array
    {
        $this->deliverQueued();

        return array_values(array_filter(self::getMailerMessages(), static fn (RawMessage $mail): bool => $mail instanceof Email));
    }

    private function tell(string ...$line): ApplicationTester
    {
        $this->em()->clear();
        $application = new Application(self::$kernel ?? self::fail('No kernel.'));
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $tester = new ApplicationTester($application);
        $kind = array_shift($line);
        $tester->run(['command' => 'app:installation:tell', 'kind' => $kind, 'parameters' => $line, '--no-interaction' => true]);

        return $tester;
    }

    /** @return list<array<string, mixed>> */
    private function told(string $type): array
    {
        return $this->em()->getConnection()->fetchAllAssociative('SELECT recipient_id, company_id, payload FROM inbox_item WHERE type = ?', [$type]);
    }
}
