<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Pdf;

use App\Shared\Application\PdfRenderer;
use App\Shared\Application\PdfRenderingFailed;

/**
 * How long one pass goes on asking a renderer that stopped answering. Each page sent to it is waited for before the next,
 * and the pass holds the one worker meanwhile, the mails and the outbox with it: after a few unanswered in a row the
 * renderer is asked for a blank page. Unanswered too, the pass is over for every company, and the next one asks again;
 * answered, those pages were at fault, and the pass goes on past them, or the oldest of them would end every pass before
 * the documents after them. Such pages are waited for all the same, so a dozen of them ends the pass. A page the renderer
 * refuses is the page's own fault and is not counted; a page it renders starts the count in a row again.
 *
 * The storage the page then goes to is waited for the same way when it is a bucket, and no page is at fault there: a few
 * unanswered in a row end the pass.
 */
final class RendererPatience
{
    /** More than one, since a single page can hang the renderer by itself. */
    private const int UNANSWERED_IN_A_ROW = 3;

    /** Some minutes of waiting in all, well inside the quarter hour between two passes. */
    private const int UNANSWERED_IN_A_PASS = 12;

    private const string BLANK_PAGE = '<!doctype html><html><head><meta charset="utf-8"></head><body></body></html>';

    private int $unanswered = 0;

    private int $unkept = 0;

    private int $unansweredInAll = 0;

    private bool $over = false;

    public function answered(): void
    {
        $this->unanswered = 0;
        $this->unkept = 0;
    }

    public function unanswered(PdfRenderer $renderer): void
    {
        ++$this->unanswered;
        ++$this->unansweredInAll;
        if ($this->unansweredInAll >= self::UNANSWERED_IN_A_PASS) {
            $this->over = true;
        } elseif ($this->unanswered >= self::UNANSWERED_IN_A_ROW) {
            $this->over = !$this->answersABlankPage($renderer);
            $this->unanswered = 0;
        }
    }

    public function storageSilent(): void
    {
        ++$this->unkept;
        ++$this->unansweredInAll;
        $this->over = $this->over || $this->unkept >= self::UNANSWERED_IN_A_ROW || $this->unansweredInAll >= self::UNANSWERED_IN_A_PASS;
    }

    public function isOver(): bool
    {
        return $this->over;
    }

    private function answersABlankPage(PdfRenderer $renderer): bool
    {
        try {
            $renderer->render(self::BLANK_PAGE);
        } catch (PdfRendererSilent) {
            return false;
        } catch (PdfRenderingFailed) {
            return true;
        }

        return true;
    }
}
