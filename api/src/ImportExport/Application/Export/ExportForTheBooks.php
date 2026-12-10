<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

/**
 * A file an accountant's software or the tax authority takes in as the company's books, a journal, a tax summary or a
 * declaration, rather than a list a person reads: a list's file (`DeclaresExport`) or one the worker makes
 * (`DeclaresMadeFile`), the TEJ declaration. It stands for real records wherever it lands, so a demo, whose documents
 * are worth nothing, never hands one out, as it hands out no Factur-X.
 */
interface ExportForTheBooks
{
}
