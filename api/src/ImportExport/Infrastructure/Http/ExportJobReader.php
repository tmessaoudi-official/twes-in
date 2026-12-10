<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use App\ImportExport\Application\Export\AlsoAsks;
use App\ImportExport\Application\Export\DeclaresExport;
use App\ImportExport\Application\Export\DeclaresMadeFile;
use App\ImportExport\Application\Export\ExportCatalogue;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\MadeFiles;
use App\ImportExport\Application\Export\UnknownExportSubject;
use App\ImportExport\Domain\Model\ImportJob;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Who may still read what came of a file asked for: its job, which the screen follows, and the file itself are judged
 * alike, as the file was asked for. A list's file by the list's permission, a made file (a report, a month's declaration,
 * a printed selection) by its own declaration's, every further permission its screen asks and, for a report, whether the
 * person may still read its subject: one lost since is answered as a file there is not.
 */
final readonly class ExportJobReader
{
    public function __construct(
        private ExportCatalogue $catalogue,
        private MadeFiles $made,
        private CompanyGuard $guard,
    ) {
    }

    /**
     * @return array{Company, DeclaresExport|DeclaresMadeFile} the company acted for and what declares the file
     *
     * @throws NotFoundHttpException when the person may no longer read it
     */
    public function read(ImportJob $job, Uuid $companyPath): array
    {
        try {
            if ($job->isMadeFile()) {
                $company = $this->guard->companyForActing($companyPath, $this->made->declaration($job->getSubject())->permission());
                $declaration = $this->made->declarationFor($job->getSubject(), $company);
            } else {
                $company = $this->guard->companyForActing($companyPath, $this->catalogue->declaration($job->getSubject())->permission());
                $declaration = $this->catalogue->declarationFor($job->getSubject(), $company);
            }
        } catch (UnknownExportSubject $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        }
        foreach ($declaration instanceof AlsoAsks ? $declaration->alsoAsks() : [] as $also) {
            if (!$this->guard->may($company, $also)) {
                throw new NotFoundHttpException('Not found.');
            }
        }
        $options = $job->getOptions();
        $query = \is_array($options['query'] ?? null) ? $options['query'] : [];
        if ($declaration instanceof DeclaresMadeFile && !$declaration->readable($company, new ExportQuery($query))) {
            throw new NotFoundHttpException('Not found.');
        }

        return [$company, $declaration];
    }
}
