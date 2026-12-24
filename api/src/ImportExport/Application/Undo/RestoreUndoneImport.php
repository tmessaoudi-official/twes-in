<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Undo;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\RunImport;
use App\ImportExport\Domain\Repository\ImportRunRepository;
use App\Records\Application\RemovalConflict;
use App\Records\Application\RemovalRestored;
use App\Records\Domain\Model\RecordRemoval;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The bin restores an import's undo: the stock that undo took back comes back with the records, what it wrote back in
 * the records the file changed is written as the file had it, but a cell changed since the undo, which is said, and the
 * import stands again, to be taken back again within its window. Goods counted or gone out since stand in the stock's way, and refuse
 * the whole restore.
 */
final readonly class RestoreUndoneImport implements RemovalRestored, DeclaresAuditActions
{
    /** The file's changes the restore left as they are, changed again since the undo or refused today, with how many. */
    public const string CHANGES_KEPT = 'records.import_changes_kept';
    /**
     * The records whose values the restore wrote again lead to something to look at, as the file's report said when it
     * was imported (the drafts a customer's regime refuses): how many, and the first of them by name.
     */
    public const string CHANGES_NOTED = 'records.import_changes_noted';

    /** How many of those records are named: a toast is read in a few seconds. */
    private const int NAMED = 3;

    public function __construct(
        private ImportRunRepository $runs,
        private ImportedStock $stock,
        private ImportCatalogue $imports,
        private PutBackImportChanges $changes,
        private AuditTrail $audit,
        private Transactions $transactions,
        private Effects $saying,
    ) {
    }

    public function restored(Company $company, RecordRemoval $removal, ?Uuid $actorUserId): void
    {
        if (RemovalKind::Import !== $removal->getKind()) {
            return;
        }
        // Inside the restore's own transaction, which this joins.
        $this->transactions->run(function () use ($company, $removal, $actorUserId): void {
            $found = $this->runs->ofUndoRemoval($company->getId(), $removal->getId())
                ?? throw new \LogicException('An import\'s undo made this delete, and keeps its id.');
            $run = $this->runs->lockedOfId($company->getId(), $found->getId())
                ?? throw new \LogicException('The import found a moment ago is there.');
            $undoId = $run->getUndoId() ?? throw new \LogicException('An import undone keeps the id of its undo.');
            try {
                $this->stock->putBack($company, $run->getId(), $undoId, $actorUserId);
            } catch (ImportNotRestored $refused) {
                throw new RemovalConflict('stock_movement', $refused);
            }
            // Once the records are back, so a change pointing at one the file created finds it.
            $changes = $this->changes->putBack($company, $this->imports->declaration($run->getSubject()), $this->runs->changedBy($company->getId(), $run->getId()), $actorUserId, forward: true);
            if ([] !== $changes['kept']) {
                $this->saying->said(new Effect(self::CHANGES_KEPT, $run->getId(), ['count' => \count($changes['kept'])]));
            }
            $noted = array_values(array_unique(array_column($changes['noted'], 'label')));
            if ([] !== $noted) {
                $this->saying->said(new Effect(self::CHANGES_NOTED, $run->getId(), ['count' => \count($noted), 'names' => implode(', ', \array_slice($noted, 0, self::NAMED)).(\count($noted) > self::NAMED ? '…' : '')]));
            }
            $run->restored();
            $this->runs->save($run);
            $this->audit->record(new AuditEntry(RunImport::RUN_KIND, $run->getId(), 'import.restored', $actorUserId, [], $company->getId()));
        });
    }

    public function auditActions(): array
    {
        return [
            'import.restored' => new Recorded(RunImport::RUN_KIND, AuditScope::Company),
        ];
    }
}
