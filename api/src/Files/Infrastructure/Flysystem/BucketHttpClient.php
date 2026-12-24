<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Infrastructure\Flysystem;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Bounds the wait for a bucket that says nothing, which the S3 client leaves to PHP's own minute, four times over: a
 * request, or the one worker with the mails behind it, waits for each call. Only what is received counts as an answer on
 * its way, so a file being sent up a slow line looks silent until it is whole: it alone keeps the minute.
 */
final class BucketHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    private const float SENDING_SECONDS = 60.0;

    public function __construct(private HttpClientInterface $client, private float $answerSeconds)
    {
    }

    /** @param array<array-key, mixed> $options */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->client->request($method, $url, ['timeout' => 'PUT' === $method ? self::SENDING_SECONDS : $this->answerSeconds] + $options);
    }
}
