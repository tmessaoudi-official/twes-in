// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { TranslateService } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { OneAtATime } from '../actions/one-at-a-time';
import { Feedback } from '../feedback/feedback';
import { DurationWords } from '../i18n/duration-pipe';
import { TextsParts } from '../i18n/texts-part';
import { StepUp } from '../step-up/step-up';
import {
  RecordRemovalsApi,
  RemovalRefused,
  restoredOn,
  type RecordInUse,
  type RecordRemoval,
  type RemovalError,
  type MergePreview,
  type RemovedItem,
  type TableCount,
} from './record-removals-api';
import type { RecordMergeDialog, RecordMergeDialogData } from './record-merge-dialog';
import { tableCounts } from './record-tables';
import { RECORDS_TEXTS } from './records-texts';
import { refusedFor, saidAlready, sessionLeft } from '../errors/said-already';
import { sayRefusal } from '../form/refusal-words';
import { FileRestoreRefused, RemovedFilesApi, type RemovedFile } from './removed-files-api';
import { refusalKey } from '../errors/unknown-refusal';
import { loaded } from '../errors/load-failed';
import { failureOf } from '../errors/unknown-refusal-api';
import { ImportJobs } from '../import/import-jobs';
import { LiveChanges } from '../realtime/live-changes';
import { SayEffects } from '../effects/effects-interceptor';

/** The subjects the API lets a person delete, each also the kind its live changes carry. */
export const DELETABLE_SUBJECTS = [
  'vendor',
  'product',
  'product_category',
  'expense_category',
  'expense',
  'customer',
  'contact',
  'invoice',
  'quote',
  'delivery_note',
  'purchase_order',
  'payment_instrument',
  'recurring_invoice',
  'recurring_expense',
  'price_list',
  'customer_group',
  'stock_location',
  'venue_area',
  'establishment',
] as const;

/** The refusals of an undo sent again, each the outcome it already had. */
const ALREADY_UNDONE: Partial<Record<RemovalError, string>> = {
  removal_restored: 'records.restored_already',
  merge_undone: 'records.merge_undone_already',
};

/** The columns a merge refusal names in words, each saying how the records differ; any other gets the plain refusal. */
const MISMATCH_COLUMNS = ['identifiers'] as const;

/**
 * What a module refuses a merge for, each said in words: a receipt waiting for its cost, goods only whoever reads
 * costs carries, a serial number the record kept already holds, a lot of one code dated otherwise, customers that
 * each have a main contact where the company chose not to merge them so.
 */
const MERGE_REFUSALS = [
  'cost_pending',
  'costs_unseen',
  'serial_held',
  'lot_dated_otherwise',
  'main_contacts',
] as const;

/**
 * Deleting or merging records and putting them back, the same on every screen that does either: nothing asks first, since the toast
 * offers « Annuler » and « Récemment supprimés » keeps the delete a day (undo first, preview the rest); a record still
 * in use refuses the whole delete, the toast naming what uses each. The tab hears its own change, which the API tells
 * every other tab.
 */
@Injectable({ providedIn: 'root' })
export class RecordDeletes {
  private readonly api = inject(RecordRemovalsApi);
  private readonly files = inject(RemovedFilesApi);
  private readonly feedback = inject(Feedback);
  private readonly durations = inject(DurationWords);
  private readonly translate = inject(TranslateService);
  private readonly stepUp = inject(StepUp);
  private readonly dialog = inject(MatDialog);
  private readonly texts = inject(TextsParts);
  private readonly jobs = inject(ImportJobs);
  private readonly effects = inject(SayEffects);
  private readonly live = inject(LiveChanges);
  /** The deletes on their way: nothing marks the screen busy while their words are fetched, so a second press is dropped. */
  private readonly removing = new Set<string>();
  /** One merge offered at a time: its preview and its dialog are fetched before anything shows. */
  private readonly offering = new OneAtATime();

  /** Deletes the records, all of them or none; answers whether they went. */
  async remove(
    companyId: string,
    subject: string,
    items: readonly RemovedItem[],
  ): Promise<boolean> {
    const asked = [companyId, subject, ...items.map((item) => item.id)].join(' ');
    if (this.removing.has(asked)) return false;
    this.removing.add(asked);
    try {
      await this.words();
      const removal = await this.api.remove(
        companyId,
        subject,
        items.map((item) => item.id),
      );
      // Each key written out in full: the outcome gate reads them in the call.
      const one = this.only(removal);
      this.feedback.effect(
        one === null ? 'records.deleted_many' : 'records.deleted_one',
        this.params(removal),
        'annulable',
        {
          key: 'records.undo',
          run: () => void this.restore(companyId, removal),
        },
      );
      return true;
    } catch (error) {
      this.refused(error);
      return false;
    } finally {
      this.removing.delete(asked);
    }
  }

  /** Fetches the merge dialog when first asked; a spec hands it a fetch that fails. */
  readonly mergeDialog = (): Promise<{ RecordMergeDialog: typeof RecordMergeDialog }> =>
    import('./record-merge-dialog');

  /**
   * Asks which of the records is kept, saying what the merge does to each of the others, then merges them into it;
   * answers whether they went, false too when the person merged nothing.
   */
  offerMerge(companyId: string, data: RecordMergeDialogData): Promise<boolean> {
    return this.offered(() => this.askThenMerge(companyId, data));
  }

  private async askThenMerge(companyId: string, data: RecordMergeDialogData): Promise<boolean> {
    // The dialog is loaded when first asked, as no page opens it on arrival; a part that could not be fetched is the
    // network, said as the words' failure is.
    let component: typeof RecordMergeDialog;
    try {
      await this.words();
      component = (await loaded(this.mergeDialog)).RecordMergeDialog;
    } catch (error) {
      this.refused(error);
      return false;
    }
    const ref = this.dialog.open<RecordMergeDialog, RecordMergeDialogData, RemovedItem | null>(
      component,
      { data, autoFocus: 'first-tabbable' },
    );
    const kept = await firstValueFrom(ref.afterClosed());
    if (kept === null || kept === undefined) return false;
    return this.merge(
      companyId,
      data.subject,
      kept,
      data.candidates.filter((candidate) => candidate.id !== kept.id),
    );
  }

  /**
   * Asks the API what merging these records would move and leave, then offers the merge as `offerMerge` does; answers
   * whether they went. A subject whose screen does not already know what names each record uses this one.
   */
  async offerMergeOf(
    companyId: string,
    subject: string,
    ids: readonly string[],
    shape: { readonly settings: boolean; readonly aliased: boolean },
  ): Promise<boolean> {
    return this.offered(() => this.previewThenOffer(companyId, subject, ids, shape));
  }

  /** False for a second press while the first is still being prepared or asked. */
  private async offered(offer: () => Promise<boolean>): Promise<boolean> {
    let went = false;
    await this.offering.run(async () => {
      went = await offer();
    });
    return went;
  }

  private async previewThenOffer(
    companyId: string,
    subject: string,
    ids: readonly string[],
    shape: { readonly settings: boolean; readonly aliased: boolean },
  ): Promise<boolean> {
    let candidates: MergePreview[];
    try {
      await this.words();
      candidates = await this.api.previewMerge(companyId, subject, ids);
    } catch (error) {
      this.refused(error);
      return false;
    }
    return this.askThenMerge(companyId, { subject, candidates, ...shape });
  }

  /**
   * Merges the records into the one kept, all of them or none, once who is at the screen is proved; answers whether
   * they went. The toast offers « Annuler », which undoes the merge as « Récemment supprimés » does.
   */
  async merge(
    companyId: string,
    subject: string,
    kept: RemovedItem,
    items: readonly RemovedItem[],
  ): Promise<boolean> {
    try {
      await this.words();
      const merge = await this.proved(() =>
        this.api.merge(
          companyId,
          subject,
          kept.id,
          items.map((item) => item.id),
        ),
      );
      const one = this.only(merge);
      this.feedback.effect(
        one === null ? 'records.merged_many' : 'records.merged_one',
        { ...this.params(merge), kept: kept.label },
        'annulable',
        {
          key: 'records.undo',
          run: () => void this.restore(companyId, merge),
        },
      );
      return true;
    } catch (error) {
      this.refused(error);
      return false;
    }
  }

  /**
   * Puts back what a delete took, as it was, undoes a merge, or stands an import taken back again, which the worker
   * does; answers whether it came back.
   */
  async restore(companyId: string, removal: Pick<RecordRemoval, 'id' | 'kind'>): Promise<boolean> {
    try {
      await this.words();
      if (removal.kind === 'import') return await this.restoreImport(companyId, removal.id);
      const restored = await this.proved(() => this.api.restore(companyId, removal.id));
      if (restored.kind === 'merge') {
        this.feedback.success('records.merge_undone', { kept: restored.kept.label });
        return true;
      }
      this.feedback.success(
        this.only(restored) === null ? 'records.restored_many' : 'records.restored_one',
        this.params(restored),
      );
      return true;
    } catch (error) {
      // A second « Rétablir » (a double click, a retry after a lost answer) finds it undone already: that is the
      // outcome the person asked for, said as such, and the page reloads to show it.
      const already =
        error instanceof RemovalRefused && typeof error.code === 'string'
          ? ALREADY_UNDONE[error.code]
          : undefined;
      if (already !== undefined) {
        this.feedback.success(already);
        return true;
      }
      this.refused(error, true);
      return false;
    }
  }

  /**
   * Stands an import taken back again, on the worker: the restore asked, then its job followed to its end, a proof that
   * lapsed before it ran asked again and the restore sent again. What it did beyond the records (the changes kept, the
   * links and places not put back) is said after it. A second press waits on the same job, which the first says.
   */
  private async restoreImport(companyId: string, removalId: string): Promise<boolean> {
    const ended = await this.proved(async () => {
      const id = await this.api.restoreImport(companyId, removalId);
      const followed = await this.jobs.until(id, () => this.api.restoreJob(companyId, id), {
        transient: (error) =>
          !sessionLeft(error) && error instanceof RemovalRefused && error.code === 'network',
      });
      if (followed === null) return null;
      restoredOn(followed.job);
      return followed;
    });
    if (ended === null || !ended.first) return ended !== null;
    this.feedback.success('records.import_restored');
    this.effects.say(ended.job.effects);
    return true;
  }

  /**
   * Puts a file taken off back on its record from « Récemment supprimés », through the record's own rules: a record full
   * again, gone, or refusing the move (an expense recorded since) is said, and the bin reads again either way.
   */
  async restoreFile(file: RemovedFile): Promise<boolean> {
    try {
      await this.words();
      await this.files.restore(file);
      this.feedback.success('records.recent.file_restored', { name: file.name });
      return true;
    } catch (error) {
      if (saidAlready(error)) return false;
      const refusal =
        error instanceof FileRestoreRefused
          ? error
          : refusedFor(error, new FileRestoreRefused(failureOf(error)));
      const reason = refusal.refusals[0];
      if (reason !== undefined) {
        sayRefusal(this.feedback, this.translate, reason);
      } else {
        const { key, params } = refusalKey('records.errors', refusal.code);
        this.feedback.failure(key, params);
      }
      return false;
    }
  }

  /**
   * Opens the words a delete, a merge and their undo are said in, before anything is asked of the API: the toast is
   * drawn from the root and outlives the page, and a screen whose route did not open them would say keys. Words that
   * cannot be fetched stop the action, which the network would refuse as well, rather than run it unsaid.
   */
  private words(): Promise<void> {
    return this.texts.open(RECORDS_TEXTS);
  }

  /**
   * Runs a call the API may hold back until the person proves who they are (a merge and its undo, a change of many
   * links at once), asking once; a delete is never held back.
   */
  private proved<T>(call: () => Promise<T>): Promise<T> {
    return this.stepUp.retrying(
      call,
      (error) => error instanceof RemovalRefused && error.code === 'step_up_required',
      'step_up.intro_change',
    );
  }

  /** The one record a delete took or a merge folded, named by the toast; several are counted instead. */
  private only(removal: RecordRemoval): RemovedItem | null {
    const [first] = removal.items;
    return removal.items.length === 1 && first !== undefined ? first : null;
  }

  private params(removal: RecordRemoval): Record<string, unknown> {
    const one = this.only(removal);
    return one === null ? { count: removal.items.length } : { name: one.label };
  }

  /**
   * Says why the API refused, unless an interceptor has said it in words already; `undoing` when it refused to put back
   * what a delete or a merge took.
   */
  private refused(error: unknown, undoing = false): void {
    if (saidAlready(error)) return;
    const refusal =
      error instanceof RemovalRefused
        ? error
        : refusedFor(error, new RemovalRefused(failureOf(error)));
    const column = MISMATCH_COLUMNS.find((known) => known === refusal.column);
    if (refusal.code === 'record_used' && refusal.records.length > 0) {
      this.feedback.failure('records.in_use', {
        records: this.list(refusal.records.map((record) => this.usedBy(record))),
      });
    } else if (refusal.code === 'merge_mismatch' && column !== undefined) {
      this.feedback.failure(`records.mismatch.${column}`);
    } else if (refusal.code === 'merge_transacted' && refusal.uses.length > 0) {
      this.feedback.failure('records.traded_since', { uses: this.counted(refusal.uses) });
    } else if (refusal.code === 'merge_alias' && undoing) {
      this.feedback.failure('records.errors.merge_alias_undo');
    } else if (refusal.code === 'not_found' && !undoing) {
      // Sent again after its answer was lost, or dealt with by someone else since: the screen shows what is no longer so.
      this.feedback.failure('records.errors.record_gone');
      this.live.readAgain();
    } else if (
      refusal.code === 'merge_refused' &&
      MERGE_REFUSALS.some((known) => known === refusal.reason)
    ) {
      this.feedback.failure(`records.merge_refused.${refusal.reason}`, { ...refusal.params });
    } else {
      // The time to undo, which `removal_final` names, is the operator's.
      const { key, params } = refusalKey('records.errors', refusal.code);
      this.feedback.failure(key, {
        ...params,
        ...refusal.params,
        duration: this.durations.recordsUndoable(),
      });
    }
  }

  private usedBy(record: RecordInUse): string {
    return this.translate.instant('records.used_by', {
      name: record.label,
      uses: this.counted(record.uses),
    });
  }

  /** « 2 mouvements de stock et 1 commande fournisseur », a table the screens do not name counted as other records. */
  private counted(uses: readonly TableCount[]): string {
    return this.list(
      tableCounts(uses).map(({ key, count }) => this.translate.instant(key, { count })),
    );
  }

  /** « a, b et c » as the screen's language joins a list. */
  private list(parts: readonly string[]): string {
    const language =
      this.translate.getCurrentLang() ?? this.translate.getFallbackLang() ?? undefined;
    return new Intl.ListFormat(language, { type: 'conjunction' }).format(parts);
  }
}
