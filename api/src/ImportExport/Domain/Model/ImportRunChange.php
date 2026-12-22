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
use Symfony\Component\Uid\Uuid;

/**
 * One record an import found again and changed, by its table and id, with each cell before and after as the file
 * writes it: « Annuler cet import » writes the cells back as they were, and the bin's restore of that undo writes them
 * as the file had them. The cells hold what the record held (an e-mail, a phone), so they are let go once the import's
 * undo can no longer be asked for or restored.
 */
#[ORM\Entity]
#[ORM\Table(name: 'import_run_change')]
#[ORM\Index(name: 'idx_import_run_change_run', columns: ['run_id'])]
class ImportRunChange implements CompanyOwned
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\ManyToOne(targetEntity: ImportRun::class)]
    #[ORM\JoinColumn(name: 'run_id', nullable: false, onDelete: 'CASCADE')]
    private ImportRun $run;

    #[ORM\Column(length: 63)]
    private string $tableName;

    #[ORM\Column(type: 'uuid')]
    private Uuid $recordId;

    /** @var array<string, string> the cells the row was found again by, which name the record once it is gone */
    #[ORM\Column(type: 'json')]
    private array $identity;

    /** @var list<array{column: string, before: string, after: string}> each cell changed, in the order of the columns */
    #[ORM\Column(type: 'json')]
    private array $changes;

    /**
     * @param array<string, string>                                      $identity
     * @param list<array{column: string, before: string, after: string}> $changes
     */
    public function __construct(Company $company, ImportRun $run, string $tableName, Uuid $recordId, array $identity, array $changes)
    {
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/D', $tableName)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a table name.', $tableName));
        }
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->run = $run;
        $this->tableName = $tableName;
        $this->recordId = $recordId;
        $this->identity = $identity;
        $this->changes = $changes;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }
}
