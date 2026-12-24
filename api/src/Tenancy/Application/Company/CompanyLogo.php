<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Company;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Files\Application\AttachmentRefused;
use App\Files\Application\Attachments;
use App\Files\Application\Files;
use App\Files\Application\Pictures;
use App\Files\Application\StoredFileCorrupted;
use App\Files\Application\StoredFileMissing;
use App\Files\Domain\Model\Attachment;
use App\Files\Domain\Model\StoredFile;
use App\Shared\Application\Transactions;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Symfony\Component\Uid\Uuid;

/**
 * The mark a company prints on its documents and shows in its switcher: one picture, kept as an attachment of the
 * company so it lives in the same storage as every other file. Only a raster picture is kept, read from its bytes:
 * a vector file can carry a script, and a logo is shown on pages and rendered by a browser engine. Replacing or
 * removing it takes the old one off rather than deleting it: it waits in « Récemment supprimés » for the company's
 * window, as every file taken off a record does, and putting it back makes it the logo again, the one in place then
 * waiting in its turn, so no step loses a picture the company may not have kept elsewhere. What a camera or an editor
 * wrote in it (where it was taken, by whom) is left out when it is kept, and again when it is printed, for a logo kept
 * before that: a renderer puts a JPEG's bytes whole in the PDF, which goes to every customer.
 */
final readonly class CompanyLogo implements DeclaresAuditActions
{
    public const string SUBJECT = 'company_logo';
    public const string CHANGED = 'company.logo_changed';
    public const string REMOVED = 'company.logo_removed';
    public const string RESTORED = 'company.logo_restored';
    public const int MAX_BYTES = 2 * 1024 * 1024;
    /** A picture beyond this is not a logo, and a renderer asked to scale one this large is a cost nobody chose. */
    public const int MAX_SIDE = 4000;
    private const array TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    public function __construct(
        private Attachments $attachments,
        private AuditTrail $audit,
        private Transactions $transactions,
        private Files $files,
        private Pictures $pictures,
        private CompanyRepository $companies,
        private CompanyChanges $changes,
    ) {
    }

    /**
     * @throws AttachmentRefused
     * @throws CompanyNotFound
     */
    public function set(Company $company, string $originalName, string $contents, ?Uuid $actorUserId): Attachment
    {
        self::check($contents);
        $contents = $this->pictures->withoutMetadata($contents) ?? throw self::noPicture('cut short or damaged');

        return $this->transactions->run(function () use ($company, $originalName, $contents, $actorUserId): Attachment {
            $this->hold($company);
            $this->takeOff($company);
            $attachment = $this->attachments->attach($company, self::SUBJECT, $company->getId(), $originalName, $contents, $actorUserId);
            $this->audit->record(new AuditEntry(CreateCompany::ENTITY_TYPE, $company->getId(), self::CHANGED, $actorUserId, [], $company->getId()));
            $this->changes->said($company, self::CHANGED);

            return $attachment;
        });
    }

    public function current(Company $company): ?Attachment
    {
        return $this->attachments->of($company, self::SUBJECT, $company->getId())[0] ?? null;
    }

    /**
     * The version of each company's logo, in one read: the id of its stored file, which changes with the logo.
     *
     * @param list<Uuid> $companyIds
     *
     * @return array<string, string> by company id (RFC 4122), only for the companies that have a logo
     */
    public function versionsOf(array $companyIds): array
    {
        return $this->attachments->fileIdsOf(self::SUBJECT, $companyIds);
    }

    /** The stored file of the company's logo now, which a document issued, validated or sent keeps; null with none. */
    public function currentFile(Company $company): ?StoredFile
    {
        return $this->current($company)?->getFile();
    }

    /**
     * The logo a page of a document prints, as a `data:` URI: the one its design kept, or the company's as it is now
     * when the design kept none (a draft, a preview, a reprint in today's look, a document kept before logos were).
     * A kept file that can no longer be read prints no logo rather than today's, which the document never showed.
     */
    public function printed(Company $company, DocumentDesign $design): ?string
    {
        if (null === $design->logo) {
            return $this->dataUri($company);
        }
        $file = null === $design->logo->fileId ? null : $this->files->ofIdInCompany($company->getId(), $design->logo->fileId);
        if (null === $file) {
            return null;
        }
        try {
            return $this->asUri($file->getMime(), $this->files->contents($file));
        } catch (StoredFileMissing|StoredFileCorrupted) {
            return null;
        }
    }

    /** The picture as bytes, or null when the company has none or its stored file cannot be read. */
    public function contentsOf(Company $company): ?string
    {
        $current = $this->current($company);
        if (null === $current) {
            return null;
        }
        try {
            return $this->attachments->contents($current);
        } catch (StoredFileMissing|StoredFileCorrupted) {
            return null;
        }
    }

    /** The picture as a `data:` URI, which a document renderer with no network reads in place; null when there is none. */
    public function dataUri(Company $company): ?string
    {
        $current = $this->current($company);
        $contents = null === $current ? null : $this->contentsOf($company);

        return null === $current || null === $contents ? null : $this->asUri($current->getFile()->getMime(), $contents);
    }

    /** A logo kept before its blocks were read, and that does not read to its end, is printed as it always was. */
    private function asUri(string $mime, string $contents): string
    {
        return \sprintf('data:%s;base64,%s', $mime, base64_encode($this->pictures->withoutMetadata($contents) ?? $contents));
    }

    /**
     * The logo taken off, which waits to be put back; null when the company had none.
     *
     * @throws CompanyNotFound
     */
    public function remove(Company $company, ?Uuid $actorUserId): ?Attachment
    {
        return $this->transactions->run(function () use ($company, $actorUserId): ?Attachment {
            $this->hold($company);
            $removed = $this->takeOff($company);
            if (null !== $removed) {
                $this->audit->record(new AuditEntry(CreateCompany::ENTITY_TYPE, $company->getId(), self::REMOVED, $actorUserId, [], $company->getId()));
                $this->changes->said($company, self::REMOVED);
            }

            return $removed;
        });
    }

    /**
     * Makes a logo taken off the company's logo again; the one in place, if any, is taken off and waits in its turn.
     * Null when the company never had that logo.
     *
     * @throws AttachmentRefused
     * @throws CompanyNotFound
     */
    public function restore(Company $company, Uuid $id, ?Uuid $actorUserId): ?Attachment
    {
        return $this->transactions->run(function () use ($company, $id, $actorUserId): ?Attachment {
            $this->hold($company);
            $current = $this->current($company);
            if (null !== $current && $current->getId()->equals($id)) {
                return $current;
            }
            $restored = $this->attachments->restore($company, self::SUBJECT, $company->getId(), $id);
            if (null === $restored) {
                return null;
            }
            foreach ($this->attachments->of($company, self::SUBJECT, $company->getId()) as $other) {
                if (!$other->getId()->equals($id)) {
                    $this->attachments->detach($other);
                }
            }
            $this->audit->record(new AuditEntry(CreateCompany::ENTITY_TYPE, $company->getId(), self::RESTORED, $actorUserId, [], $company->getId()));
            $this->changes->said($company, self::RESTORED);

            return $restored;
        });
    }

    /**
     * One change of the logo at a time: nothing but the reading of what is in place makes it one, so two changes that read
     * it at once would each leave their own picture and the documents would go on printing the older.
     *
     * @throws CompanyNotFound
     */
    private function hold(Company $company): void
    {
        $this->companies->lockedOfId($company->getId()) ?? throw new CompanyNotFound('No such company.');
    }

    /** Takes the logo in place off, kept so that it can be put back; null when there was none. */
    private function takeOff(Company $company): ?Attachment
    {
        $taken = null;
        foreach ($this->attachments->of($company, self::SUBJECT, $company->getId()) as $attachment) {
            $this->attachments->detach($attachment);
            $taken ??= $attachment;
        }

        return $taken;
    }

    /** @throws AttachmentRefused */
    private static function check(string $contents): void
    {
        if ('' === $contents) {
            throw new AttachmentRefused('The file is empty.', AttachmentRefused::EMPTY);
        }
        if (\strlen($contents) > self::MAX_BYTES) {
            throw new AttachmentRefused(\sprintf('A logo is at most %d KB.', intdiv(self::MAX_BYTES, 1024)), AttachmentRefused::TOO_LARGE, ['bytes' => self::MAX_BYTES]);
        }
        $type = (string) (new \finfo(\FILEINFO_MIME_TYPE))->buffer($contents);
        $size = \in_array($type, self::TYPES, true) ? @getimagesizefromstring($contents) : false;
        if (false === $size) {
            throw self::noPicture('' === $type ? 'unknown' : $type);
        }
        if ($size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
            throw new AttachmentRefused(\sprintf('A logo is at most %d pixels on a side.', self::MAX_SIDE), AttachmentRefused::TOO_WIDE, ['pixels' => self::MAX_SIDE]);
        }
    }

    private static function noPicture(string $found): AttachmentRefused
    {
        return new AttachmentRefused(\sprintf('A logo is a PNG, JPEG or WebP picture; this file is %s.', $found), AttachmentRefused::TYPE, ['types' => implode(',', self::TYPES)]);
    }

    public function auditActions(): array
    {
        return [
            self::CHANGED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
            self::REMOVED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
            self::RESTORED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
