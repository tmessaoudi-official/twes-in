<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Infrastructure\Scheduler;

use App\Files\Application\FileStorage;
use App\Files\Infrastructure\Doctrine\StoredBytes;
use App\Shared\Application\Storage\StorageSilent;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Removes the bytes under each company's folder that no file row names, once written longer ago than
 * app.files.unnamed_removed_after: a write cut short between its bytes and its row (a process killed, a disk that
 * filled) leaves them, nobody can open them, and nothing else would ever remove them. Bytes a row names stay whatever
 * their age, a deleted record's included while it may be undone. A company removed whole may have left bytes too, its
 * storage failing once its rows were gone: its folder is read as any other. One company failing leaves the others to be
 * read, and one file the storage keeps leaves the others to be removed; a storage that does not answer ends the pass, each
 * file being waited for in turn.
 */
#[AsPeriodicTask(frequency: self::EVERY)]
final readonly class RemoveUnnamedBytesEveryHour
{
    /** How often it runs: the data check counts it in, reporting only what it should already have removed. */
    public const string EVERY = '1 hour';

    public function __construct(
        private StoredBytes $bytes,
        private FileStorage $storage,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire(param: UnnamedBytesBounds::REMOVED_AFTER)] private string $removedAfter,
    ) {
    }

    public function __invoke(): void
    {
        $before = $this->clock->now()->sub(new \DateInterval($this->removedAfter));
        foreach ([...$this->bytes->companies(), ...$this->bytes->removedCompanies()] as $company) {
            try {
                $removed = 0;
                $refused = [];
                foreach ($this->bytes->of($company)['unnamed'] as $key => $written) {
                    if ($written < $before) {
                        try {
                            $this->storage->delete($key);
                            ++$removed;
                        } catch (StorageSilent $silent) {
                            throw $silent;
                        } catch (\Throwable $failure) {
                            $refused[] = $failure;
                        }
                    }
                }
                if ([] !== $refused) {
                    $this->logger->error('The storage refused to remove {count} stored files no file row names in company {company}: {reason}', ['count' => \count($refused), 'company' => $company->toRfc4122(), 'reason' => $refused[0]->getMessage(), 'exception' => $refused[0]]);
                }
                if ($removed > 0) {
                    $this->logger->info('Removed {count} stored files no file row names in company {company}', ['count' => $removed, 'company' => $company->toRfc4122()]);
                }
            } catch (StorageSilent $silent) {
                $this->logger->error('The storage stopped answering: the stored files no file row names wait for the next pass: {reason}', ['reason' => $silent->getMessage(), 'exception' => $silent]);

                return;
            } catch (\Throwable $failure) {
                $this->logger->error('Stored files no file row names could not be removed in company {company}: {reason}', ['company' => $company->toRfc4122(), 'reason' => $failure->getMessage(), 'exception' => $failure]);
            }
        }
    }
}
