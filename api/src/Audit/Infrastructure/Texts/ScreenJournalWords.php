<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Audit\Infrastructure\Texts;

use App\Audit\Application\JournalWords;
use App\Audit\Application\SaidInJournal;
use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Application\ScreenWords;
use App\Texts\Application\ShippedTexts;

/** Reads the journal page's own texts: its `activity` part, and the two words for an author without a name. */
final readonly class ScreenJournalWords implements JournalWords
{
    private const string PART = 'screen:activity';
    private const string ACTIONS = 'activity.actions.';
    private const string KINDS = 'activity.kinds.';
    private const string NOBODY = 'activity.nobody';
    private const string DELETED_ACCOUNT = 'activity.deleted_account';

    public function __construct(private ShippedTexts $shipped, private ScreenWords $words)
    {
    }

    public function saying(Company $company, string $language, string $typed): SaidInJournal
    {
        $wanted = TypedText::folded($typed);
        if ('' === $wanted) {
            return new SaidInJournal();
        }
        $say = $this->words->of($company, $language, self::PART);
        $actions = $kinds = [];
        foreach (array_keys($this->shipped->texts($language, self::PART)) as $key) {
            if (!self::holds($say($key), $wanted)) {
                continue;
            }
            if (str_starts_with($key, self::ACTIONS)) {
                $actions[] = substr($key, \strlen(self::ACTIONS));
            } elseif (str_starts_with($key, self::KINDS)) {
                $kinds[] = substr($key, \strlen(self::KINDS));
            }
        }
        $author = $this->words->of($company, $language, 'screen');

        return new SaidInJournal($actions, $kinds, self::holds($author(self::NOBODY), $wanted), self::holds($author(self::DELETED_ACCOUNT), $wanted));
    }

    private static function holds(?string $said, string $wanted): bool
    {
        return null !== $said && str_contains(TypedText::folded($said), $wanted);
    }
}
