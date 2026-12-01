<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Submissions;

use App\Shared\Infrastructure\Doctrine\CommittedWork;
use App\Shared\Infrastructure\Http\RoutedPath;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A write whose work committed and whose answer then failed as it was built (its database lost at that moment, as the
 * chaos run met it) is answered as made, its answer lost: 409 `/problems/submission-unanswered`, which a key's resend
 * answers that case too, never a server error that a person or a screen sends again and makes twice. Made means the
 * request's own work, never a record kept apart before it: a key held says it by its done mark, set inside the work's
 * transaction; a write no key names by its last unit ending on a commit. Only a failure thrown: a server error the API
 * answers on purpose stays its own (the demo's « busy »).
 */
final readonly class AnswerLostAfterCommit
{
    private const string THROWN = '_answer_lost_thrown';

    public function __construct(
        private CommittedWork $committed,
        private ClaimedSubmission $claimed,
        private LoggerInterface $logger,
    ) {
    }

    /** Before every other listener, so a failure an exception listener answers itself is marked too. */
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 2048)]
    public function onException(ExceptionEvent $event): void
    {
        if ($event->isMainRequest()) {
            $event->getRequest()->attributes->set(self::THROWN, true);
        }
    }

    /**
     * Before `SubmissionGuard` keeps the answer, so a key's resend replays it. The response is changed in place: a later
     * listener failing on it as well leaves the kernel sending the response as it held it.
     */
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: 32)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        if (!$event->isMainRequest() || $request->isMethodSafe() || true !== $request->attributes->get(self::THROWN) || !$response->isServerError() || !$this->made()) {
            return;
        }
        $this->logger->error('A write was made and its answer failed ({status}): answered as made, its answer lost: {path}', ['status' => $response->getStatusCode(), 'path' => RoutedPath::of($request)]);
        $response->setStatusCode(Response::HTTP_CONFLICT);
        $response->headers->set('Content-Type', 'application/problem+json');
        $response->headers->remove('Retry-After');
        $response->setContent(json_encode([
            'type' => Submissions::UNANSWERED,
            'title' => Response::$statusTexts[Response::HTTP_CONFLICT],
            'status' => Response::HTTP_CONFLICT,
            'detail' => Submissions::UNANSWERED_DETAIL,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }

    private function made(): bool
    {
        return $this->claimed->holds() ? $this->claimed->made() : $this->committed->endedOnACommit();
    }
}
