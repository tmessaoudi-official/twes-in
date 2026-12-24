<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Texts\Domain\Service;

use App\Texts\Domain\ValueObject\TextAddress;
use App\Texts\Domain\ValueObject\TextSyntax;

/**
 * Where a text of the API stands now that a release moved it: its file is the code's, so its move is written here, where
 * a screen's key names its file by itself.
 */
final class MovedTexts
{
    /** The file it left => the file it is in now, and what its key begins with there. */
    public const array API = [
        'roles' => ['emails', 'roles.'],
    ];

    private function __construct()
    {
    }

    /** The text's address now, null for one no release moved. */
    public static function now(TextAddress $address): ?TextAddress
    {
        $moved = self::API[$address->domain] ?? null;

        return null === $moved ? null : new TextAddress($address->language, $moved[0], $moved[1].$address->key);
    }

    /** The address in the file it left of a text that stands at this one now. */
    public static function before(TextAddress $address, string $domain): TextAddress
    {
        $key = TextSyntax::Screen === $address->syntax() ? $address->key : substr($address->key, \strlen(self::API[$domain][1] ?? ''));

        return new TextAddress($address->language, $domain, $key);
    }

    /** @return list<TextAddress> the addresses a text of the API that stands at this one now has left */
    public static function left(TextAddress $address): array
    {
        $left = [];
        foreach (self::API as $domain => [$to, $prefix]) {
            if ($to === $address->domain && str_starts_with($address->key, $prefix)) {
                $left[] = self::before($address, $domain);
            }
        }

        return $left;
    }
}
