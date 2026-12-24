<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Pdf;

/**
 * How long one pass goes on asking a renderer that stopped answering. Each page sent to it is waited for before the next,
 * and the pass holds the one worker meanwhile, the mails and the outbox with it: after a few unanswered in a row the pass
 * is over for every company, and the next one asks again. A page the renderer refuses is the page's own fault and is not
 * counted; a page it renders starts the count again.
 */
final class RendererPatience
{
    /** More than one, since a single page can hang the renderer by itself. */
    private const int UNANSWERED_IN_A_ROW = 3;

    private int $unanswered = 0;

    public function answered(): void
    {
        $this->unanswered = 0;
    }

    public function unanswered(): void
    {
        ++$this->unanswered;
    }

    public function isOver(): bool
    {
        return $this->unanswered >= self::UNANSWERED_IN_A_ROW;
    }
}
