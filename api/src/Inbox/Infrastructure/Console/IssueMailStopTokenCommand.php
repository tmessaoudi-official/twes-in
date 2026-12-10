<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Infrastructure\Console;

use App\Inbox\Application\MailStop;
use App\Inbox\Application\MailStopTokens;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The token a mail's stop link would carry for an account and a kind of mail, signed with the keys the API holds now:
 * the staging check proves with it that a key rotation refuses the older links and takes the newer. A command rather
 * than a snippet of PHP in a shell string, so the suite runs it and the signer's own key ring is the one used, where a
 * snippet built the signer by hand and went on passing one key after the signer took a ring.
 */
#[AsCommand(name: 'app:mail-stop:token', description: 'Print the token a mail\'s stop link carries for an account and a kind of mail.')]
final class IssueMailStopTokenCommand extends Command
{
    public function __construct(private readonly MailStopTokens $tokens)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('account', InputArgument::REQUIRED, 'The account\'s id')
            ->addArgument('kind', InputArgument::REQUIRED, 'The kind of mail the link stops')
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'The company the mail is told for; none for a mail told without one');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $account = $input->getArgument('account');
        $kind = $input->getArgument('kind');
        $company = $input->getOption('company');
        if (!\is_string($account) || !Uuid::isValid($account) || !\is_string($kind) || '' === $kind
            || (null !== $company && (!\is_string($company) || !Uuid::isValid($company)))) {
            $errors->writeln('Give the account\'s id, the kind of mail, and --company as an id when the mail is told for one.');

            return Command::INVALID;
        }

        $output->writeln($this->tokens->issue(new MailStop(
            Uuid::fromString($account),
            null === $company ? null : Uuid::fromString($company),
            $kind,
        )));

        return Command::SUCCESS;
    }
}
