<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure;

use App\Identity\Application\Account\KeepAccountLanguage;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Identity\Infrastructure\Settings\KeepAccountLanguageOnSettings;
use App\Settings\Domain\Event\PersonalSettingChanged;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\FixedPersonalLanguage;
use App\Tests\Support\InMemoryUsers;
use App\Tests\Support\ShippedLanguages;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class KeepAccountLanguageOnSettingsTest extends TestCase
{
    /** Only the screen language is the account's: another preference whose value happens to name a language is not. */
    public function testOnlyTheScreenLanguageMovesTheAccount(): void
    {
        [$user, $own, $listener] = $this->account('fr');

        $listener->onChanged(new PersonalSettingChanged($user->getId(), 'presentation.date-format', 'en'));
        self::assertSame('fr', $user->getLocale());

        $own->chosen = 'en';
        $listener->onChanged(new PersonalSettingChanged($user->getId(), 'presentation.language', 'en'));
        self::assertSame('en', $user->getLocale());
    }

    /** Going back to the company's language moves the account to the language now in force there. */
    public function testGoingBackTakesTheLanguageInForce(): void
    {
        [$user, , $listener] = $this->account('ar');

        $listener->onChanged(new PersonalSettingChanged($user->getId(), 'presentation.language', null, 'fr'));

        self::assertSame('fr', $user->getLocale());
    }

    /**
     * Two choices handled in the other order than they were made (a retry, a worker taking them out of turn): the
     * account keeps the one the person holds now, never the older one handled last.
     */
    public function testAnOlderChoiceHandledLastLeavesTheOneThePersonHolds(): void
    {
        [$user, $own, $listener] = $this->account('fr');
        $own->chosen = 'ar';

        $listener->onChanged(new PersonalSettingChanged($user->getId(), 'presentation.language', 'ar'));
        $listener->onChanged(new PersonalSettingChanged($user->getId(), 'presentation.language', 'en'));

        self::assertSame('ar', $user->getLocale());
    }

    /** A choice the person has since cleared, handled after the clearing, leaves the language the clearing put in force. */
    public function testAChoiceHandledAfterItsClearingLeavesTheLanguageInForce(): void
    {
        [$user, , $listener] = $this->account('ar');

        $listener->onChanged(new PersonalSettingChanged($user->getId(), 'presentation.language', null, 'fr'));
        $listener->onChanged(new PersonalSettingChanged($user->getId(), 'presentation.language', 'en'));

        self::assertSame('fr', $user->getLocale());
    }

    /** A clearing handled after a later choice leaves that choice. */
    public function testAClearingHandledAfterALaterChoiceLeavesTheChoice(): void
    {
        [$user, $own, $listener] = $this->account('fr');
        $own->chosen = 'ar';

        $listener->onChanged(new PersonalSettingChanged($user->getId(), 'presentation.language', 'ar'));
        $listener->onChanged(new PersonalSettingChanged($user->getId(), 'presentation.language', null, 'fr'));

        self::assertSame('ar', $user->getLocale());
    }

    /** @return array{User, FixedPersonalLanguage, KeepAccountLanguageOnSettings} */
    private function account(string $locale): array
    {
        $users = new InMemoryUsers();
        $user = new User(Email::fromString('someone@twes.local'), 'Someone', $locale, new \DateTimeImmutable());
        $users->save($user);
        $own = new FixedPersonalLanguage();

        return [$user, $own, new KeepAccountLanguageOnSettings(new KeepAccountLanguage($users, new FakeTransactions(), ShippedLanguages::catalogue(), new MockClock()), $own, new NullLogger())];
    }
}
