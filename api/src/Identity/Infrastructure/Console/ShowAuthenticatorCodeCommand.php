<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Identity\Application\TotpCodes;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The code an authenticator holding a secret shows now: the seeded operator's in development (`make operator-code`)
 * and the staging check's own account. A command rather than a snippet of PHP in a shell string, so the suite runs it
 * and a change to the codes' class reaches it, where a snippet went on calling what the class no longer took.
 *
 * A code is spent once per step and lives what is left of it: `--min-left` waits for the next step when this one ends
 * too soon to type the code, `--next-step` always waits for a step no code was taken in yet.
 */
#[AsCommand(name: 'app:mfa:code', description: 'Print the code an authenticator holding this secret shows now.')]
final class ShowAuthenticatorCodeCommand extends Command
{
    /** The authenticators' step, RFC 6238's default, which `OtphpTotpCodes` uses. */
    private const int STEP = 30;

    public function __construct(private readonly TotpCodes $codes, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('secret', InputArgument::REQUIRED, 'The authenticator\'s secret, in base 32')
            ->addOption('min-left', null, InputOption::VALUE_REQUIRED, 'Wait for the next code when this one lives fewer seconds (0 to 30)', '0')
            ->addOption('next-step', null, InputOption::VALUE_NONE, 'Wait for a step no code was taken in yet')
            ->addOption('say-left', null, InputOption::VALUE_NONE, 'Say how many seconds the code lives');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $secret = $input->getArgument('secret');
        $minLeft = filter_var($input->getOption('min-left'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::STEP]]);
        if (!\is_string($secret) || '' === $secret || !\is_int($minLeft)) {
            $errors->writeln(\sprintf('Give the secret, and --min-left as whole seconds from 0 to %d.', self::STEP));

            return Command::INVALID;
        }

        $left = $this->leftInStep();
        if (true === $input->getOption('next-step') || $left < $minLeft) {
            $errors->writeln(\sprintf('waiting %ds for the next code', $left));
            $this->clock->sleep($left);
            $left = $this->leftInStep();
        }

        $code = $this->codes->codeAt($secret, $this->clock->now());
        $output->writeln(true === $input->getOption('say-left') ? \sprintf('%s  (valid %ds)', $code, $left) : $code);

        return Command::SUCCESS;
    }

    private function leftInStep(): int
    {
        return self::STEP - $this->clock->now()->getTimestamp() % self::STEP;
    }
}
