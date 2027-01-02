<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Inbox;

use App\Inbox\Application\NotificationKind;
use App\Inbox\Application\NotificationKinds;
use App\Inbox\Application\NotificationReach;
use App\Inbox\Application\NotificationReachSettings;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Who is told what happens to the company is the company's choice for each such kind, both ways: a kind with a reach and
 * no setting would throw at its first publish, and a setting no kind reads would be a choice that changes nothing. Each
 * starts where the kind has always been told, so an update moves nobody's bell.
 */
final class NotificationReachesTest extends KernelTestCase
{
    public function testEveryKindWithAReachIsAChoiceOfTheCompanyStartingFromItsDeclaredReach(): void
    {
        $kinds = static::getContainer()->get(NotificationKinds::class)->withReach();
        self::assertGreaterThanOrEqual(13, \count($kinds), 'the kinds with a reach were read');

        $settings = [];
        foreach (new NotificationReachSettings()->settings() as $definition) {
            $settings[$definition->key] = $definition;
        }

        $expected = [];
        foreach ($kinds as $kind) {
            $expected[NotificationReachSettings::PREFIX.$kind->type] = $kind;
        }
        ksort($expected);
        ksort($settings);
        self::assertSame(array_keys($expected), array_keys($settings), 'one setting per kind with a reach, and none other');

        $cases = \array_map(static fn (NotificationReach $reach): string => $reach->value, NotificationReach::cases());
        foreach ($expected as $key => $kind) {
            $definition = $settings[$key];
            self::assertInstanceOf(SettingDefinition::class, $definition);
            self::assertInstanceOf(NotificationKind::class, $kind);
            self::assertSame(SettingType::Enum, $definition->type, $key);
            self::assertSame($kind->reach?->value, $definition->default, $key.' starts where the kind has always been told');
            self::assertSame($cases, $definition->choices, $key);
            self::assertSame([SettingLevel::Company], $definition->overridableAt, $key.' is the company\'s choice, never a person\'s');
            self::assertSame('settings.notifications.reach.'.str_replace('.', '_', $kind->type), $definition->labelKey, $key);
        }
    }
}
