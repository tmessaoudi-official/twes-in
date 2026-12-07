<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Texts\Application;

use App\Shared\Domain\ValueObject\KeptWording;
use Symfony\Component\Uid\Uuid;

/**
 * The printed labels worded otherwise in force for a company, which a document keeps when it is issued, validated or
 * sent: the company's own over the installation's, each label the release locks left out, since it prints the
 * release's whatever is kept.
 */
interface PrintedWordings
{
    /** The domain of the printed labels. */
    public const string DOMAIN = 'pdf';

    /** @param string $language the document's language */
    public function inForce(Uuid $companyId, string $language): KeptWording;
}
