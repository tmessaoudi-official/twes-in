<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpKernel\Event\KernelEvent;

/**
 * Failures a functional case plans for its next request, each thrown once: before the controller runs, when nothing is
 * made yet; while the answer is built once the work committed, as a database lost at that moment makes it fail; and late
 * on that error's answer as well, as releasing the submission's claim does with the database gone. Declared in the test
 * container only, as a listener, since Symfony 8.2 refuses a listener added to its compiled dispatcher.
 */
final class FailingAnswers
{
    private ?\Throwable $beforeTheWork = null;
    private ?\Throwable $whileAnswering = null;
    private ?\Throwable $late = null;

    public function failBeforeTheWork(\Throwable $failure): void
    {
        $this->beforeTheWork = $failure;
    }

    public function failWhileAnswering(\Throwable $failure, ?\Throwable $late = null): void
    {
        $this->whileAnswering = $failure;
        $this->late = $late;
    }

    // Each on the person's own request alone: the error's page is drawn by a request of its own inside it.
    public function onController(KernelEvent $event): void
    {
        if ($event->isMainRequest()) {
            self::spend($this->beforeTheWork);
        }
    }

    public function onResponseEarly(KernelEvent $event): void
    {
        if ($event->isMainRequest()) {
            self::spend($this->whileAnswering);
        }
    }

    public function onResponseLate(KernelEvent $event): void
    {
        // The late failure waits for the error's own answer: the first answer, which failed early, never reaches it.
        if ($event->isMainRequest() && null === $this->whileAnswering) {
            self::spend($this->late);
        }
    }

    /** @param-out null $planned */
    private static function spend(?\Throwable &$planned): void
    {
        $failure = $planned;
        $planned = null;
        if (null !== $failure) {
            throw $failure;
        }
    }
}
