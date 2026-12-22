<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Texts\Infrastructure\Http;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How long a text's override may be and how many texts a page of the writers' catalogue lists are the operator's
 * (app.texts.max_length, app.texts.catalogue_page_size, app.texts.catalogue_page_max), within bounds checked when the
 * container is built: under a thousand characters the longest screen texts could not be reworded, past ten thousand one
 * is no longer a text on a screen; the writers' list asks for two hundred at once, so the most a page may hold never goes
 * under that, and a page asked no number never holds more.
 */
final class TextCatalogueBounds implements CompilerPassInterface
{
    public const string MAX_LENGTH = 'app.texts.max_length';
    public const string PAGE_SIZE = 'app.texts.catalogue_page_size';
    public const string PAGE_MAX = 'app.texts.catalogue_page_max';
    /** What the writers' list asks for at most (web/src/app/texts/texts-list.ts, held to it by scripts/gates/page-sizes.sh). */
    private const int ASKED_BY_THE_LIST = 200;

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::MAX_LENGTH, 1_000, 10_000);
        ParameterBounds::whole($container, self::PAGE_MAX, self::ASKED_BY_THE_LIST, 1_000);
        ParameterBounds::whole($container, self::PAGE_SIZE, 1, self::ASKED_BY_THE_LIST);
    }
}
