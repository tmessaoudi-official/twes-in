<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Domain\Model;

use App\ImportExport\Domain\ValueObject\ImportJobKind;
use App\ImportExport\Domain\ValueObject\ImportJobStatus;
use App\Shared\Domain\Service\CompanyOwned;
use App\Tenancy\Domain\Model\Company;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * What a person asked of the import worker, which runs it for the company and that person: a file sent to be imported
 * or previewed, an import taken back, what that undo took put back, or a list written as a file (`ImportJobKind`). The
 * request checked what it could and kept the rest here; a file's bytes are kept beside it (`import_job_file`), so
 * reading where a job stands never reads them: a file sent, read only by the worker and dropped once the job ends, or
 * the file a list was written as, kept for its person to fetch until the job is forgotten. The worker writes its status, reason,
 * report and what the work said beyond its subject as it ends; the person reads them until the job is forgotten.
 */
#[ORM\Entity]
#[ORM\Table(name: 'import_job')]
#[ORM\Index(name: 'idx_import_job_created', columns: ['created_at'])]
#[ORM\Index(name: 'idx_import_job_target', columns: ['target_id'])]
class ImportJob implements CompanyOwned
{
    /** The option marking a file a module declares, read by `isMadeFile`. */
    private const string MADE_FILE = 'made';

    /** The option keeping the language the job was asked in, read by `language`. */
    private const string LANGUAGE = 'language';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    // A file's by default, so a release that knows only files still writes its jobs on this schema after a rollback.
    #[ORM\Column(length: 16, options: ['default' => 'run'])]
    private string $kind;

    /** The import an undo takes back, or the delete a restore puts back; none for a file. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $targetId = null;

    /** The subject imported: a file's, or the import an undo or a restore is for. */
    #[ORM\Column(length: 32)]
    private string $subject;

    /** Who sent it: the job runs as them, and only they read it. */
    #[ORM\Column(type: 'uuid')]
    private Uuid $accountId;

    /**
     * How the file is read and imported, as the request read it: mode, preview, format, encoding, notation, switches,
     * the answers to its choices and the pairing of its headings; and, of every job, the language it was asked in.
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(type: 'json')]
    private array $options;

    /** The name the file came with, or the one a list's file goes out with; none for an undo or a restore. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $fileName;

    /** The SHA-256 of the file's bytes, in lowercase hexadecimal; none but for a file. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $contentHash;

    /**
     * Whether the person had proved who is at the screen when they sent it, judged as a request judges it: a file that
     * asks for that proof runs on it however long it waited in the queue.
     */
    #[ORM\Column]
    private bool $stepUpProved;

    #[ORM\Column(length: 20)]
    private string $status;

    /** Why it ended as it did, when it was not done: a refusal's or a failure's code. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $reason = null;

    /**
     * What the run said: the report of what was imported or would be, or what refused the file.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $report = null;

    /**
     * What the work said beyond its subject (a margin a cost moved, the cells a restore left as they were), as an answer
     * says it in `X-Effects`, for the screen waiting on the job to say once it ends.
     *
     * @var list<array<string, mixed>>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $effects = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    /**
     * A file sent to be imported or previewed.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(Uuid $id, Company $company, string $subject, Uuid $accountId, array $options, ?string $fileName, ?string $contentHash, string $language, bool $stepUpProved, \DateTimeImmutable $createdAt)
    {
        $this->id = $id;
        $this->kind = ImportJobKind::Run->value;
        $this->company = $company;
        $this->subject = $subject;
        $this->accountId = $accountId;
        $this->options = [...$options, self::LANGUAGE => $language];
        $this->fileName = $fileName;
        $this->contentHash = $contentHash;
        $this->stepUpProved = $stepUpProved;
        $this->status = ImportJobStatus::Queued->value;
        $this->createdAt = $createdAt;
    }

    /** The import of this subject taken back, on the proof judged when it was asked. */
    public static function undo(Uuid $id, Company $company, string $subject, Uuid $accountId, Uuid $runId, string $language, bool $stepUpProved, \DateTimeImmutable $createdAt): self
    {
        return self::for(ImportJobKind::Undo, $id, $company, $subject, $accountId, $runId, $language, $stepUpProved, $createdAt);
    }

    /** What the undo of an import of this subject took, put back, on the proof judged when it was asked. */
    public static function restore(Uuid $id, Company $company, string $subject, Uuid $accountId, Uuid $removalId, string $language, bool $stepUpProved, \DateTimeImmutable $createdAt): self
    {
        return self::for(ImportJobKind::Restore, $id, $company, $subject, $accountId, $removalId, $language, $stepUpProved, $createdAt);
    }

    /**
     * A list written as a file for whoever asked: its subject's search, filters and order and the format, named when
     * asked, on the proof judged then, in the language of the screen it was asked from.
     *
     * @param array<string, mixed> $query
     */
    public static function export(Uuid $id, Company $company, string $subject, Uuid $accountId, string $format, array $query, string $fileName, string $language, bool $stepUpProved, \DateTimeImmutable $createdAt): self
    {
        $job = new self($id, $company, $subject, $accountId, ['format' => $format, 'query' => $query], $fileName, null, $language, $stepUpProved, $createdAt);
        $job->kind = ImportJobKind::Export->value;

        return $job;
    }

    /**
     * A file a module has the worker make (a selection printed), under its parameters and format, named when asked, on
     * the proof judged then: marked so the worker and the fetch read its module's declaration, not a list's.
     *
     * @param array<array-key, mixed> $query
     */
    public static function madeFile(Uuid $id, Company $company, string $subject, Uuid $accountId, string $format, array $query, string $fileName, string $language, bool $stepUpProved, \DateTimeImmutable $createdAt): self
    {
        $job = new self($id, $company, $subject, $accountId, ['format' => $format, 'query' => $query, self::MADE_FILE => true], $fileName, null, $language, $stepUpProved, $createdAt);
        $job->kind = ImportJobKind::Export->value;

        return $job;
    }

    private static function for(ImportJobKind $kind, Uuid $id, Company $company, string $subject, Uuid $accountId, Uuid $targetId, string $language, bool $stepUpProved, \DateTimeImmutable $createdAt): self
    {
        $job = new self($id, $company, $subject, $accountId, [], null, null, $language, $stepUpProved, $createdAt);
        $job->kind = $kind->value;
        $job->targetId = $targetId;

        return $job;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getAccountId(): Uuid
    {
        return $this->accountId;
    }

    /** Whether the file is one a module declares (`madeFile`) rather than a list's own. */
    public function isMadeFile(): bool
    {
        return true === ($this->options[self::MADE_FILE] ?? null);
    }

    /** The language the job was asked in, what it writes written in it; null for a job kept before jobs kept theirs. */
    public function language(): ?string
    {
        $language = $this->options[self::LANGUAGE] ?? null;

        return \is_string($language) ? $language : null;
    }

    /** @return array<string, mixed> */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function getKind(): ImportJobKind
    {
        return ImportJobKind::from($this->kind);
    }

    public function getTargetId(): ?Uuid
    {
        return $this->targetId;
    }

    public function getFileName(): ?string
    {
        return $this->fileName;
    }

    public function getContentHash(): ?string
    {
        return $this->contentHash;
    }

    public function isStepUpProved(): bool
    {
        return $this->stepUpProved;
    }

    public function getStatus(): ImportJobStatus
    {
        return ImportJobStatus::from($this->status);
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    /** @return array<string, mixed>|null */
    public function getReport(): ?array
    {
        return $this->report;
    }

    /** @return list<array<string, mixed>>|null */
    public function getEffects(): ?array
    {
        return $this->effects;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }
}
