<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

/**
 * How a document's state (« BROUILLON », « DUPLICATA ») prints across its pages, as the company sets it in its design:
 * how strongly, how many times a page, how the copies sit and how far the word turns. The default is the look documents
 * always printed in.
 * The word shrinks as it is repeated, so that no copy runs into another in any language.
 */
final readonly class DocumentWatermark
{
    /** @var list<int> how many times a page it may print */
    public const array COPIES = [1, 3, 6, 12];

    /** Grouped copies are lines this many times the word's size apart, which leaves room between them. */
    public const float GROUPED_LINE_HEIGHT = 1.4;

    /** The word's size in points for each count: one copy keeps the size documents always printed it in. */
    private const array WORD_SIZE_PT = [1 => 96, 3 => 48, 6 => 32, 12 => 22];

    /** Columns and rows of the page a spread count fills, each cell holding one copy. */
    private const array GRID = [1 => [1, 1], 3 => [1, 3], 6 => [2, 3], 12 => [3, 4]];

    /** What a page leaves the word, in points: the sheet the renderer prints on, less its margins. */
    public const float PAGE_WIDTH_PT = PrintedPage::CONTENT_WIDTH_PT;
    public const float PAGE_HEIGHT_PT = PrintedPage::CONTENT_HEIGHT_PT;

    /** A letter of the bold capitals it prints in, with its letter spacing, and a line, as shares of the word's size. */
    public const float LETTER_EM = 0.82;
    public const float LINE_EM = 1.2;

    /**
     * How many degrees the word may turn: level, or rising across its page or its cell. The word's fit below holds from
     * level to upright; a steeper turn than these makes a long word taller than it is wide, which the one copy, set a
     * little above the page's middle, could carry past the page's foot.
     *
     * @var list<int>
     */
    public const array TURNS = [0, 30, 45];

    /** The turn documents always printed in. */
    public const int USUAL_TURN = 30;

    public function __construct(
        public WatermarkIntensity $intensity = WatermarkIntensity::Normal,
        public int $copies = 1,
        public WatermarkSpread $spread = WatermarkSpread::Grouped,
        public int $turn = self::USUAL_TURN,
    ) {
        if (!\in_array($copies, self::COPIES, true)) {
            throw new \InvalidArgumentException(\sprintf('A watermark prints %s times a page, not %d.', implode(', ', self::COPIES), $copies));
        }
        if (!\in_array($turn, self::TURNS, true)) {
            throw new \InvalidArgumentException(\sprintf('A watermark turns %s degrees, not %d.', implode(', ', self::TURNS), $turn));
        }
    }

    /** The share of red the word is drawn in, written as the stylesheet takes it: « .14 ». */
    public function opacity(): string
    {
        return \sprintf('.%02d', $this->intensity->percent());
    }

    public function wordSizePt(): int
    {
        return self::WORD_SIZE_PT[$this->copies];
    }

    /**
     * The size `word` prints at: the count's own, or smaller, so that the word, turned as far as the company chose, stays
     * across its page, or its cell when spread, and down it; grouped copies are one block of lines turned together, as
     * high as its lines. « DUPLICATA » at 96 pt ran off a page's right edge; a word a company rewords in « Textes » is measured the
     * same way, in whatever language it prints.
     */
    public function wordSizePtFor(string $word): int
    {
        [$columns, $rows] = WatermarkSpread::Spread === $this->spread ? $this->grid() : [1, 1];
        $letters = max(1, mb_strlen($word));
        $high = WatermarkSpread::Grouped === $this->spread && $this->copies > 1 ? $this->copies * self::GROUPED_LINE_HEIGHT : self::LINE_EM;
        [$cos, $sin] = [cos(deg2rad($this->turn)), sin(deg2rad($this->turn))];
        $across = (self::PAGE_WIDTH_PT / $columns) / ($letters * self::LETTER_EM * $cos + $high * $sin);
        $down = (self::PAGE_HEIGHT_PT / $rows) / ($letters * self::LETTER_EM * $sin + $high * $cos);

        return min(self::WORD_SIZE_PT[$this->copies], (int) floor(min($across, $down)));
    }

    /** @return array{int, int} the columns and rows a spread watermark fills */
    public function grid(): array
    {
        return self::GRID[$this->copies];
    }

    /** @return array{intensity: string, copies: int, spread: string, turn: int} */
    public function toArray(): array
    {
        return ['intensity' => $this->intensity->value, 'copies' => $this->copies, 'spread' => $this->spread->value, 'turn' => $this->turn];
    }

    /**
     * What a document kept; anything it did not keep, or kept bent, reads as the look documents always printed in.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $intensity = $data['intensity'] ?? null;
        $copies = $data['copies'] ?? null;
        $spread = $data['spread'] ?? null;
        $turn = $data['turn'] ?? null;

        return new self(
            WatermarkIntensity::tryFrom(\is_string($intensity) ? $intensity : '') ?? WatermarkIntensity::Normal,
            \is_int($copies) && \in_array($copies, self::COPIES, true) ? $copies : 1,
            WatermarkSpread::tryFrom(\is_string($spread) ? $spread : '') ?? WatermarkSpread::Grouped,
            \is_int($turn) && \in_array($turn, self::TURNS, true) ? $turn : self::USUAL_TURN,
        );
    }
}
