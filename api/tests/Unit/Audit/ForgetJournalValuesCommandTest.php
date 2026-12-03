<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Audit;

use App\Audit\Infrastructure\Console\ForgetJournalValuesCommand;
use App\Tests\Support\CountedJournalValues;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Old journal entries written before the journal held names only are rewritten by the developer alone: after a labelled
 * backup, which takes them back, counted first, and the count typed back. Anything short of that changes nothing.
 */
final class ForgetJournalValuesCommandTest extends TestCase
{
    private const string LABEL = '20261115-210000F';

    public function testTheValuesAreForgottenAfterALabelledBackupAndTheCountTypedBack(): void
    {
        $journal = self::journal(entries: 3, values: 4);
        $tester = new CommandTester(new ForgetJournalValuesCommand($journal));
        $tester->setInputs(['4']);

        $status = $tester->execute(['--backup-label' => self::LABEL]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame(1, $journal->forgotten);
        self::assertStringContainsString('4 values in 3 entries', $tester->getDisplay());
        self::assertStringContainsString(self::LABEL, $tester->getDisplay(), 'the backup that takes them back is named');
    }

    public function testADryRunCountsAndChangesNothing(): void
    {
        $journal = self::journal(entries: 3, values: 4);
        $tester = new CommandTester(new ForgetJournalValuesCommand($journal));

        $status = $tester->execute(['--dry-run' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame(0, $journal->forgotten);
        self::assertStringContainsString('4 values in 3 entries', $tester->getDisplay());
    }

    public function testNothingIsChangedWithoutALabelledBackup(): void
    {
        foreach ([[], ['--backup-label' => ''], ['--backup-label' => 'latest'], ['--backup-label' => '20261115-210000D'], ['--backup-label' => self::LABEL."\nx"]] as $options) {
            $journal = self::journal(entries: 3, values: 4);
            $tester = new CommandTester(new ForgetJournalValuesCommand($journal));
            $tester->setInputs(['4']);

            $status = $tester->execute($options);

            self::assertSame(Command::INVALID, $status, json_encode($options, \JSON_THROW_ON_ERROR));
            self::assertSame(0, $journal->forgotten);
            self::assertStringContainsString('twes-backup before-update', $tester->getDisplay(), 'it says how to take one');
        }
    }

    public function testADifferentialBackupOfAFullOneIsALabelToo(): void
    {
        $journal = self::journal(entries: 1, values: 1);
        $tester = new CommandTester(new ForgetJournalValuesCommand($journal));
        $tester->setInputs(['1']);

        self::assertSame(Command::SUCCESS, $tester->execute(['--backup-label' => '20261115-210000F_20261115-220000D']), $tester->getDisplay());
        self::assertSame(1, $journal->forgotten);
    }

    public function testTheCountIsTypedBackOrNothingIsChanged(): void
    {
        $journal = self::journal(entries: 3, values: 4);
        $tester = new CommandTester(new ForgetJournalValuesCommand($journal));
        $tester->setInputs(['3']);

        self::assertSame(Command::FAILURE, $tester->execute(['--backup-label' => self::LABEL]));
        self::assertSame(0, $journal->forgotten);

        $quiet = new CommandTester(new ForgetJournalValuesCommand($journal));
        self::assertSame(Command::INVALID, $quiet->execute(['--backup-label' => self::LABEL], ['interactive' => false]), 'without its input nobody types the count');
        self::assertSame(0, $journal->forgotten);
    }

    public function testAJournalHoldingNothingAsksNothing(): void
    {
        $journal = self::journal(entries: 0, values: 0);
        $tester = new CommandTester(new ForgetJournalValuesCommand($journal));

        self::assertSame(Command::SUCCESS, $tester->execute(['--backup-label' => self::LABEL], ['interactive' => false]), $tester->getDisplay());
        self::assertSame(0, $journal->forgotten);
        self::assertStringContainsString('holds no value', $tester->getDisplay());
    }

    private static function journal(int $entries, int $values): CountedJournalValues
    {
        return new CountedJournalValues($entries, $values);
    }
}
