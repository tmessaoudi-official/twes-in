<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Settings;

use App\Identity\Application\Account\KeepAccountLanguage;
use App\Identity\Application\Account\PersonalLanguage;
use App\Settings\Application\PresentationSettings;
use App\Settings\Domain\Event\PersonalSettingChanged;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The screen language in force for a person becomes their account's: their own choice, or after going back to the
 * company's, the one their screens now show where they went back. The setting is already committed, so nothing
 * here throws: an account left on its previous language is logged, and the next choice puts it right.
 */
#[AsEventListener(event: PersonalSettingChanged::class, method: 'onChanged')]
final readonly class KeepAccountLanguageOnSettings
{
    public function __construct(private KeepAccountLanguage $keep, private PersonalLanguage $personal, private LoggerInterface $logger)
    {
    }

    public function onChanged(PersonalSettingChanged $event): void
    {
        if (PresentationSettings::LANGUAGE !== $event->key) {
            return;
        }
        try {
            $this->keep->chosen($event->userId, $this->languageNow($event));
        } catch (\Throwable $failure) {
            $this->logger->error('The account {user} kept its language after its person chose another: {failure}.', ['user' => $event->userId->toRfc4122(), 'failure' => $failure->getMessage(), 'exception' => $failure]);
        }
    }

    /**
     * What the account takes, read as the person's choice stands now rather than as the change said it: changes handled
     * out of turn leave the one the person holds. A choice they hold wins; with none, a clearing takes the language it put
     * in force, and a choice cleared since takes nothing, the clearing moving the account when it is handled.
     */
    private function languageNow(PersonalSettingChanged $event): ?string
    {
        $own = $this->personal->ownOf($event->userId);
        if (null !== $own) {
            return $own;
        }

        return null === $event->value && \is_string($event->inForce) ? $event->inForce : null;
    }
}
