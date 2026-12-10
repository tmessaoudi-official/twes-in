<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Domain\Model;

use App\Shared\Domain\Service\CompanyOwned;
use App\Tenancy\Domain\Model\Company;
use Doctrine\ORM\Mapping as ORM;

/**
 * The bytes of a job's file, beside the job so that reading where it stands never loads them, and gone with it. Written
 * and read through DBAL alone (`ImportJobRepository`); mapped so the schema says it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'import_job_file')]
class ImportJobFile implements CompanyOwned
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: ImportJob::class)]
    #[ORM\JoinColumn(name: 'job_id', nullable: false, onDelete: 'CASCADE')]
    private ImportJob $job;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    /** @var resource|string */
    #[ORM\Column(type: 'blob')]
    private mixed $bytes;

    private function __construct(ImportJob $job, string $bytes)
    {
        $this->job = $job;
        $this->company = $job->getCompany();
        $this->bytes = $bytes;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }
}
