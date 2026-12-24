<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application;

use App\Shared\Application\Pass\OldestFirst;
use PHPUnit\Framework\TestCase;

final class OldestFirstTest extends TestCase
{
    public function testMoreFailingThanARunTakesKeepNoneOfTheOthersWaiting(): void
    {
        [$tried, $left] = $this->ran(most: 2, waiting: range(1, 8), failing: [1, 2, 3, 5]);

        self::assertSame([1, 2, 3, 4, 5, 6], $tried, 'each once, past those that failed, until two are done');
        self::assertSame([1, 2, 3, 5, 7, 8], $left);
    }

    public function testItEndsWithTheListWhateverFails(): void
    {
        self::assertSame([[1, 2, 3], [1, 2, 3]], $this->ran(most: 2, waiting: [1, 2, 3], failing: [1, 2, 3]));
        self::assertSame([[1, 2], []], $this->ran(most: 5, waiting: [1, 2], failing: []));
        self::assertSame([[], []], $this->ran(most: 5, waiting: [], failing: []));
    }

    /**
     * @param list<int> $waiting
     * @param list<int> $failing
     *
     * @return array{list<int>, list<int>} those tried, in order, and those still waiting
     */
    private function ran(int $most, array $waiting, array $failing): array
    {
        $list = new \ArrayObject($waiting);
        $tried = [];
        OldestFirst::upTo(
            $most,
            static fn (int $limit, int $past): array => \array_slice(array_values($list->getArrayCopy()), $past, $limit),
            static function (int $item) use ($list, &$tried, $failing): bool {
                $tried[] = $item;
                if (\in_array($item, $failing, true)) {
                    return false;
                }
                $list->exchangeArray(array_diff($list->getArrayCopy(), [$item]));

                return true;
            },
        );

        return [$tried, array_values($list->getArrayCopy())];
    }
}
