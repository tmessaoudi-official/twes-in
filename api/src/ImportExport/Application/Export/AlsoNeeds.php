<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

/**
 * A list made of more than one module's records, such as who each product is bought from, the products' and the vendors':
 * a company that switched any of them off keeps no such list, and its file is as unknown as the list.
 */
interface AlsoNeeds extends DeclaresExport
{
    /** @return list<string> the keys of the modules it needs beside `module()` */
    public function alsoNeeds(): array;
}
