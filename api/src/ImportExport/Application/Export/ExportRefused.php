<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

/**
 * What a made file cannot be made of (`DeclaresMadeFile`), said with its reason for the page to word: on the parameter it
 * names, or on the whole request when `$field` is null. Asking again would meet it again.
 */
final class ExportRefused extends \DomainException
{
    /**
     * @param array<string, int|string> $params
     * @param array<string, mixed>|null $answer the whole answer, where the file's own screen reads a shape of its own
     *                                          (the TEJ declaration lists the payments holding it back), said as it is
     */
    public function __construct(
        public readonly ?string $field,
        string $message,
        public readonly string $reason,
        public readonly array $params = [],
        ?\Throwable $previous = null,
        public readonly ?array $answer = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * What a job keeps of it, read back by `fromReport` when its file is fetched.
     *
     * @return array{field: ?string, message: string, reason: string, params: array<string, int|string>, answer: array<string, mixed>|null}
     */
    public function report(): array
    {
        return ['field' => $this->field, 'message' => $this->getMessage(), 'reason' => $this->reason, 'params' => $this->params, 'answer' => $this->answer];
    }

    /** @param array<string, mixed> $report */
    public static function fromReport(array $report): self
    {
        $params = [];
        foreach (\is_array($report['params'] ?? null) ? $report['params'] : [] as $key => $value) {
            if (\is_string($key) && (\is_int($value) || \is_string($value))) {
                $params[$key] = $value;
            }
        }

        return new self(
            \is_string($report['field'] ?? null) ? $report['field'] : null,
            \is_string($report['message'] ?? null) ? $report['message'] : '',
            \is_string($report['reason'] ?? null) ? $report['reason'] : 'invalid_value',
            $params,
            null,
            self::answerIn($report['answer'] ?? null),
        );
    }

    /** @return array<string, mixed>|null */
    private static function answerIn(mixed $answer): ?array
    {
        // count: an answer this application wrote on its own job, read back
        if (!\is_array($answer)) {
            return null;
        }
        $kept = [];
        foreach ($answer as $key => $value) {
            if (\is_string($key)) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }
}
