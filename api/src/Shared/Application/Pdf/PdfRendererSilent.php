<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Pdf;

use App\Shared\Application\PdfRenderingFailed;

/** The renderer gave no answer in its time, or could not be reached: it says nothing of the page it was sent. */
final class PdfRendererSilent extends PdfRenderingFailed
{
}
