<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Reports\Infrastructure\Http;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many documents a report's row lists behind its figure (app.reports.documents_shown: ReportDocumentsProvider), the
 * rest said to be there and found in the list or the export, checked when the container is built: ten at least, so a
 * row of a quiet month is checkable on screen; a thousand at most, the read held to what one answer carries.
 */
final class ReportDocumentsBounds implements CompilerPassInterface
{
    public const string SHOWN = 'app.reports.documents_shown';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::SHOWN, 10, 1_000);
    }
}
