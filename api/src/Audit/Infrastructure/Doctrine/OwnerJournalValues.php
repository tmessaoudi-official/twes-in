<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Audit\Infrastructure\Doctrine;

use App\Audit\Application\JournalValues;
use App\Audit\Application\NamesOnly;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * On the schema owner's connection, as the application's role may not rewrite the journal; only the migrate service
 * holds the owner's address, so the command runs there. The database finds the entries whose text holds such a key, a
 * page at a time in the order of their ids; NamesOnly, the canon the journal is written by, says which keys hold a value.
 * Each is set to "erased" by its own path, so nothing else of an entry is written again: a number keeps its scale, a
 * word naming a field in a list stays.
 */
final readonly class OwnerJournalValues implements JournalValues
{
    private const string ERASED = 'erased';
    private const string BEFORE_EVERY_ID = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.owner_connection')] private Connection $owner,
        private int $page = 500,
    ) {
    }

    public function held(): array
    {
        return $this->walk(false);
    }

    public function forget(): array
    {
        return $this->owner->transactional(fn (): array => $this->walk(true));
    }

    /** @return array{entries: int, values: int} */
    private function walk(bool $erase): array
    {
        // A key as jsonb writes it out: a value merely containing the word is escaped, and is then read by NamesOnly anyway.
        $key = '"('.implode('|', NamesOnly::HELD_BY_THE_RECORD).')": ';
        $entries = 0;
        $values = 0;
        $after = self::BEFORE_EVERY_ID;
        do {
            $rows = $this->owner->fetchAllAssociative(
                'SELECT id, changes::text AS changes FROM audit_log WHERE id > ? AND changes::text ~ ? ORDER BY id LIMIT '.$this->page,
                [$after, $key],
            );
            foreach ($rows as $row) {
                $after = Rows::text($row['id']);
                $changes = json_decode(Rows::text($row['changes']), true, 512, \JSON_THROW_ON_ERROR);
                if (!\is_array($changes)) {
                    continue;
                }
                $paths = array_values(array_filter(
                    NamesOnly::heldAt($changes),
                    static fn (array $path): bool => !\in_array(self::at($changes, $path), [null, self::ERASED], true),
                ));
                if ([] === $paths) {
                    continue;
                }
                ++$entries;
                $values += \count($paths);
                if ($erase) {
                    foreach ($paths as $path) {
                        $this->owner->executeStatement(
                            'UPDATE audit_log SET changes = jsonb_set(changes, ARRAY['.implode(', ', array_fill(0, \count($path), '?')).']::text[], ?::jsonb) WHERE id = ?',
                            [...$path, json_encode(self::ERASED, \JSON_THROW_ON_ERROR), $after],
                        );
                    }
                }
            }
        } while (\count($rows) === $this->page);

        return ['entries' => $entries, 'values' => $values];
    }

    /**
     * @param array<array-key, mixed> $changes
     * @param list<string>            $path
     */
    private static function at(array $changes, array $path): mixed
    {
        $value = $changes;
        foreach ($path as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
