<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Pass;

/**
 * A run over a waiting list too long for one go: it takes at most so many, the oldest first, and an item leaves the list
 * once done. One that fails stays at its head, so the run reads on past those that failed rather than stop at a full
 * page of them, which would keep every later item waiting for as long as they fail.
 */
final class OldestFirst
{
    /**
     * @template T
     *
     * @param int                             $most how many the run does; those that fail do not count
     * @param \Closure(int, int): iterable<T> $read at most so many of the list as it stands, past so many at its head
     * @param \Closure(T): bool               $do   whether it was done, and so left the list
     */
    public static function upTo(int $most, \Closure $read, \Closure $do): void
    {
        $failed = 0;
        for ($left = $most; $left > 0;) {
            $page = $read($left, $failed);
            $any = false;
            foreach ($page as $item) {
                $any = true;
                if ($do($item)) {
                    --$left;
                } else {
                    ++$failed;
                }
            }
            if (!$any) {
                return;
            }
        }
    }
}
