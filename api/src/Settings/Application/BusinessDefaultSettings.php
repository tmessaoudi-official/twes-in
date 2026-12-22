<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Application;

use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Shared\Application\Languages;
use App\Shared\Domain\ValueObject\DocumentDesign;

/**
 * The business defaults a company sets once and its customers, products and documents override (docs/SPEC.md § 3
 * Settings): the parties chain for what a document says to its customer, the articles chain for what a product
 * starts with. The levels below the company are declared now and become writable as their screens arrive; tax
 * arithmetic and legal mentions are not here, they are preset data.
 */
final readonly class BusinessDefaultSettings implements DeclaresSettings
{
    public const string MODULE = 'core';

    public function __construct(private Languages $languages)
    {
    }

    public function settings(): iterable
    {
        $parties = [SettingLevel::Company, SettingLevel::CustomerGroup, SettingLevel::Customer, SettingLevel::Document];
        $articles = [SettingLevel::Company, SettingLevel::ProductCategory, SettingLevel::Product];

        yield new SettingDefinition('document.payment_terms_days', SettingType::Int, 30, SettingChain::Parties, $parties, 'settings.document.payment_terms_days', self::MODULE, min: 0, max: 365);
        yield new SettingDefinition('document.language', SettingType::Enum, $this->languages->default(), SettingChain::Parties, $parties, 'settings.document.language', self::MODULE, choices: $this->languages->documents());
        yield new SettingDefinition('document.printed_notes', SettingType::Text, '', SettingChain::Parties, $parties, 'settings.document.printed_notes', self::MODULE, maxLength: 2000);

        // The seller's bank details printed on an invoice as the way to pay it, its number the reference to give.
        yield new SettingDefinition('document.how_to_pay', SettingType::Bool, true, SettingChain::Parties, $parties, 'settings.document.how_to_pay', self::MODULE);

        // The total of an invoice or credit note written out in words beneath its figures, as Tunisian invoices customarily
        // close (« Arrêtée la présente facture à la somme de … »), so it is on unless a company turns it off.
        yield new SettingDefinition('document.amount_in_words', SettingType::Bool, true, SettingChain::Parties, $parties, 'settings.document.amount_in_words', self::MODULE);

        // What a printed legal mention states and the law leaves to the seller (docs/SPEC.md § 7, 2026-09-21 18:30): the rate
        // of late payment penalties a French invoice must state, and the provision an exempt customer is exempt under.
        // Empty is not given, and issuing a document whose mention needs it is refused; a customer may differ from the rest.
        $partiesNotDocument = [SettingLevel::Company, SettingLevel::CustomerGroup, SettingLevel::Customer];
        yield new SettingDefinition('document.late_payment_rate', SettingType::Text, '', SettingChain::Parties, $partiesNotDocument, 'settings.document.late_payment_rate', self::MODULE, maxLength: 200);
        yield new SettingDefinition('document.exemption_reference', SettingType::Text, '', SettingChain::Parties, $partiesNotDocument, 'settings.document.exemption_reference', self::MODULE, maxLength: 200);

        // How every document the company prints looks: a built-in layout, an accent and the logo's size, kept with a
        // document when it is issued. The company's alone: a document is the company's, whoever it goes to.
        // Written out, so the labels gate can read them; a test keeps them DocumentLayout's cases.
        yield new SettingDefinition('document.layout', SettingType::Enum, 'classic', SettingChain::Parties, [SettingLevel::Company], 'settings.document.layout', self::MODULE, choices: ['classic', 'modern', 'compact']);
        yield new SettingDefinition('document.accent', SettingType::Colour, DocumentDesign::DEFAULT_ACCENT, SettingChain::Parties, [SettingLevel::Company], 'settings.document.accent', self::MODULE);
        // How the state of a draft, a duplicate or a cancelled document prints across it: how strongly, how many times a
        // page, how the copies sit, which the settings page shows on a row of its own since it follows the count, and how
        // far the word turns.
        // Written out for the labels gate; a test keeps them DocumentWatermark's cases.
        yield new SettingDefinition('document.watermark_intensity', SettingType::Enum, 'normal', SettingChain::Parties, [SettingLevel::Company], 'settings.document.watermark_intensity', self::MODULE, choices: ['discreet', 'normal', 'marked']);
        yield new SettingDefinition('document.watermark_copies', SettingType::Enum, '1', SettingChain::Parties, [SettingLevel::Company], 'settings.document.watermark_copies', self::MODULE, choices: ['1', '3', '6', '12']);
        yield new SettingDefinition('document.watermark_spread', SettingType::Enum, 'grouped', SettingChain::Parties, [SettingLevel::Company], 'settings.document.watermark_spread', self::MODULE, choices: ['grouped', 'spread']);
        yield new SettingDefinition('document.watermark_turn', SettingType::Enum, '30', SettingChain::Parties, [SettingLevel::Company], 'settings.document.watermark_turn', self::MODULE, choices: ['0', '30', '45']);
        // The logo's printed size, in millimetres since it is printed, and whether it keeps its own proportions in it or
        // is stretched to it.
        yield new SettingDefinition('document.logo_width', SettingType::Int, DocumentDesign::DEFAULT_LOGO_WIDTH_MM, SettingChain::Parties, [SettingLevel::Company], 'settings.document.logo_width', self::MODULE, min: DocumentDesign::LOGO_WIDTH_MM_MIN, max: DocumentDesign::LOGO_WIDTH_MM_MAX);
        yield new SettingDefinition('document.logo_height', SettingType::Int, DocumentDesign::DEFAULT_LOGO_HEIGHT_MM, SettingChain::Parties, [SettingLevel::Company], 'settings.document.logo_height', self::MODULE, min: DocumentDesign::LOGO_HEIGHT_MM_MIN, max: DocumentDesign::LOGO_HEIGHT_MM_MAX);
        yield new SettingDefinition('document.logo_keep_proportions', SettingType::Bool, true, SettingChain::Parties, [SettingLevel::Company], 'settings.document.logo_keep_proportions', self::MODULE);

        // Whether an up-to-date copy stamps what became of the invoice: « Acquittée », « Soldée » or « Réglée partiellement ».
        // Off unless the company asks, because a stamp on a document reads as a statement the seller makes.
        yield new SettingDefinition('document.paid_stamp', SettingType::Bool, false, SettingChain::Parties, [SettingLevel::Company], 'settings.document.paid_stamp', self::MODULE);

        // What the discounts took off, printed under the totals as « Vous économisez … ». Always on screen; on paper only when
        // the company asks, as a line that sells is the seller's choice to make. Declared beside the other switch, so the
        // settings page pairs it with one rather than shifting every field after it by a cell.
        yield new SettingDefinition('document.savings_line', SettingType::Bool, false, SettingChain::Parties, $parties, 'settings.document.savings_line', self::MODULE);

        // Whether a copy or a reprint names the units and taxes as the document was issued with, or as they are named now.
        // As issued unless the company asks, so a copy reads like what was sent; the original always prints what was
        // issued. The company's alone: names are the company's, whoever the document goes to. Beside the savings line, so
        // the settings page pairs the two switches.
        yield new SettingDefinition('document.names_as_issued', SettingType::Bool, true, SettingChain::Parties, [SettingLevel::Company], 'settings.document.names_as_issued', self::MODULE);
        // Whether a copy or a reprint keeps the look the document was issued or sent in (its layout, accent, logo size and
        // watermark), or takes the company's look today. As issued unless the company asks; what it says stays as issued
        // either way, and the original always prints as issued. The company's alone, as its design is.
        yield new SettingDefinition('document.look_as_issued', SettingType::Bool, true, SettingChain::Parties, [SettingLevel::Company], 'settings.document.look_as_issued', self::MODULE);

        // What a customer may owe before a new delivery warns, in the company's currency; zero is no limit, so a customer
        // can be released from a group's limit by setting zero on it. A document has none: it is about the account.
        yield new SettingDefinition('credit.limit', SettingType::Money, '0', SettingChain::Parties, [SettingLevel::Company, SettingLevel::CustomerGroup, SettingLevel::Customer], 'settings.credit.limit', self::MODULE, min: '0');

        yield new SettingDefinition('article.default_unit', SettingType::Text, 'C62', SettingChain::Articles, $articles, 'settings.article.default_unit', self::MODULE, pattern: '/^[A-Z0-9]{2,3}$/D', patternReason: 'invalid_unit_code');
        yield new SettingDefinition('article.stock_tracking', SettingType::Bool, false, SettingChain::Articles, $articles, 'settings.article.stock_tracking', self::MODULE);
        // How a new product is followed when it does not say: by lot or by serial number, per company or per category. A
        // product keeps its own value in its own column, so the product level is not offered here.
        yield new SettingDefinition('article.traceability', SettingType::Enum, 'none', SettingChain::Articles, [SettingLevel::Company, SettingLevel::ProductCategory], 'settings.article.traceability', self::MODULE, choices: ['none', 'lot', 'serial']);
        // What faces a customer (the customer display, a phone's scan) shows the price with tax; with this on, the price
        // without tax is shown beside it, never instead.
        yield new SettingDefinition('article.show_price_excl_tax', SettingType::Bool, false, SettingChain::Articles, [SettingLevel::Company], 'settings.article.show_price_excl_tax', self::MODULE);
    }
}
