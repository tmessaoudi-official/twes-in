<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Audit\Infrastructure\Console;

use App\Audit\Application\JournalValues;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The journal's history is never rewritten by a migration, which every installation would run unasked: the values its
 * entries kept from before it held names only are forgotten by the developer alone, from the console of the migrate
 * service, the one holding the schema owner's address (docs/RUNBOOK.md « Forget the journal's old values »). A backup is
 * taken first, its label named here, as nothing else takes them back; they are counted, and the count typed back.
 */
#[AsCommand(name: 'app:audit:forget-values', description: 'Make "erased" every address, phone, IBAN or name the journal kept from before it held names only, after a labelled backup.')]
final class ForgetJournalValuesCommand extends Command
{
    /** A pgBackRest backup's label: a full one, or a differential or incremental one resting on it. */
    private const string LABEL = '/^\d{8}-\d{6}F(_\d{8}-\d{6}[DI])?$/D';

    public function __construct(private readonly JournalValues $journal)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('backup-label', null, InputOption::VALUE_REQUIRED, 'The label of the backup taken just before, which takes the values back')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what would be forgotten, and change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $held = $this->journal->held();
        $counted = \sprintf('%d value%s in %d entr%s', $held['values'], 1 === $held['values'] ? '' : 's', $held['entries'], 1 === $held['entries'] ? 'y' : 'ies');
        if (0 === $held['values']) {
            $io->success('The journal holds no value from before it held names only: nothing to forget.');

            return Command::SUCCESS;
        }
        if (true === $input->getOption('dry-run')) {
            $io->note(\sprintf('%s would become "erased". Nothing was changed.', $counted));

            return Command::SUCCESS;
        }

        $label = $input->getOption('backup-label');
        if (!\is_string($label) || 1 !== preg_match(self::LABEL, $label)) {
            $io->error('Take a backup first, as nothing else takes these values back: `twes-backup before-update` in the backup service prints its label; name it with --backup-label. Nothing was changed.');

            return Command::INVALID;
        }
        if (!$input->isInteractive()) {
            $io->error('The count is typed back, so this runs with its input, from a terminal. Nothing was changed.');

            return Command::INVALID;
        }
        if ((string) $held['values'] !== $io->ask(\sprintf('%s become "erased"; backup %s takes them back. Type %d to go on', $counted, $label, $held['values']))) {
            $io->error('The count typed is not the one counted: nothing was changed.');

            return Command::FAILURE;
        }

        $forgotten = $this->journal->forget();
        $io->success(\sprintf('%d value%s in %d entr%s became "erased"; backup %s takes them back.', $forgotten['values'], 1 === $forgotten['values'] ? '' : 's', $forgotten['entries'], 1 === $forgotten['entries'] ? 'y' : 'ies', $label));

        return Command::SUCCESS;
    }
}
