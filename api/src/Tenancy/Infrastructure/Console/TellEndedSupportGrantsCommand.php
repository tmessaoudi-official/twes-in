<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Console;

use App\Tenancy\Application\Support\TellGrantsEndedByTheInstallation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Tells the companies whose support access an update taken back ended (`scripts/onprem/lib/end-named-grants.sql`).
 * `infra/api/docker-entrypoint.sh` runs it at every start; each grant is told once.
 */
#[AsCommand(name: 'app:support-access:tell-ended', description: 'Tell the companies whose support access the installation ended (idempotent).')]
final class TellEndedSupportGrantsCommand extends Command
{
    public function __construct(private readonly TellGrantsEndedByTheInstallation $grants)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $told = $this->grants->tell();
        if ($told > 0) {
            $output->writeln(\sprintf('Told the companies of %d support grant%s the installation ended.', $told, 1 === $told ? '' : 's'));
        }

        return Command::SUCCESS;
    }
}
