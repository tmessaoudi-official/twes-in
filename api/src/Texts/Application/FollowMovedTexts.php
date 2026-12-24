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
use App\Texts\Domain\Service\MovedTexts;
use App\Texts\Domain\ValueObject\TextAddress;
use App\Texts\Domain\ValueObject\TextSyntax;

/**
 * Brings a text's wording to the file that ships the text now, at each start of a release. A wording is stored
 * under the file that shipped its text when it was written, and every reader matches that file: a text a release moved
 * into a page's own file would otherwise lose the company's or the installation's words without a word said. A screen
 * key is in one file only (the web's parity spec refuses a key in two), so the key names where its wording goes; where a text of
 * the API went is `MovedTexts`'s.
 *
 * The wording is copied, and the row it was written in stays: an update found unhealthy starts the release before it on
 * the same rows, and that one reads a wording only under the file it knew. Of several left for one text, the one written
 * last is in force, whether it is already at the new place or was written on a release taken back since; one whose text no
 * file ships any more stays alone where it is. A wording of its own that a text of the API already had where another moved
 * to is never replaced: the two were two texts. Taking a wording back removes every row of it (OverrideText); the release
 * before removes the one row it knows, so a copy whose row has gone was taken back there, and goes too.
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
            $held = [];
            foreach ($this->overrides->lockedThatMove() as $wording) {
                $held[self::place($wording->getCompany(), $wording->address())] = $wording;
            }
            $held = $this->withoutThoseTakenBack($held);
            $files = [];
            $settled = [];
            $moved = 0;
            // The latest written first, so of two wordings of one text, that one is in force.
            foreach ($held as $wording) {
                $address = $wording->address();
                if (TextSyntax::Screen === $address->syntax()) {
                    $files[$address->language] ??= $this->screenFileOfEachKey($address->language);
                    $file = $files[$address->language][$address->key] ?? null;
                    $now = null === $file ? null : new TextAddress($address->language, $file, $address->key);
                } else {
                    $now = MovedTexts::now($address);
                    $now = null === $now || null === $this->shipped->original($now) ? null : $now;
                }
                if (null === $now) {
                    continue;
                }
                $there = self::place($wording->getCompany(), $now);
                if (isset($settled[$there])) {
                    continue;
                }
                $settled[$there] = true;
                $moved += $this->bring($wording, $now, $held[$there] ?? null);
            }

            return $moved;
        });
    }

    /** @return int 1 where the wording was brought to its file, 0 where the one held there is the one in force */
    private function bring(TextOverride $wording, TextAddress $now, ?TextOverride $held): int
    {
        if (null === $held) {
            $this->overrides->save($wording->copyTo($now));

            return 1;
        }
        $itsOwn = TextSyntax::Api === $now->syntax() && null === $held->source();
        if ($itsOwn || $held->getUpdatedAt() >= $wording->getUpdatedAt() || !$held->copyFrom($wording)) {
            return 0;
        }
        $this->overrides->save($held);

        return 1;
    }

    /**
     * Whatever was written over a copy since, taking the wording back came after: this release takes every row back at
     * once, so only the release before, started again after it, leaves a copy alone.
     *
     * @param array<string, TextOverride> $held
     *
     * @return array<string, TextOverride>
     */
    private function withoutThoseTakenBack(array $held): array
    {
        do {
            $gone = array_filter($held, static function (TextOverride $wording) use ($held): bool {
                $source = $wording->source();

                return null !== $source && !isset($held[self::place($wording->getCompany(), $source)]);
            });
            foreach ($gone as $copy) {
                $this->overrides->remove($copy);
            }
            $held = array_diff_key($held, $gone);
        } while ([] !== $gone);

        return $held;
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
