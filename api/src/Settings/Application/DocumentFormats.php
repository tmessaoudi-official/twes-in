<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Application;

use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Shared\Domain\ValueObject\DocumentLayout;
use App\Shared\Domain\ValueObject\DocumentWatermark;
use App\Shared\Domain\ValueObject\PrintSettings;
use App\Shared\Domain\ValueObject\WatermarkIntensity;
use App\Shared\Domain\ValueObject\WatermarkSpread;
use App\Tenancy\Domain\Model\Company;

/**
 * How a printed document writes its days and figures (docs/SPEC.md § 7, 2026-09-25 12:45, row 130), and how it looks: the company's own
 * `presentation.date-format` and `presentation.number-format`, since a printed document is the company's and never the
 * person's who printed it. `auto` leaves both to the document's language.
 */
final readonly class DocumentFormats
{
    /** @return array{dateFormat: string, numberFormat: string} */
    public static function of(ReadSetting $settings, Company $company): array
    {
        $context = new SettingContext($company);
        $date = $settings->value($context, 'presentation.date-format');
        $number = $settings->value($context, 'presentation.number-format');

        return ['dateFormat' => \is_string($date) ? $date : 'auto', 'numberFormat' => \is_string($number) ? $number : 'auto'];
    }

    /**
     * What a document prints with today: the notes its customer's settings say, and the company's formats. Issuing keeps
     * it with the document; a draft reads it again on every render.
     */
    public static function print(ReadSetting $settings, SettingContext $atCustomer, Company $company): PrintSettings
    {
        $notes = $settings->value($atCustomer, 'document.printed_notes');
        $formats = self::of($settings, $company);
        $reference = $settings->value($atCustomer, 'document.exemption_reference');
        $reference = \is_string($reference) ? TypedText::trimmed($reference) : '';

        return new PrintSettings(\is_string($notes) ? $notes : '', $formats['dateFormat'], $formats['numberFormat'], true === $settings->value($atCustomer, 'document.amount_in_words'), true === $settings->value($atCustomer, 'document.how_to_pay'), self::design($settings, $company), true === $settings->value($atCustomer, 'document.savings_line'), '' === $reference ? null : $reference);
    }

    /**
     * The look a document printed again takes: the one it kept when issued or sent, unless the company reprints in
     * today's look (`document.look_as_issued`). Only the look: what the document says stays as kept.
     */
    public static function reprintDesign(ReadSetting $settings, Company $company, DocumentDesign $kept): DocumentDesign
    {
        return true === $settings->value(new SettingContext($company), 'document.look_as_issued') ? $kept : self::design($settings, $company);
    }

    /** The company's layout, accent, logo size and watermark, which every document it prints takes. */
    public static function design(ReadSetting $settings, Company $company): DocumentDesign
    {
        $context = new SettingContext($company);
        $layout = $settings->value($context, 'document.layout');
        $accent = $settings->value($context, 'document.accent');
        $width = $settings->value($context, 'document.logo_width');
        $height = $settings->value($context, 'document.logo_height');
        $keeps = $settings->value($context, 'document.logo_keep_proportions');
        $intensity = $settings->value($context, 'document.watermark_intensity');
        $copies = $settings->value($context, 'document.watermark_copies');
        $spread = $settings->value($context, 'document.watermark_spread');
        $turn = $settings->value($context, 'document.watermark_turn');

        return new DocumentDesign(
            DocumentLayout::tryFrom(\is_string($layout) ? $layout : '') ?? DocumentLayout::Classic,
            \is_string($accent) ? $accent : DocumentDesign::DEFAULT_ACCENT,
            \is_int($width) ? $width : DocumentDesign::DEFAULT_LOGO_WIDTH_MM,
            \is_int($height) ? $height : DocumentDesign::DEFAULT_LOGO_HEIGHT_MM,
            false !== $keeps,
            new DocumentWatermark(
                WatermarkIntensity::tryFrom(\is_string($intensity) ? $intensity : '') ?? WatermarkIntensity::Normal,
                \is_string($copies) && \in_array((int) $copies, DocumentWatermark::COPIES, true) ? (int) $copies : 1,
                WatermarkSpread::tryFrom(\is_string($spread) ? $spread : '') ?? WatermarkSpread::Grouped,
                \is_string($turn) && \in_array((int) $turn, DocumentWatermark::TURNS, true) ? (int) $turn : DocumentWatermark::USUAL_TURN,
            ),
        );
    }
}
