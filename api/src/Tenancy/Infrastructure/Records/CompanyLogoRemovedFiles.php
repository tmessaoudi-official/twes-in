<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Records;

use App\Records\Application\RemovedFiles\DeclaresRemovedFiles;
use App\Records\Infrastructure\RemovedFiles\RemovedAttachments;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\CompanyProfileResource;

/** The company's logos taken off, removed or replaced, named by the company itself: it has one logo at a time. */
final readonly class CompanyLogoRemovedFiles implements DeclaresRemovedFiles
{
    public function __construct(private RemovedAttachments $attachments)
    {
    }

    public function kind(): string
    {
        return CompanyLogo::SUBJECT;
    }

    public function permission(): string
    {
        return CompanyProfileResource::WRITE_PERMISSION;
    }

    public function module(): ?string
    {
        return null;
    }

    public function restoreRoute(): string
    {
        return 'api_company_logo_restore';
    }

    public function stillUndoable(Company $company, \DateTimeImmutable $now, \DateInterval $window): array
    {
        // The company is the logo's record, so its route names it once, as companyId.
        return $this->attachments->stillUndoable($company, CompanyLogo::SUBJECT, $now, $window, $this->kind(), $this->restoreRoute(), 'companyId', static fn (array $ids): array => [$company->getId()->toRfc4122() => $company->getName()]);
    }
}
