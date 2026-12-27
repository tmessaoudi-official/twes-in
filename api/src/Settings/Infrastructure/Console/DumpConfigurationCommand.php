<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Infrastructure\Console;

use App\Settings\Infrastructure\Documentation\ConfigurationTables;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** The tables docs/CONFIGURATION.md carries, printed, or written back between its marks (`make configuration`). */
#[AsCommand(name: 'app:configuration:dump', description: 'Print every setting and installation parameter as tables, or write them back into a guide (--write).')]
final class DumpConfigurationCommand extends Command
{
    public function __construct(private readonly ConfigurationTables $tables)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('write', null, InputOption::VALUE_REQUIRED, 'The guide whose generated parts are written again');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $guide = $input->getOption('write');
        if (!\is_string($guide)) {
            foreach ($this->tables->parts() as $text) {
                $output->writeln($text, OutputInterface::OUTPUT_RAW);
            }

            return Command::SUCCESS;
        }
        $held = is_file($guide) ? file_get_contents($guide) : false;
        if (false === $held) {
            throw new \RuntimeException(\sprintf('%s cannot be read.', $guide));
        }
        $written = $this->tables->writtenInto($held);
        if ($written !== $held && false === file_put_contents($guide, $written)) {
            throw new \RuntimeException(\sprintf('%s cannot be written.', $guide));
        }
        $output->writeln($written === $held ? 'already as the code declares it' : 'written again');

        return Command::SUCCESS;
    }
}
