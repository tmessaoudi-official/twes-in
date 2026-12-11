<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\Exception;

/**
 * A list was asked to narrow itself by something that is no value of that filter: a status it has not, a day that is not
 * one. Said as `filter_refused` unless a refusal of its own says better, with what the screen needs to say it (a period
 * longer than the operator lets one file cover: `period_longest`, with its days).
 */
final class InvalidFilter extends \InvalidArgumentException
{
    /**
     * @param string                    $why    why the value is refused, as the message says it after its filter
     * @param array<string, int|string> $params
     */
    public function __construct(public readonly string $filter, public readonly string $why, public readonly string $refusal = 'filter_refused', public readonly array $params = [])
    {
        parent::__construct(\sprintf('%s: %s', $filter, $why));
    }

    /**
     * What a worker's job keeps of it, read back by `fromReport` when its file is fetched, so the fetch says the refusal
     * as the ask would have.
     *
     * @return array{filter: string, why: string, refusal: string, params: array<string, int|string>}
     */
    public function report(): array
    {
        return ['filter' => $this->filter, 'why' => $this->why, 'refusal' => $this->refusal, 'params' => $this->params];
    }

    /** @param array<string, mixed> $report */
    public static function fromReport(array $report): self
    {
        $filter = \is_string($report['filter'] ?? null) ? $report['filter'] : '';
        $why = $report['why'] ?? null;
        if (!\is_string($why)) {
            // A job the previous release ended kept the whole message, which names its filter first.
            $message = \is_string($report['message'] ?? null) ? $report['message'] : '';
            $why = str_starts_with($message, $filter.': ') ? substr($message, \strlen($filter) + 2) : $message;
        }
        $params = [];
        foreach (\is_array($report['params'] ?? null) ? $report['params'] : [] as $key => $value) {
            if (\is_string($key) && (\is_int($value) || \is_string($value))) {
                $params[$key] = $value;
            }
        }

        return new self($filter, $why, \is_string($report['refusal'] ?? null) ? $report['refusal'] : 'filter_refused', $params);
    }
}
