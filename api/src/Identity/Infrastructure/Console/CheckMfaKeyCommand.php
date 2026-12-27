<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Console;

use App\Identity\Application\SecretCipher;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Whether the stored authenticator secrets open with this installation's APP_MFA_KEY, asked by `twes recover` once a lost
 * computer's database is back and before its migrations run: a key kept from before a rotation leaves nobody with an
 * authenticator able to sign in, and only their first try would say it. The two columns are read as rows, as the owner:
 * the schema is still the one the backup was made on, which the entity of a later release may not fit.
 */
#[AsCommand(name: 'app:keys:check-mfa', description: 'Whether every stored authenticator secret opens with the current APP_MFA_KEY (run as the owner; changes nothing).')]
final class CheckMfaKeyCommand extends Command
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.owner_connection')] private readonly Connection $owner,
        private readonly SecretCipher $cipher,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $sealed = Rows::texts($this->owner->fetchFirstColumn('SELECT totp_secret FROM "user" WHERE totp_secret IS NOT NULL UNION ALL SELECT totp_replacement_secret FROM "user" WHERE totp_replacement_secret IS NOT NULL'));
        $closed = 0;
        foreach ($sealed as $secret) {
            try {
                $this->cipher->decrypt($secret);
            } catch (\RuntimeException) {
                ++$closed;
            }
        }
        if ($closed > 0) {
            $io->error(\sprintf('%d of %d authenticator secrets do not open with this APP_MFA_KEY: it is not the key they were sealed under.', $closed, \count($sealed)));

            return Command::FAILURE;
        }
        $io->success(\sprintf('Every authenticator secret opens with this APP_MFA_KEY (%d stored).', \count($sealed)));

        return Command::SUCCESS;
    }
}
