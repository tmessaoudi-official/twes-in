<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Texts\Application;

use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Domain\Model\TextOverride;
use App\Texts\Domain\Repository\TextOverrideRepository;
use App\Texts\Domain\ValueObject\TextAddress;
use App\Texts\Domain\ValueObject\TextSyntax;

/**
 * Brings a screen text's wording to the file that ships the text now, at each start of a release. A wording is stored
 * under the file that shipped its text when it was written, and every reader matches that file: a text a release moved
 * into a page's own file would otherwise lose the company's or the installation's words without a word said. A screen
 * key is in one file only (the web's parity spec refuses a key in two), so the key names where its wording goes.
 *
 * The wording is copied, and the row it was written in stays: an update found unhealthy starts the release before it on
 * the same rows, and that one reads a wording only under the file it knew. Of several left for one text, the one written
 * last is in force, whether it is already at the new place or was written on a release taken back since; one whose text no
 * screen file ships any more stays alone where it is. Taking a wording back removes every row of it (OverrideText).
 */
final readonly class FollowMovedTexts
{
    public function __construct(
        private ShippedTexts $shipped,
        private TextOverrideRepository $overrides,
        private Transactions $transactions,
    ) {
    }

    /** @return int how many wordings followed their text */
    public function follow(): int
    {
        return $this->transactions->run(function (): int {
            $wordings = $this->overrides->lockedScreenTexts();
            $held = [];
            foreach ($wordings as $wording) {
                $held[self::place($wording->getCompany(), $wording->address())] = $wording;
            }
            $files = [];
            $settled = [];
            $moved = 0;
            // The latest written first, so of two wordings of one text, that one is in force.
            foreach ($wordings as $wording) {
                $address = $wording->address();
                $files[$address->language] ??= $this->screenFileOfEachKey($address->language);
                $file = $files[$address->language][$address->key] ?? null;
                if (null === $file) {
                    continue;
                }
                $there = self::place($wording->getCompany(), new TextAddress($address->language, $file, $address->key));
                if (isset($settled[$there])) {
                    continue;
                }
                $settled[$there] = true;
                $moved += $this->bring($wording, $file, $held[$there] ?? null);
            }

            return $moved;
        });
    }

    /** @return int 1 where the wording was brought to its file, 0 where the one held there is the one in force */
    private function bring(TextOverride $wording, string $file, ?TextOverride $held): int
    {
        if (null === $held) {
            $this->overrides->save($wording->inFile($file));

            return 1;
        }
        if ($held->getUpdatedAt() >= $wording->getUpdatedAt() || !$held->change($wording->getValue(), $wording->getOriginal(), $wording->getUpdatedAt())) {
            return 0;
        }
        $this->overrides->save($held);

        return 1;
    }

    /** @return array<string, string> the screen file shipping each key in that language */
    private function screenFileOfEachKey(string $language): array
    {
        $files = [];
        foreach ($this->shipped->domains() as $domain) {
            if (TextSyntax::Screen !== new TextAddress($language, $domain, '')->syntax()) {
                continue;
            }
            foreach (array_keys($this->shipped->texts($language, $domain)) as $key) {
                $files[$key] = $domain;
            }
        }

        return $files;
    }

    private static function place(?Company $company, TextAddress $address): string
    {
        return ($company?->getId()->toRfc4122() ?? '').'|'.$address->language.'|'.$address->domain.'|'.$address->key;
    }
}
