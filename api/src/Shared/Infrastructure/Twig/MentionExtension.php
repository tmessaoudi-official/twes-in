<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Twig;

use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * `printed_mention`: a legal mention as every document prints it, its wording in the document's language and each value
 * the company typed into it (a rate, a reference, an authorization) in a `<bdi>`, so inside an Arabic page a French
 * reference keeps its own order, as every other typed text does (PdfTypedTextDirectionTest). The wording and the values
 * are escaped; only the `<bdi>` is markup. A mention still waiting for a value is not printed half-written: null.
 *
 * `trans_typed`: `trans` for a printed label or a mail's sentence a typed value is filled into (a credit note's reason, a
 * section's title, a document's number, a company's name), each value in its `<bdi>` the same way. A day or a figure
 * keeps `trans`, and beside a typed value goes in `written`: it stays in the sentence, and a `%count%` there chooses its form.
 */
final class MentionExtension extends AbstractExtension
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function getFunctions(): array
    {
        // A Markup, not `is_safe`: the templates `set` the mention to test it first, and a set value is escaped again.
        return [new TwigFunction('printed_mention', $this->markup(...))];
    }

    public function getFilters(): array
    {
        return [new TwigFilter('trans_typed', $this->label(...))];
    }

    /**
     * @param array<string, string>     $values   by placeholder, `%title%`
     * @param string|null               $language null for the one a mail is being written in
     * @param array<string, int|string> $written  what the document or the mail writes itself, by placeholder
     */
    public function label(string $key, array $values, string $domain, ?string $language = null, array $written = []): Markup
    {
        // The typed values last, in one pass: a name holding `%days%` is a name, never a part of the sentence.
        return new Markup(self::filled($this->translator->trans($key, $written, $domain, $language), $values), 'UTF-8');
    }

    /** @param array<string, string> $values */
    public function markup(string $key, array $values, string $language): ?Markup
    {
        $printed = $this->printed($key, $values, $language);

        return null === $printed ? null : new Markup($printed, 'UTF-8');
    }

    /** @param array<string, string> $values by placeholder, `%reference%` */
    public function printed(string $key, array $values, string $language): ?string
    {
        $wording = $this->translator->trans($key, [], 'fiscal', $language);
        // A filled one may hold a percent sign of its own (« 12 % »): only a placeholder left unfilled counts.
        if (1 === preg_match('/%[a-z_]+%/', strtr($wording, array_fill_keys(array_keys($values), '')))) {
            return null;
        }

        return self::filled($wording, $values);
    }

    /** @param array<string, string> $values */
    private static function filled(string $wording, array $values): string
    {
        return strtr(self::escaped($wording), \array_map(static fn (string $value): string => '<bdi>'.self::escaped($value).'</bdi>', $values));
    }

    private static function escaped(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
