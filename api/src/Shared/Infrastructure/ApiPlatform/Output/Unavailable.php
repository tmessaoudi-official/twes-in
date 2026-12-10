<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\ApiPlatform\Output;

use ApiPlatform\Validator\Exception\ValidationException;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * A part of the installation this request needed did not do its work (the PDF renderer, a file to prepare), while the
 * API itself answered: 503 with a Retry-After, and the reason as a refusal of the whole request, read as every refusal
 * is. A gateway answering for a restarting API names no reason, so a screen tells the two apart: this one is said in its
 * own words, never as the server out of reach.
 */
final class Unavailable extends ValidationException
{
    /** The PDF, its preview or its Factur-X could not be made: the renderer failed or did not answer in time. */
    public const string RENDERER = 'renderer_unavailable';
    /** A file the answer needed (an export, a template, a file read) could not be prepared. */
    public const string FILE = 'file_unprepared';

    public function __construct(string $message, string $reason, private readonly int $retryAfter = 30, ?\Throwable $previous = null)
    {
        parent::__construct(new ConstraintViolationList([DomainRule::violation(DomainRule::WHOLE_REQUEST, $message, $reason)]), previous: $previous);
        $this->setStatus(503);
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return ['Retry-After' => (string) $this->retryAfter];
    }
}
