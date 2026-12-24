<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\StepUp;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use Symfony\Component\Uid\Uuid;

/**
 * What an API Platform write on the step-up list asks before it runs (docs/SPEC.md § 7: the company's bank details, a
 * member added or removed, a role changed, the company's second-factor requirement turned off): a stolen session
 * changing the IBAN so customers pay the attacker is the attack the list exists for. A processor asks it last, after
 * the company and the permission, so who may not act at all is answered as before rather than told to prove who they
 * are. The refusal is a violation of the request as a whole whose reason says so, as the other refusals of these
 * resources are, and the screen asks for the password or a passkey and tries again.
 */
final readonly class RecentProof
{
    public const string REQUIRED = 'step_up_required';

    public function __construct(private ConfirmStepUp $stepUp)
    {
    }

    /** @throws ValidationException a 403, when this sign-in has not proved who is at the screen in the last few minutes */
    public function demand(Uuid $userId): void
    {
        if (!$this->stepUp->isRecent($userId)) {
            throw DomainRule::denied(self::REQUIRED.': confirm the password or a passkey again before this change.', self::REQUIRED);
        }
    }
}
