<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Inbox;

use App\Inbox\Application\NotificationKind;
use App\Inbox\Application\NotificationKinds;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The bell knows exactly the kinds the API tells, both ways: a kind it does not know reads « Nouvelle notification », and
 * one it knows that nothing tells is a sentence nobody will ever read.
 */
final class NotificationTypesOnScreenTest extends KernelTestCase
{
    private const string TYPES = __DIR__.'/../../../../web/src/app/notifications/notifications-types.ts';

    public function testTheBellKnowsEveryKindTheApiTellsAndNoOther(): void
    {
        $source = (string) file_get_contents(self::TYPES);
        if (1 !== preg_match('/KNOWN_NOTIFICATION_TYPES = \[(.*?)\] as const/s', $source, $list)) {
            self::fail('KNOWN_NOTIFICATION_TYPES was not found in '.self::TYPES);
        }
        preg_match_all("/'([a-z_]+\\.[a-z_.]+)'/", $list[1], $known);
        $onScreen = $known[1];
        sort($onScreen);
        self::assertGreaterThan(30, \count($onScreen), 'the list was read');

        $told = \array_map(static fn (NotificationKind $kind): string => $kind->type, static::getContainer()->get(NotificationKinds::class)->all());
        sort($told);

        self::assertSame([], array_values(array_diff($told, $onScreen)), 'told by the API, unknown to the bell');
        self::assertSame([], array_values(array_diff($onScreen, $told)), 'known to the bell, told by nothing');
    }

    /** The mail picks its sentence by the same word as the bell, from the same list: one says « refusé » only if both do. */
    public function testTheMailAndTheBellPickASentenceByTheSameWord(): void
    {
        $source = (string) file_get_contents(self::TYPES);
        preg_match_all("/variant: \\{ field: '(\\w+)', values: \\[([^\\]]*)\\] \\}/", $source, $variants, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
        $onScreen = [];
        foreach ($variants as $variant) {
            // The record a variant belongs to is the last one opened before it.
            preg_match_all("/\\[\\s*'([a-z_]+\\.[a-z_.]+)',\\s*\\{/", substr($source, 0, $variant[0][1]), $records);
            $type = end($records[1]);
            self::assertIsString($type, 'a variant outside any record');
            preg_match_all("/'(\\w+)'/", $variant[2][0], $values);
            $onScreen[$type] = [$variant[1][0], $values[1]];
        }
        self::assertNotEmpty($onScreen, 'the variants were read');

        $told = [];
        foreach (static::getContainer()->get(NotificationKinds::class)->all() as $kind) {
            if (null !== $kind->variant) {
                $told[$kind->type] = [$kind->variant->field, $kind->variant->values];
            }
        }
        ksort($onScreen);
        ksort($told);
        self::assertSame($onScreen, $told);
    }
}
