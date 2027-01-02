<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\Preset;

use App\Fiscal\Application\Preset\FiscalPreset;
use App\Fiscal\Application\Preset\IdentifierPart;
use App\Fiscal\Application\Preset\IdentifierRules;
use App\Fiscal\Application\Preset\PresetInvoiceFields;
use App\Fiscal\Application\Preset\PresetParties;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Calculation\RoundingRule;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\ValueObject\IdentifierCheck;
use App\Fiscal\Domain\ValueObject\RetentionStart;
use App\Fiscal\Domain\ValueObject\StampOnCorrection;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Fiscal\Domain\ValueObject\TaxKind;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * The shape of a preset file: which keys exist, which are required, and the closed value sets. What depends on
 * several values at once (a kind needing a rate, an amount no finer than the currency) is PresetReader's.
 */
final class FiscalPresetConfiguration implements ConfigurationInterface
{
    /** @param list<string> $languages the languages documents print in, which every label is given in */
    public function __construct(private readonly array $languages)
    {
    }

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('fiscal_preset');
        $root = $tree->getRootNode();

        $root->children()
            ->scalarNode('country')->isRequired()->cannotBeEmpty()->end()
            ->scalarNode('currency')->isRequired()->cannotBeEmpty()->end()
            ->scalarNode('timezone')->isRequired()->cannotBeEmpty()->end()
            ->integerNode('minor_unit')->isRequired()->min(0)->max(4)->end()
            ->integerNode('retention_years')->isRequired()->min(1)->max(30)->end()
            // From when those years run for a company closed down (docs/fiscal/<CC>.md § 1a): never a start that keeps less.
            ->enumNode('retention_counted_from')->values(\array_map(static fn (RetentionStart $start) => $start->value, RetentionStart::cases()))->defaultValue(RetentionStart::ClosingYearEnd->value)->end()
            ->arrayNode('document_languages')->isRequired()->requiresAtLeastOneElement()->scalarPrototype()->end()->end()
            ->arrayNode('rounding')->isRequired()
                ->children()
                    ->enumNode('mode')->isRequired()->values(\array_map(static fn (RoundingRule $rule) => $rule->value, RoundingRule::cases()))->end()
                    ->enumNode('vat_point')->isRequired()->values(\array_map(static fn (RoundingPoint $point) => $point->value, RoundingPoint::cases()))->end()
                    ->arrayNode('vat_points')->isRequired()->requiresAtLeastOneElement()->enumPrototype()->values(\array_map(static fn (RoundingPoint $point) => $point->value, RoundingPoint::cases()))->end()->end()
                    ->enumNode('tax_basis')->isRequired()->values(\array_map(static fn (TaxBasis $basis) => $basis->value, TaxBasis::cases()))->end()
                    ->arrayNode('tax_bases')->isRequired()->requiresAtLeastOneElement()->enumPrototype()->values(\array_map(static fn (TaxBasis $basis) => $basis->value, TaxBasis::cases()))->end()->end()
                ->end()
            ->end()
            ->arrayNode('corrections')->isRequired()
                ->children()
                    ->enumNode('stamp')->isRequired()->values(\array_map(static fn (StampOnCorrection $rule) => $rule->value, StampOnCorrection::cases()))->end()
                ->end()
            ->end()
            ->arrayNode('identifiers')
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('key')->isRequired()->cannotBeEmpty()->end()
                        ->scalarNode('label_key')->isRequired()->cannotBeEmpty()->end()
                        // The one pattern, or `parts` it is made from: the reader requires one of the two.
                        ->scalarNode('pattern')->cannotBeEmpty()->end()
                        // The text under the field showing the example, which a refusal of the shape points to.
                        ->scalarNode('hint_key')->isRequired()->cannotBeEmpty()->end()
                        ->scalarNode('example')->isRequired()->cannotBeEmpty()->end()
                        ->arrayNode('required_for')->enumPrototype()->values([IdentifierRules::COMPANY, IdentifierRules::BUSINESS_CUSTOMER])->end()->end()
                        ->enumNode('check')->values(\array_map(static fn (IdentifierCheck $check) => $check->value, IdentifierCheck::cases()))->end()
                        // Second ways in beside the check, each for the numbers starting with its prefix (La Poste's SIRETs).
                        ->arrayNode('check_alternatives')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('prefix')->isRequired()->cannotBeEmpty()->end()
                                    ->enumNode('check')->isRequired()->values(\array_map(static fn (IdentifierCheck $check) => $check->value, IdentifierCheck::cases()))->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('foreign_patterns')->normalizeKeys(false)->useAttributeAsKey('prefix')->scalarPrototype()->end()->end()
                        ->arrayNode('parts')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('name')->isRequired()->cannotBeEmpty()->end()
                                    ->scalarNode('pattern')->isRequired()->cannotBeEmpty()->end()
                                    // A letter outside a letter part's set: refused (the default), or kept and marked.
                                    ->enumNode('on_mismatch')->values([IdentifierPart::REFUSE, IdentifierPart::MARK])->end()
                                ->end()
                            ->end()
                        ->end()
                        ->scalarNode('written')->cannotBeEmpty()->end()
                        ->arrayNode('part_rules')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('name')->isRequired()->cannotBeEmpty()->end()
                                    ->scalarNode('part')->isRequired()->cannotBeEmpty()->end()
                                    ->scalarNode('pattern')->isRequired()->cannotBeEmpty()->end()
                                    ->arrayNode('unless')->isRequired()
                                        ->children()
                                            ->scalarNode('part')->isRequired()->cannotBeEmpty()->end()
                                            ->scalarNode('pattern')->isRequired()->cannotBeEmpty()->end()
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('tax_components')->isRequired()->requiresAtLeastOneElement()
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('code')->isRequired()->cannotBeEmpty()->end()
                        ->append($this->names())
                        ->enumNode('kind')->isRequired()->values(\array_map(static fn (TaxKind $kind) => $kind->value, TaxKind::cases()))->end()
                        ->enumNode('family')->isRequired()->values(\array_map(static fn (TaxFamily $family) => $family->value, TaxFamily::cases()))->end()
                        ->scalarNode('rate')->defaultNull()->end()
                        ->scalarNode('amount')->defaultNull()->end()
                        ->scalarNode('threshold')->defaultNull()->end()
                        ->booleanNode('enters_vat_base')->defaultFalse()->end()
                        ->booleanNode('is_default')->defaultFalse()->end()
                    ->end()
                ->end()
            ->end()
            ->append($this->regimes('customer_tax_regimes'))
            ->append($this->regimes('company_vat_regimes'))
            ->arrayNode('mentions')
                ->children()
                    ->arrayNode('invoice')->scalarPrototype()->end()->end()
                ->end()
            ->end()
            // What the country's law adds to an invoice (docs/fiscal/FR.md § 4a): the category of its operations, and the
            // mention printed when the company opted to pay VAT on the débits, which is what offers it that option.
            ->arrayNode('invoice_fields')
                ->children()
                    ->booleanNode('operation_category')->defaultFalse()->end()
                    ->arrayNode('vat_on_debits')
                        ->children()
                            ->scalarNode('mention_key')->isRequired()->cannotBeEmpty()->end()
                            // Which invoices print it: every one of a company that opted, as the article reads, or only
                            // those whose operations include services, the option concerning services.
                            ->enumNode('mention_scope')->values([PresetInvoiceFields::EVERY_INVOICE, PresetInvoiceFields::SERVICES_ONLY])->defaultValue(PresetInvoiceFields::EVERY_INVOICE)->end()
                        ->end()
                    ->end()
                    // Whether an invoice carrying a VAT at 0 % prints the exemption mention its company wrote on that tax
                    // (docs/fiscal/FR.md § 4), which is what offers the company to write one.
                    ->booleanNode('exemption_mentions')->defaultFalse()->end()
                    // The stamp paid on declaration (docs/fiscal/TN.md § 4): the mention every invoice of a company paying
                    // it so prints, and its wording naming the authorization, for a company holding one.
                    ->arrayNode('stamp_on_declaration')
                        ->children()
                            ->scalarNode('mention_key')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('authorized_mention_key')->isRequired()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            // The e-invoice formats the country's invoices are written in (docs/fiscal/FR.md § 9): the law's, never a
            // company's switch, each one the product writes.
            ->arrayNode('e_invoicing')
                ->children()
                    ->arrayNode('formats')->enumPrototype()->values(FiscalPreset::E_INVOICING_FORMATS)->end()->end()
                ->end()
            ->end()
            // What the country's law adds to what an invoice says of its parties, beyond the floor kept in code: only more.
            ->arrayNode('parties')
                ->children()
                    ->arrayNode('required_fields')
                        ->children()
                            ->arrayNode('seller')->enumPrototype()->values(PresetParties::SELLER_FIELDS)->end()->end()
                            ->arrayNode('customer')->enumPrototype()->values(PresetParties::CUSTOMER_FIELDS)->end()->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            // The defaults the country gives settings where custom differs by country, by setting key; the keys hold dots,
            // so they are kept as written. Which keys exist and which values they take is checked by the Settings side.
            ->arrayNode('settings')
                ->normalizeKeys(false)
                ->useAttributeAsKey('key')
                ->variablePrototype()->end()
            ->end()
            ->arrayNode('establishment')->isRequired()
                ->children()
                    ->scalarNode('default_code')->isRequired()->cannotBeEmpty()->end()
                    ->scalarNode('code_pattern')->isRequired()->cannotBeEmpty()->end()
                ->end()
            ->end()
            ->arrayNode('numbering')->isRequired()
                ->useAttributeAsKey('document_type')
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('format')->isRequired()->cannotBeEmpty()->end()
                        ->enumNode('reset')->isRequired()->values(['yearly', 'monthly', 'never'])->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('units')->isRequired()->requiresAtLeastOneElement()
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('code')->isRequired()->cannotBeEmpty()->end()
                        ->append($this->names())
                        ->integerNode('decimals')->isRequired()->min(0)->max(3)->end()
                    ->end()
                ->end()
            ->end()
        ->end();

        return $tree;
    }

    /** A label in every language documents print in. */
    private function names(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('names'))->getRootNode();
        $children = $node->isRequired()->children();
        foreach ($this->languages as $language) {
            $children->scalarNode($language)->isRequired()->cannotBeEmpty()->end();
        }
        $children->end();

        return $node;
    }

    private function regimes(string $name): ArrayNodeDefinition
    {
        $node = (new TreeBuilder($name))->getRootNode();
        $node->isRequired()->requiresAtLeastOneElement()
            ->arrayPrototype()
                ->children()
                    ->scalarNode('code')->isRequired()->cannotBeEmpty()->end()
                    ->scalarNode('label_key')->isRequired()->cannotBeEmpty()->end()
                    ->arrayNode('excluded_families')->scalarPrototype()->end()->end()
                    ->scalarNode('mention_key')->defaultNull()->end()
                    ->scalarNode('vat_category')->defaultNull()->end()
                    ->scalarNode('vat_exemption_code')->defaultNull()->end()
                    ->booleanNode('purchase_attestation')->defaultFalse()->end()
                ->end()
            ->end();

        return $node;
    }
}
