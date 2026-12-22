<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Pdf;

use App\Shared\Infrastructure\DependencyInjection\ParameterBounds;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * How many issued documents of one company a quarter-hourly pass stores the missing PDF of is the operator's
 * (app.documents.pdf_catch_up_batch: the invoices' and the delivery notes' passes), within bounds checked when the
 * container is built: at none the pass never stores any, and says nothing; past five hundred it runs over the next one.
 */
final class PdfCatchUpBounds implements CompilerPassInterface
{
    public const string BATCH = 'app.documents.pdf_catch_up_batch';

    public function process(ContainerBuilder $container): void
    {
        ParameterBounds::whole($container, self::BATCH, 1, 500);
    }
}
