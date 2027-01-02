<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Identity\Domain\ValueObject\Email;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\ValueObject\InvitationToken;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\Signal;
use App\Tests\Concurrency\Support\Steps\AnswerAnInvitation;
use App\Tests\Functional\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An invitation answered while it is taken back ends one way: whichever came first stands, and the other is refused.
 * Whoever answers, withdraws or replaces it holds its row and judges it again (`InvitationRepository::locked…`).
 */
final class InvitationRaceTest extends ApiTestCase
{
    private Company $company;
    private string $ownerId;
    private string $email;
    private string $invitationId;
    private InvitationToken $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Race '.bin2hex(random_bytes(6)));
        $owner = new Role(Role::OWNER, ['*'], $this->company, self::heldNow());
        $admin = new Role(Role::ADMIN, ['user.read', 'user.write'], $this->company, self::heldNow());
        $this->em()->persist($owner);
        $this->em()->persist($admin);
        $this->em()->persist(new Role(Role::MEMBER, ['user.read'], $this->company, self::heldNow()));
        $user = $this->createUser('owner-'.bin2hex(random_bytes(6)).'@twes.local', 'password-1234');
        $this->em()->persist(new Membership($user, $this->company, $owner, self::heldNow()));
        $this->ownerId = $user->getId()->toRfc4122();
        $this->email = 'joiner-'.bin2hex(random_bytes(6)).'@twes.local';
        $this->token = InvitationToken::generate();
        $invitation = new Invitation($this->company, Email::fromString($this->email), $admin, $this->token, self::heldNow(), new \DateInterval('P7D'), $user);
        $this->em()->persist($invitation);
        $this->em()->flush();
        $this->invitationId = $invitation->getId()->toRfc4122();
    }

    /** @return iterable<string, array{string, string, string, list<string>}> the first act, the second, what refuses it, and the roles then held beside the owner's */
    public static function acts(): iterable
    {
        yield 'taken back, then accepted' => ['withdraw', 'accept', 'InvitationNotUsable', []];
        yield 'sent again for another role, then accepted' => ['replace', 'accept', 'InvitationNotUsable', []];
        yield 'accepted, then taken back' => ['accept', 'withdraw', 'InvitationNotFound', [Role::ADMIN]];
        yield 'accepted, then sent again' => ['accept', 'replace', 'AlreadyAMember', [Role::ADMIN]];
        yield 'accepted twice' => ['accept', 'accept', 'InvitationNotUsable', [Role::ADMIN]];
    }

    /** @param list<string> $joined */
    #[DataProvider('acts')]
    public function testAnInvitationMetByTwoActsAtOnceEndsAsTheFirstLeftIt(string $first, string $second, string $refused, array $joined): void
    {
        $outcomes = Race::run(AnswerAnInvitation::class, 2, [
            'company' => $this->company->getId()->toRfc4122(), 'signal' => Signal::draw(), 'acts' => [$first, $second], 'owner' => $this->ownerId,
            'invitation' => $this->invitationId, 'tokens' => [$this->token->raw, $this->token->raw], 'email' => $this->email, 'password' => 'a-long-enough-password-'.bin2hex(random_bytes(6)),
        ]);

        $said = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame([Outcome::OK, Outcome::ERROR], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $said);
        self::assertStringContainsString($refused, $outcomes[1]->message, $said);
        $connection = $this->em()->getConnection();
        $company = $this->company->getId()->toRfc4122();
        self::assertSame($joined, $connection->fetchFirstColumn('SELECT r.name FROM membership m JOIN role r ON r.id = m.role_id WHERE m.company_id = ? AND r.name <> ?', [$company, Role::OWNER]), 'who joined, and as what');
        self::assertSame('replace' === $first ? 1 : 0, Rows::int($connection->fetchOne('SELECT count(*) FROM invitation WHERE company_id = ? AND accepted_at IS NULL', [$company])), 'the invitations still open');
    }

    /** A company with no member has no row the two could wait for each other on: the second replaces the first all the same. */
    public function testAnAddressInvitedTwiceAtOnceIntoACompanyWithNoMemberKeepsOneInvitation(): void
    {
        $company = Company::pending('Empty '.bin2hex(random_bytes(6)), 'TN', 'TND', 'fr', 'Africa/Tunis', self::heldNow());
        $this->em()->persist($company);
        if (null === $this->em()->getRepository(Role::class)->findOneBy(['name' => Role::OWNER, 'company' => null])) {
            $this->em()->persist(new Role(Role::OWNER, ['*'], $company, self::heldNow()));
        }
        $operator = $this->createUser('op-'.bin2hex(random_bytes(6)).'@twes.local', 'password-1234', operator: true);
        $this->em()->flush();

        $outcomes = Race::run(AnswerAnInvitation::class, 2, [
            'company' => $company->getId()->toRfc4122(), 'signal' => Signal::draw(), 'acts' => ['first', 'first'], 'owner' => $operator->getId()->toRfc4122(),
            'invitation' => '', 'tokens' => ['', ''], 'email' => 'first-'.bin2hex(random_bytes(6)).'@twes.local', 'password' => '',
        ]);

        $said = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame([Outcome::OK, Outcome::OK], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $said);
        self::assertSame(1, Rows::int($this->em()->getConnection()->fetchOne('SELECT count(*) FROM invitation WHERE company_id = ? AND accepted_at IS NULL', [$company->getId()->toRfc4122()])), 'the invitations still open');
    }

    /** @return iterable<string, array{bool}> whether the two hold the same link */
    public static function ownerLinks(): iterable
    {
        yield 'the same link, opened twice' => [true];
        yield 'two links, sent to two addresses' => [false];
    }

    /** A company waiting for its first owner, whose row the join holds: it opens once, for one owner. */
    #[DataProvider('ownerLinks')]
    public function testAWaitingCompanyJoinedByTwoFirstOwnersAtOnceGetsOne(bool $sameLink): void
    {
        $company = Company::pending('Waiting '.bin2hex(random_bytes(6)), 'TN', 'TND', 'fr', 'Africa/Tunis', self::heldNow());
        $this->em()->persist($company);
        $role = new Role(Role::OWNER, ['*'], $company, self::heldNow());
        $this->em()->persist($role);
        $operator = $this->createUser('op-'.bin2hex(random_bytes(6)).'@twes.local', 'password-1234', operator: true);
        $tokens = $sent = [];
        foreach ($sameLink ? [0] : [0, 1] as $ignored) {
            $token = InvitationToken::generate();
            $invitation = new Invitation($company, Email::fromString('first-'.bin2hex(random_bytes(6)).'@twes.local'), $role, $token, self::heldNow(), new \DateInterval('P7D'), $operator);
            $this->em()->persist($invitation);
            $tokens[] = $token->raw;
            $sent[] = $invitation->getId()->toRfc4122();
        }
        $this->em()->flush();

        $outcomes = Race::run(AnswerAnInvitation::class, 2, [
            'company' => $company->getId()->toRfc4122(), 'signal' => Signal::draw(), 'acts' => ['accept', 'accept'], 'owner' => $operator->getId()->toRfc4122(),
            'invitation' => $sent[0], 'tokens' => [$tokens[0], $tokens[1] ?? $tokens[0]], 'email' => '', 'password' => 'a-long-enough-password-'.bin2hex(random_bytes(6)),
        ]);

        $said = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame([Outcome::OK, Outcome::ERROR], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $said);
        self::assertStringContainsString('InvitationNotUsable', $outcomes[1]->message, $said);
        $connection = $this->em()->getConnection();
        $id = $company->getId()->toRfc4122();
        self::assertSame([Role::OWNER], $connection->fetchFirstColumn('SELECT r.name FROM membership m JOIN role r ON r.id = m.role_id WHERE m.company_id = ?', [$id]), 'one owner joined');
        self::assertSame(Company::STATUS_ACTIVE, $connection->fetchOne('SELECT status FROM company WHERE id = ?', [$id]), 'and the company is open');
        self::assertSame(1, Rows::int($connection->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'invitation.accepted' AND company_id = ?", [$id])), 'joined once');
    }
}
