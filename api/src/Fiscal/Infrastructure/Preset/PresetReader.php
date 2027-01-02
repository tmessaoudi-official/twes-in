<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\Preset;

use App\Fiscal\Application\Preset\FiscalPreset;
use App\Fiscal\Application\Preset\IdentifierPart;
use App\Fiscal\Application\Preset\IdentifierPartRule;
use App\Fiscal\Application\Preset\IdentifierParts;
use App\Fiscal\Application\Preset\PresetCheckAlternative;
use App\Fiscal\Application\Preset\PresetEstablishment;
use App\Fiscal\Application\Preset\PresetIdentifier;
use App\Fiscal\Application\Preset\PresetInvoiceFields;
use App\Fiscal\Application\Preset\PresetNumbering;
use App\Fiscal\Application\Preset\PresetParties;
use App\Fiscal\Application\Preset\PresetRegime;
use App\Fiscal\Application\Preset\PresetTaxComponent;
use App\Fiscal\Application\Preset\PresetUnit;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Calculation\RoundingRule;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\ValueObject\IdentifierCheck;
use App\Fiscal\Domain\ValueObject\RetentionStart;
use App\Fiscal\Domain\ValueObject\StampOnCorrection;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;

/**
 * Turns a structurally valid preset (FiscalPresetConfiguration) into a FiscalPreset, refusing what depends on
 * several values at once. Each refusal names the file, the path and the rule.
 */
final readonly class PresetReader
{
    /** A percentage that fits the NUMERIC(6,3) rate columns. */
    private const string RATE = '/^(0|[1-9][0-9]{0,2})(\.[0-9]{1,3})?$/D';
    private const string AMOUNT = '/^(0|[1-9][0-9]{0,10})(?:\.([0-9]+))?$/D';
    private const string CODE = '/^[A-Z][A-Z0-9_]{0,31}$/D';
    private const string UNIT_CODE = '/^[A-Z0-9]{2,3}$/D';
    private const string REGIME_CODE = '/^[a-z][a-z0-9_]{0,23}$/D';
    /** The shape of a CEF VATEX code: VATEX-EU-IC, VATEX-FR-FRANCHISE, VATEX-EU-132-1A. */
    private const string VATEX_CODE = '/^VATEX-[A-Z]{2}-[A-Z0-9]+(-[A-Z0-9]+)*$/D';
    private const string TRANSLATION_KEY = '/^fiscal(\.[a-z0-9_]+){2,}$/D';

    /** @param list<string> $languages the languages documents print in, which a preset names and gives its names in */
    public function __construct(private string $file, private string $key, private array $languages)
    {
    }

    /** @param array<mixed> $config */
    public function read(array $config): FiscalPreset
    {
        $country = $this->string($config, 'country', 'country');
        if ($country !== $this->key || !Countries::exists($country)) {
            $this->refuse('country', "must be the country the file is named for ({$this->key})");
        }
        $currency = $this->string($config, 'currency', 'currency');
        if (!Currencies::exists($currency)) {
            $this->refuse('currency', "\"$currency\" is not an ISO 4217 currency");
        }
        // The zone a company there starts in: an IANA identifier PHP knows, never an offset that ignores summer time.
        $timezone = $this->string($config, 'timezone', 'timezone');
        if (!\in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $this->refuse('timezone', "\"$timezone\" is not an IANA time zone");
        }
        $minorUnit = $this->int($config, 'minor_unit', 'minor_unit');
        if (Currencies::getFractionDigits($currency) !== $minorUnit) {
            $this->refuse('minor_unit', "$currency has ".Currencies::getFractionDigits($currency)." decimals, not $minorUnit");
        }

        $languages = $this->strings($config, 'document_languages', 'document_languages');
        if ([] !== array_diff($languages, $this->languages)) {
            $this->refuse('document_languages', 'may only name '.implode(', ', $this->languages));
        }

        $rounding = $this->node($config, 'rounding', 'rounding');
        $vatPoint = RoundingPoint::from($this->string($rounding, 'vat_point', 'rounding.vat_point'));
        $vatPoints = \array_map(static fn (string $point): RoundingPoint => RoundingPoint::from($point), $this->strings($rounding, 'vat_points', 'rounding.vat_points'));
        if (!\in_array($vatPoint, $vatPoints, true)) {
            $this->refuse('rounding.vat_points', 'must allow the default vat_point, '.$vatPoint->value);
        }

        $basis = TaxBasis::from($this->string($rounding, 'tax_basis', 'rounding.tax_basis'));
        $bases = \array_map(static fn (string $one): TaxBasis => TaxBasis::from($one), $this->strings($rounding, 'tax_bases', 'rounding.tax_bases'));
        if (!\in_array($basis, $bases, true)) {
            $this->refuse('rounding.tax_bases', 'must allow the default tax_basis, '.$basis->value);
        }

        return new FiscalPreset(
            $country,
            $currency,
            $minorUnit,
            $languages,
            $vatPoint,
            $vatPoints,
            $basis,
            $bases,
            $this->identifiers($this->node($config, 'identifiers', 'identifiers'), $country),
            $this->components($this->node($config, 'tax_components', 'tax_components'), $minorUnit),
            $this->regimes($this->node($config, 'customer_tax_regimes', 'customer_tax_regimes'), 'customer_tax_regimes'),
            $this->regimes($this->node($config, 'company_vat_regimes', 'company_vat_regimes'), 'company_vat_regimes'),
            $this->mentions($config),
            $this->numbering($this->node($config, 'numbering', 'numbering')),
            $this->units($this->node($config, 'units', 'units')),
            $this->establishment($this->node($config, 'establishment', 'establishment')),
            $this->int($config, 'retention_years', 'retention_years'),
            StampOnCorrection::from($this->string($this->node($config, 'corrections', 'corrections'), 'stamp', 'corrections.stamp')),
            $timezone,
            $this->settings($config),
            $this->invoiceFields($config),
            $this->eInvoicingFormats($config),
            $this->parties($config),
            RetentionStart::from($this->string($config, 'retention_counted_from', 'retention_counted_from')),
            RoundingRule::from($this->string($rounding, 'mode', 'rounding.mode')),
        );
    }

    /**
     * @param array<mixed> $config
     *
     * @return list<string>
     */
    private function eInvoicingFormats(array $config): array
    {
        if (!\is_array($config['e_invoicing'] ?? null) || !isset($config['e_invoicing']['formats'])) {
            return [];
        }
        $formats = $this->strings($config['e_invoicing'], 'formats', 'e_invoicing.formats');
        if (\count($formats) !== \count(array_unique($formats))) {
            $this->refuse('e_invoicing.formats', 'names a format twice');
        }

        return $formats;
    }

    /**
     * What the law adds to the parties' floor, each field once.
     *
     * @param array<mixed> $config
     */
    private function parties(array $config): PresetParties
    {
        $required = \is_array($config['parties'] ?? null) && \is_array($config['parties']['required_fields'] ?? null) ? $config['parties']['required_fields'] : [];
        $fields = [];
        foreach (['seller', 'customer'] as $party) {
            $fields[$party] = isset($required[$party]) ? $this->strings($required, $party, "parties.required_fields.$party") : [];
            if (\count($fields[$party]) !== \count(array_unique($fields[$party]))) {
                $this->refuse("parties.required_fields.$party", 'names a field twice');
            }
        }

        return new PresetParties($fields['seller'], $fields['customer']);
    }

    /**
     * @param array<mixed> $config
     *
     * @return array<string, mixed>
     */
    private function settings(array $config): array
    {
        $settings = [];
        foreach (\is_array($config['settings'] ?? null) ? $config['settings'] : [] as $key => $value) {
            if (!\is_string($key) || 1 !== preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_-]*)+$/D', $key)) {
                $this->refuse('settings', \sprintf('"%s" is not a setting key', (string) $key));
            }
            $settings[$key] = $value;
        }

        return $settings;
    }

    /**
     * @param array<mixed> $nodes
     *
     * @return list<PresetIdentifier>
     */
    private function identifiers(array $nodes, string $country): array
    {
        $identifiers = [];
        foreach (array_values($nodes) as $i => $node) {
            $path = "identifiers.$i";
            $node = $this->asNode($node, $path);
            // Read part by part, the number's one pattern is made from its parts, so the two never say different things.
            $parts = [] !== ($node['parts'] ?? []) ? $this->parts($node, $path) : null;
            if (null !== $parts && isset($node['pattern'])) {
                $this->refuse("$path.pattern", 'is made from the parts: leave it out');
            }
            $pattern = $parts?->pattern() ?? $this->string($node, 'pattern', "$path.pattern");
            if (false === @preg_match("\x01".$pattern."\x01u", '')) {
                $this->refuse(null === $parts ? "$path.pattern" : "$path.parts", 'is not a valid regular expression');
            }
            $foreign = $this->foreignPatterns($node, "$path.foreign_patterns", $country);
            if ([] !== $foreign && 1 !== preg_match('/^\^.*\$$/D', $pattern)) {
                $this->refuse("$path.pattern", 'must be anchored at both ends when other states\' patterns join it');
            }
            $check = \is_string($node['check'] ?? null) ? IdentifierCheck::from($node['check']) : null;
            $alternatives = $this->checkAlternatives($node, "$path.check_alternatives");
            if ([] !== $alternatives && null === $check) {
                $this->refuse("$path.check_alternatives", 'needs a check to stand beside, never one instead of it');
            }
            // Shown to whoever fills in a file, so it is a number the preset itself accepts.
            $example = $this->string($node, 'example', "$path.example");
            $identifier = new PresetIdentifier(
                $this->string($node, 'key', "$path.key"),
                $this->translationKey($node, 'label_key', "$path.label_key"),
                $pattern,
                $example,
                $this->strings($node, 'required_for', "$path.required_for"),
                $check,
                $foreign,
                $parts,
                $this->translationKey($node, 'hint_key', "$path.hint_key"),
                $alternatives,
            );
            if (1 !== preg_match("\x01".$pattern."\x01u", $example) || !$identifier->accepts($example)
                || (null !== $parts && $parts->normalised($example) !== $example)) {
                $this->refuse("$path.example", 'must be a number the pattern, the parts and the check accept, as it is stored');
            }
            $identifiers[] = $identifier;
        }

        return $identifiers;
    }

    /**
     * The second ways a number passes its check, each for the numbers starting with its prefix.
     *
     * @param array<mixed> $node
     *
     * @return list<PresetCheckAlternative>
     */
    private function checkAlternatives(array $node, string $path): array
    {
        $listed = $node['check_alternatives'] ?? [];
        if (!\is_array($listed)) {
            $this->refuse($path, 'is a list');
        }
        $alternatives = [];
        foreach (array_values($listed) as $i => $alternative) {
            $alternative = $this->asNode($alternative, "$path.$i");
            $alternatives[] = new PresetCheckAlternative(
                $this->string($alternative, 'prefix', "$path.$i.prefix"),
                IdentifierCheck::from($this->string($alternative, 'check', "$path.$i.check")),
            );
        }

        return $alternatives;
    }

    /**
     * The parts a number is read by, the form it is stored in, naming each part once, and what one part asks of another.
     *
     * @param array<mixed> $node
     */
    private function parts(array $node, string $path): IdentifierParts
    {
        $parts = [];
        foreach (array_values($this->node($node, 'parts', "$path.parts")) as $i => $part) {
            $part = $this->asNode($part, "$path.parts.$i");
            $name = $this->string($part, 'name', "$path.parts.$i.name");
            if (1 !== preg_match('/^[a-z]+(?:_[a-z]+)*$/D', $name) || isset($parts[$name])) {
                $this->refuse("$path.parts.$i.name", "\"$name\" is not a new name in snake_case");
            }
            $pattern = $this->pattern($part, 'pattern', "$path.parts.$i.pattern");
            $onMismatch = \is_string($part['on_mismatch'] ?? null) ? $part['on_mismatch'] : IdentifierPart::REFUSE;
            if (!\in_array($onMismatch, [IdentifierPart::REFUSE, IdentifierPart::MARK], true)) {
                $this->refuse("$path.parts.$i.on_mismatch", 'is refuse or mark');
            }
            // Keeping what does not fit is a letter part's alone: a digit part's count and digits are the number itself.
            if (IdentifierPart::MARK === $onMismatch && !IdentifierPart::isOneLetter($pattern)) {
                $this->refuse("$path.parts.$i.on_mismatch", 'may be mark only on a part of one capital letter');
            }
            $parts[$name] = new IdentifierPart($name, $pattern, $onMismatch);
        }
        $written = $this->string($node, 'written', "$path.written");
        preg_match_all('/\{([a-z_]+)\}/', $written, $named);
        if ($named[1] !== array_keys($parts)) {
            $this->refuse("$path.written", 'must name each part once, in the order of the parts');
        }
        $rules = [];
        foreach (array_values(isset($node['part_rules']) ? $this->node($node, 'part_rules', "$path.part_rules") : []) as $i => $rule) {
            $rulePath = "$path.part_rules.$i";
            $rule = $this->asNode($rule, $rulePath);
            $unless = $this->node($rule, 'unless', "$rulePath.unless");
            $rules[] = new IdentifierPartRule(
                $this->string($rule, 'name', "$rulePath.name"),
                $this->partName($rule, 'part', "$rulePath.part", $parts),
                $this->pattern($rule, 'pattern', "$rulePath.pattern"),
                $this->partName($unless, 'part', "$rulePath.unless.part", $parts),
                $this->pattern($unless, 'pattern', "$rulePath.unless.pattern"),
            );
        }

        return new IdentifierParts(array_values($parts), $written, $rules);
    }

    /**
     * @param array<mixed>                  $node
     * @param array<string, IdentifierPart> $parts
     */
    private function partName(array $node, string $key, string $path, array $parts): string
    {
        $name = $this->string($node, $key, $path);
        if (!isset($parts[$name])) {
            $this->refuse($path, "\"$name\" is no part of this number");
        }

        return $name;
    }

    /** @param array<mixed> $node */
    private function pattern(array $node, string $key, string $path): string
    {
        $pattern = $this->string($node, $key, $path);
        if (false === @preg_match('#^(?:'.$pattern.')$#uD', '')) {
            $this->refuse($path, 'is not a valid regular expression');
        }

        return $pattern;
    }

    /**
     * Each by the two capitals a number of that state starts with (VIES writes Greece's EL, not GR, so they are not
     * country codes): its pattern starts with them and is anchored at both ends, so the patterns join into one a form
     * can check against.
     *
     * @param array<mixed> $node
     *
     * @return array<string, string>
     */
    private function foreignPatterns(array $node, string $path, string $country): array
    {
        $patterns = [];
        foreach (\is_array($node['foreign_patterns'] ?? null) ? $node['foreign_patterns'] : [] as $prefix => $pattern) {
            $prefix = (string) $prefix;
            if (1 !== preg_match('/^[A-Z]{2}$/D', $prefix) || $prefix === $country) {
                $this->refuse("$path.$prefix", "must be two capitals naming a state other than $country");
            }
            if (!\is_string($pattern) || !str_starts_with($pattern, '^'.$prefix) || !str_ends_with($pattern, '$') || false === @preg_match("\x01".$pattern."\x01u", '')) {
                $this->refuse("$path.$prefix", "must be a valid regular expression starting ^$prefix and ending $");
            }
            $patterns[$prefix] = $pattern;
        }
        ksort($patterns, \SORT_STRING);

        return $patterns;
    }

    /**
     * @param array<mixed> $nodes
     *
     * @return list<PresetTaxComponent>
     */
    private function components(array $nodes, int $minorUnit): array
    {
        $components = [];
        $seen = [];
        foreach (array_values($nodes) as $i => $node) {
            $path = "tax_components.$i";
            $node = $this->asNode($node, $path);
            $code = $this->string($node, 'code', "$path.code");
            if (1 !== preg_match(self::CODE, $code)) {
                $this->refuse("$path.code", "\"$code\" is not a code (capital letters, digits and underscores)");
            }
            if (isset($seen[$code])) {
                $this->refuse("$path.code", "$code is already used by another component");
            }
            $seen[$code] = true;

            $kind = TaxKind::from($this->string($node, 'kind', "$path.kind"));
            $family = TaxFamily::from($this->string($node, 'family', "$path.family"));
            if ($family->kind() !== $kind) {
                $this->refuse("$path.family", "a {$family->value} tax is a {$family->kind()->value}, not a {$kind->value}");
            }
            $entersVatBase = $this->bool($node, 'enters_vat_base', "$path.enters_vat_base");
            if ($entersVatBase && !$family->mayEnterVatBase()) {
                $this->refuse("$path.enters_vat_base", "only a levy enters the VAT base, not a {$family->value} tax");
            }

            $rate = $this->decimalOrNull($node, 'rate', "$path.rate", self::RATE);
            $amount = $this->decimalOrNull($node, 'amount', "$path.amount", self::AMOUNT, $minorUnit);
            $threshold = $this->decimalOrNull($node, 'threshold', "$path.threshold", self::AMOUNT, $minorUnit);
            $this->requirePresence($path, 'rate', $rate, TaxKind::FixedDocument !== $kind, $kind);
            $this->requirePresence($path, 'amount', $amount, TaxKind::FixedDocument === $kind, $kind);
            $this->requirePresence($path, 'threshold', $threshold, TaxKind::WithholdingTotal === $kind, $kind);

            $components[] = new PresetTaxComponent(
                $code,
                $this->names($node, "$path.names"),
                $kind,
                $family,
                $rate,
                $amount,
                $threshold,
                $entersVatBase,
                $this->bool($node, 'is_default', "$path.is_default"),
                ($i + 1) * 10,
            );
        }

        return $components;
    }

    /**
     * @param array<mixed> $nodes
     *
     * @return list<PresetRegime>
     */
    private function regimes(array $nodes, string $section): array
    {
        $regimes = [];
        $seen = [];
        foreach (array_values($nodes) as $i => $node) {
            $path = "$section.$i";
            $node = $this->asNode($node, $path);
            $code = $this->string($node, 'code', "$path.code");
            if (1 !== preg_match(self::REGIME_CODE, $code)) {
                $this->refuse("$path.code", "\"$code\" is not a regime code (lower-case letters, digits and underscores)");
            }
            if (isset($seen[$code])) {
                $this->refuse("$path.code", "$code is already used by another regime");
            }
            $seen[$code] = true;

            $families = [];
            foreach ($this->strings($node, 'excluded_families', "$path.excluded_families") as $family) {
                $families[] = TaxFamily::tryFrom($family) ?? $this->refuse("$path.excluded_families", "\"$family\" is not a tax family");
            }
            $mentionKey = null === ($node['mention_key'] ?? null) ? null : $this->translationKey($node, 'mention_key', "$path.mention_key");

            [$vatCategory, $vatExemptionCode] = $this->vatExemption($node, $path);
            if (null !== $vatCategory && !\in_array(TaxFamily::Vat, $families, true)) {
                $this->refuse("$path.vat_category", 'belongs to a regime that excludes the vat family');
            }

            // What the customer hands over to buy under the regime: a company's own regime is never bought under.
            $attestation = $this->bool($node, 'purchase_attestation', "$path.purchase_attestation");
            if ($attestation && 'customer_tax_regimes' !== $section) {
                $this->refuse("$path.purchase_attestation", 'is a customer regime\'s: the company buys under none of its own');
            }

            $regimes[] = new PresetRegime($code, $this->translationKey($node, 'label_key', "$path.label_key"), $families, $mentionKey, ($i + 1) * 10, $vatCategory, $vatExemptionCode, $attestation);
        }

        return $regimes;
    }

    /**
     * A regime's EN 16931 VAT category and VATEX code, both or neither: a category under which no VAT is charged, and a
     * code from the CEF VATEX list's shape (the list itself is checked by the validator that receives the invoice).
     *
     * @param array<mixed> $node
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function vatExemption(array $node, string $path): array
    {
        $category = null === ($node['vat_category'] ?? null) ? null : $this->string($node, 'vat_category', "$path.vat_category");
        $code = null === ($node['vat_exemption_code'] ?? null) ? null : $this->string($node, 'vat_exemption_code', "$path.vat_exemption_code");
        if (null === $category && null !== $code) {
            $this->refuse("$path.vat_category", 'must be declared beside vat_exemption_code');
        }
        if (null !== $category && null === $code) {
            $this->refuse("$path.vat_exemption_code", 'must be declared beside vat_category');
        }
        if (null !== $category && !\in_array($category, PresetRegime::VAT_CATEGORIES_WITHOUT_VAT, true)) {
            $this->refuse("$path.vat_category", \sprintf('"%s" is not a VAT category under which no VAT is charged (%s)', $category, implode(', ', PresetRegime::VAT_CATEGORIES_WITHOUT_VAT)));
        }
        if (null !== $code && 1 !== preg_match(self::VATEX_CODE, $code)) {
            $this->refuse("$path.vat_exemption_code", \sprintf('"%s" is not a VATEX code (VATEX-, a two-letter scope, then capitals, digits and hyphens)', $code));
        }

        return [$category, $code];
    }

    /** @param array<mixed> $config */
    private function invoiceFields(array $config): PresetInvoiceFields
    {
        $fields = \is_array($config['invoice_fields'] ?? null) ? $config['invoice_fields'] : [];
        $debits = \is_array($fields['vat_on_debits'] ?? null) ? $fields['vat_on_debits'] : null;
        $mentionKey = null === $debits ? null : $this->string($debits, 'mention_key', 'invoice_fields.vat_on_debits.mention_key');
        if (null !== $mentionKey && 1 !== preg_match(self::TRANSLATION_KEY, $mentionKey)) {
            $this->refuse('invoice_fields.vat_on_debits.mention_key', "\"$mentionKey\" is not a key under fiscal.");
        }

        $scope = null === $debits ? PresetInvoiceFields::EVERY_INVOICE : $this->string($debits, 'mention_scope', 'invoice_fields.vat_on_debits.mention_scope');

        $stamp = \is_array($fields['stamp_on_declaration'] ?? null) ? $fields['stamp_on_declaration'] : null;
        [$stampKey, $authorizedKey] = null === $stamp ? [null, null] : [
            $this->translationKey($stamp, 'mention_key', 'invoice_fields.stamp_on_declaration.mention_key'),
            $this->translationKey($stamp, 'authorized_mention_key', 'invoice_fields.stamp_on_declaration.authorized_mention_key'),
        ];

        return new PresetInvoiceFields(true === ($fields['operation_category'] ?? false), $mentionKey, $scope, $stampKey, $authorizedKey, true === ($fields['exemption_mentions'] ?? false));
    }

    /**
     * @param array<mixed> $config
     *
     * @return list<string>
     */
    private function mentions(array $config): array
    {
        $mentions = \is_array($config['mentions'] ?? null) ? $config['mentions'] : [];
        $keys = [];
        foreach ($this->strings($mentions + ['invoice' => []], 'invoice', 'mentions.invoice') as $i => $key) {
            if (1 !== preg_match(self::TRANSLATION_KEY, $key)) {
                $this->refuse("mentions.invoice.$i", "\"$key\" is not a key under fiscal.");
            }
            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * @param array<mixed> $nodes
     *
     * @return array<string, PresetNumbering>
     */
    private function numbering(array $nodes): array
    {
        $numbering = [];
        foreach ($nodes as $type => $node) {
            $path = "numbering.$type";
            $node = $this->asNode($node, $path);
            $format = $this->string($node, 'format', "$path.format");
            try {
                new NumberFormat($format);
            } catch (InvalidNumbering $refused) {
                $this->refuse("$path.format", $refused->getMessage());
            }
            $numbering[(string) $type] = new PresetNumbering($format, $this->string($node, 'reset', "$path.reset"));
        }

        return $numbering;
    }

    /** @param array<mixed> $node */
    private function establishment(array $node): PresetEstablishment
    {
        $pattern = $this->string($node, 'code_pattern', 'establishment.code_pattern');
        if (false === @preg_match("\x01".$pattern."\x01u", '')) {
            $this->refuse('establishment.code_pattern', 'is not a valid regular expression');
        }
        $default = $this->string($node, 'default_code', 'establishment.default_code');
        if (1 !== preg_match("\x01".$pattern."\x01u", $default) || 1 !== preg_match(Establishment::CODE, $default)) {
            $this->refuse('establishment.default_code', "\"$default\" matches neither the code pattern nor the shape of an establishment code");
        }

        return new PresetEstablishment($default, $pattern);
    }

    /**
     * @param array<mixed> $nodes
     *
     * @return list<PresetUnit>
     */
    private function units(array $nodes): array
    {
        $units = [];
        $seen = [];
        foreach (array_values($nodes) as $i => $node) {
            $path = "units.$i";
            $node = $this->asNode($node, $path);
            $code = $this->string($node, 'code', "$path.code");
            if (1 !== preg_match(self::UNIT_CODE, $code)) {
                $this->refuse("$path.code", "\"$code\" is not a UN/ECE Recommendation 20 code");
            }
            if (isset($seen[$code])) {
                $this->refuse("$path.code", "$code is already used by another unit");
            }
            $seen[$code] = true;
            $units[] = new PresetUnit($code, $this->names($node, "$path.names"), $this->int($node, 'decimals', "$path.decimals"), ($i + 1) * 10);
        }

        return $units;
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<string, string>
     */
    private function names(array $node, string $path): array
    {
        $names = $this->node($node, 'names', $path);
        $out = [];
        foreach ($this->languages as $language) {
            $out[$language] = $this->string($names, $language, "$path.$language");
        }

        return $out;
    }

    private function requirePresence(string $path, string $field, ?string $value, bool $required, TaxKind $kind): void
    {
        if ($required && null === $value) {
            $this->refuse("$path.$field", "a {$kind->value} tax needs a $field");
        }
        if (!$required && null !== $value) {
            $this->refuse("$path.$field", "a {$kind->value} tax has no $field");
        }
    }

    /** @param array<mixed> $node */
    private function decimalOrNull(array $node, string $key, string $path, string $shape, ?int $maxDecimals = null): ?string
    {
        $value = $node[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || 1 !== preg_match($shape, $value, $match)) {
            $this->refuse($path, 'must be a quoted decimal that fits its column');
        }
        if (null !== $maxDecimals && \strlen($match[2] ?? '') > $maxDecimals) {
            $this->refuse($path, "may carry at most $maxDecimals decimals, the currency's");
        }

        return $value;
    }

    /** @param array<mixed> $node */
    private function translationKey(array $node, string $key, string $path): string
    {
        $value = $this->string($node, $key, $path);
        if (1 !== preg_match(self::TRANSLATION_KEY, $value)) {
            $this->refuse($path, "\"$value\" is not a key under fiscal.");
        }

        return $value;
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private function node(array $node, string $key, string $path): array
    {
        return $this->asNode($node[$key] ?? null, $path);
    }

    /** @return array<mixed> */
    private function asNode(mixed $value, string $path): array
    {
        return \is_array($value) ? $value : $this->refuse($path, 'must be a mapping or a list');
    }

    /** @param array<mixed> $node */
    private function string(array $node, string $key, string $path): string
    {
        $value = $node[$key] ?? null;

        return \is_string($value) && '' !== $value ? $value : $this->refuse($path, 'must be a non-empty string');
    }

    /** @param array<mixed> $node */
    private function int(array $node, string $key, string $path): int
    {
        $value = $node[$key] ?? null;

        return \is_int($value) ? $value : $this->refuse($path, 'must be an integer');
    }

    /** @param array<mixed> $node */
    private function bool(array $node, string $key, string $path): bool
    {
        $value = $node[$key] ?? null;

        return \is_bool($value) ? $value : $this->refuse($path, 'must be true or false');
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<string>
     */
    private function strings(array $node, string $key, string $path): array
    {
        $out = [];
        foreach ($this->node($node, $key, $path) as $i => $value) {
            $out[] = \is_string($value) ? $value : $this->refuse("$path.$i", 'must be a string');
        }

        return $out;
    }

    private function refuse(string $path, string $rule): never
    {
        throw new InvalidFiscalPreset("{$this->file}: $path $rule.");
    }
}
