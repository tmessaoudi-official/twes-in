<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\DataFixtures\Scale;

use App\DataFixtures\CapturingInvitationMailer;
use App\DataFixtures\DemoCompanies;
use App\DataFixtures\ImmediateInvitationMail;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\ValueObject\Email;
use App\Tenancy\Application\Company\ReviseCompanyProfile;
use App\Tenancy\Application\Invitation\AcceptInvitation;
use App\Tenancy\Application\Invitation\AcceptRequest;
use App\Tenancy\Application\Invitation\InviteRequest;
use App\Tenancy\Application\Invitation\InviteToCompany;
use App\Tenancy\Application\Seed\SeedPlatform;
use App\Tenancy\Application\Seed\SeedRequest;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Uid\Uuid;

/**
 * The other shape of a large installation: many small companies beside each other, each with an owner of its own, made
 * through the use cases that make a real one. `ScaleGenerator` grows one company; this one grows how many there are, so
 * the load script (scripts/stress/load.sh) can have people of different companies at work at once.
 */
#[When('dev')]
#[When('test')]
#[AsCommand(name: 'app:scale:companies', description: 'Make small companies up to a number, each with an owner of its own (a scale or test database only).')]
final class MakeSmallCompaniesCommand extends Command
{
    /** Emptied after this many: every flush compares every entity the manager holds. */
    private const int BATCH = 20;

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly CompanyRepository $companies,
        private readonly UserRepository $users,
        private readonly SeedPlatform $seed,
        private readonly ReviseCompanyProfile $profiles,
        private readonly InviteToCompany $invitations,
        private readonly AcceptInvitation $acceptances,
        private readonly CapturingInvitationMailer $mailed,
        private readonly ImmediateInvitationMail $mailNow,
    ) {
        parent::__construct();
    }

    /** The company of that place in the row, from 1. */
    public static function nameOf(int $place): string
    {
        return \sprintf('Commerce %04d', $place);
    }

    /** Its owner's address; the password is every development account's, DemoCompanies::TESTER_PASSWORD. */
    public static function ownerOf(int $place): string
    {
        return \sprintf('commerce-%04d@twes.local', $place);
    }

    protected function configure(): void
    {
        $this->addOption('companies', null, InputOption::VALUE_REQUIRED, 'How many small companies the database should hold', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $wanted = $input->getOption('companies');
        if (!\is_string($wanted) || 1 !== preg_match('/^[1-9]\d{0,3}$/D', $wanted)) {
            $io->error('--companies takes a whole number, from 1 to 9999.');

            return Command::FAILURE;
        }
        try {
            ScaleGenerator::refuseUnlessScaleDatabase($this->connection->getDatabase() ?? '');
        } catch (\RuntimeException $refusal) {
            $io->error($refusal->getMessage());

            return Command::FAILURE;
        }
        $operator = $this->users->ofEmail(Email::fromString(DemoCompanies::OPERATOR));
        if (null === $operator) {
            $io->error(\sprintf('%s does not exist yet: run app:seed first.', DemoCompanies::OPERATOR));

            return Command::FAILURE;
        }
        $operatorId = $operator->getId();

        $made = 0;
        for ($place = 1; $place <= (int) $wanted; ++$place) {
            $made += $this->make($place, $operatorId) ? 1 : 0;
            if (0 === $place % self::BATCH) {
                $this->entityManager->clear();
            }
        }
        $io->success(\sprintf('%d small companies made, %s wanted.', $made, $wanted));

        return Command::SUCCESS;
    }

    /** A company there already keeps what it holds; one whose owner a stopped run never made is given them. */
    private function make(int $place, Uuid $operatorId): bool
    {
        $owner = self::ownerOf($place);
        if (null !== $this->users->ofEmail(Email::fromString($owner))) {
            return false;
        }
        $name = self::nameOf($place);
        $this->seed->seed(new SeedRequest(DemoCompanies::OPERATOR, null, 'Operator', $name, 'TN', 'TND', 'fr', 'Africa/Tunis')); // language-literal: made-up companies of a development base
        $company = $this->companies->ofName($name) ?? throw new \LogicException("$name was seeded a moment ago.");
        $companyId = $company->getId();
        // What an invoice must say of its seller, without which none is issued.
        $this->profiles->handle($company, new CompanyProfile(
            legalName: $name,
            identifiers: ['matricule_fiscal' => \sprintf('%07dA/A/M/000', 2_000_000 + $place)],
            addressLine1: "$place, rue du Marché",
            city: 'Tunis',
        ), $operatorId);
        $this->mailNow->during(fn () => $this->invitations->handle(new InviteRequest($companyId, $owner, 'owner'), $operatorId));
        $this->acceptances->handle(new AcceptRequest($this->mailed->tokenFor($owner), "Commerce $place", DemoCompanies::TESTER_PASSWORD));

        return true;
    }
}
