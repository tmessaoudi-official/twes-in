// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import {
  provideTranslateCompiler,
  provideTranslateService,
  TranslateService,
} from '@ngx-translate/core';
import { Feedback } from '../feedback/feedback';
import { PluralCompiler } from '../i18n/plural-compiler';
import {
  effectToasts,
  failureToasts,
  offeredNext,
  provideQuietFeedback,
  successToasts,
} from '../testing/feedback';
import { LiveChanges } from '../realtime/live-changes';
import type { RecordedFeedback } from '../testing/feedback';
import { MatDialog } from '@angular/material/dialog';
import { of } from 'rxjs';
import { StepUp } from '../step-up/step-up';
import { TextsParts } from '../i18n/texts-part';
import { RecordDeletes } from './record-deletes';
import { SayEffects } from '../effects/effects-interceptor';
import type { SaidEffect } from '../effects/effects';
import type { ImportJobState } from '../import/import-jobs';
import { RecordRemovalsApi, RemovalRefused, type RecordRemoval } from './record-removals-api';
import { FileRestoreRefused, RemovedFilesApi, type RemovedFile } from './removed-files-api';
import { refusedByTheDemo } from '../testing/said-answers';

/** The French texts the refusal is built from; the parity spec holds the shipped files to these keys. */
const FR = {
  records: {
    used_by: '«\u00a0{{name}}\u00a0» figure dans {{uses}}',
    tables: {
      stock_movement:
        '{{count}} {count, plural, one {mouvement de stock} other {mouvements de stock}}',
      purchase_order:
        '{{count}} {count, plural, one {commande fournisseur} other {commandes fournisseurs}}',
      other: '{{count}} {count, plural, one {autre fiche} other {autres fiches}}',
    },
  },
};

const REMOVAL: RecordRemoval = {
  id: 'r1',
  subject: 'vendor',
  kind: 'delete',
  kept: null,
  items: [{ id: 'v1', label: 'F-001 Sotumag' }],
  removedAt: '2026-10-20T04:00:00+00:00',
  effectiveAt: '2026-10-21T04:00:00+00:00',
  state: 'pending',
};

describe('RecordDeletes', () => {
  const api = {
    remove: vi.fn(),
    restore: vi.fn(),
    pending: vi.fn(),
    merge: vi.fn(),
    previewMerge: vi.fn(),
    restoreImport: vi.fn(),
    restoreJob: vi.fn(),
  };
  /** What the work did beyond its subject, as the sayers would hear it. */
  const effects = { say: vi.fn<(said: readonly SaidEffect[]) => void>() };
  const margin: SaidEffect = { kind: 'product.margin_moved', id: 'p1', params: {} };
  /** A job the worker ended, as the API answers it. */
  const restoreEnded = (id: string, end: Partial<ImportJobState>): ImportJobState => ({
    id,
    kind: 'restore',
    subject: 'product',
    status: 'done',
    reason: null,
    report: { ...REMOVAL, subject: 'product', kind: 'import', state: 'restored' },
    effects: [],
    ...end,
  });
  // The real retry over a faked dialog: what is under test is when the proof is asked, not the dialog.
  const dialog = { open: vi.fn() };
  const stepUp = { request: vi.fn(), retrying: StepUp.prototype.retrying };
  const texts = { open: vi.fn() };
  const files = { pending: vi.fn(), restore: vi.fn() };
  let deletes: RecordDeletes;

  beforeEach(() => {
    api.remove.mockReset();
    api.restore.mockReset();
    api.merge.mockReset();
    api.previewMerge.mockReset();
    api.restoreImport.mockReset();
    api.restoreJob.mockReset();
    effects.say.mockReset();
    stepUp.request.mockReset().mockResolvedValue(true);
    texts.open.mockReset().mockResolvedValue(undefined);
    files.restore.mockReset().mockResolvedValue(undefined);
    TestBed.configureTestingModule({
      providers: [
        provideTranslateService({ fallbackLang: 'fr' }),
        provideTranslateCompiler(PluralCompiler),
        provideQuietFeedback(),
        { provide: RecordRemovalsApi, useValue: api },
        { provide: StepUp, useValue: stepUp },
        { provide: MatDialog, useValue: dialog },
        { provide: TextsParts, useValue: texts },
        { provide: RemovedFilesApi, useValue: files },
        { provide: SayEffects, useValue: effects },
      ],
    });
    const translate = TestBed.inject(TranslateService);
    translate.setTranslation('fr', FR);
    translate.use('fr');
    deletes = TestBed.inject(RecordDeletes);
  });

  const lastParams = (): Record<string, unknown> | undefined =>
    (TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)?.params;

  it('deletes without asking, says it can be taken back, and its « Annuler » puts the record back', async () => {
    api.remove.mockResolvedValue(REMOVAL);
    api.restore.mockResolvedValue({ ...REMOVAL, state: 'restored' });

    expect(await deletes.remove('c1', 'vendor', REMOVAL.items)).toBe(true);

    expect(api.remove).toHaveBeenCalledWith('c1', 'vendor', ['v1']);
    expect(effectToasts()).toEqual(['records.deleted_one:annulable']);
    expect(lastParams()).toEqual({ name: 'F-001 Sotumag' });

    const undo = offeredNext();
    expect(undo?.key).toBe('records.undo');
    undo?.run();
    await vi.waitFor(() => expect(successToasts().at(-1)).toBe('records.restored_one'));
    expect(api.restore).toHaveBeenCalledWith('c1', 'r1');
  });

  // The words are fetched before the API is asked, and nothing marks the screen busy meanwhile.
  it('deletes once what is pressed twice, and another record beside it', async () => {
    api.remove.mockResolvedValue(REMOVAL);

    const first = deletes.remove('c1', 'vendor', REMOVAL.items);
    const again = deletes.remove('c1', 'vendor', REMOVAL.items);
    const other = deletes.remove('c1', 'vendor', [{ id: 'v2', label: 'F-002' }]);

    expect(await Promise.all([first, again, other])).toEqual([true, false, true]);
    expect(api.remove.mock.calls).toEqual([
      ['c1', 'vendor', ['v1']],
      ['c1', 'vendor', ['v2']],
    ]);
    // Over once answered: put back meanwhile, it can be deleted again.
    expect(await deletes.remove('c1', 'vendor', REMOVAL.items)).toBe(true);
  });

  it('puts an undone import back with its stock on the worker, and says what it did beyond its records', async () => {
    api.restoreImport.mockResolvedValue('j1');
    api.restoreJob.mockResolvedValue(restoreEnded('j1', { effects: [margin] }));

    expect(await deletes.restore('c1', { id: 'r1', kind: 'import' })).toBe(true);

    expect(api.restoreImport).toHaveBeenCalledWith('c1', 'r1');
    expect(api.restoreJob).toHaveBeenCalledWith('c1', 'j1');
    expect(api.restore).not.toHaveBeenCalled();
    expect(successToasts()).toEqual(['records.import_restored']);
    expect(effects.say).toHaveBeenCalledExactlyOnceWith([margin]);
  });

  /** A second press waits on the job the first queued, which the API answers again: only the first says its end. */
  it('says a restore pressed twice once', async () => {
    api.restoreImport.mockResolvedValue('j1');
    let finish = (): void => undefined;
    api.restoreJob.mockImplementation(
      () =>
        new Promise<ImportJobState>((resolve) => {
          finish = () => resolve(restoreEnded('j1', { effects: [margin] }));
        }),
    );

    const first = deletes.restore('c1', { id: 'r1', kind: 'import' });
    const second = deletes.restore('c1', { id: 'r1', kind: 'import' });
    await vi.waitFor(() => expect(api.restoreImport).toHaveBeenCalledTimes(2));
    await vi.waitFor(() => expect(api.restoreJob).toHaveBeenCalledTimes(1));
    finish();

    expect(await first).toBe(true);
    expect(await second).toBe(true);
    expect(successToasts()).toEqual(['records.import_restored']);
    expect(effects.say).toHaveBeenCalledTimes(1);
  });

  it('asks the proof a restore job ended on, then queues it again', async () => {
    api.restoreImport.mockResolvedValueOnce('j1').mockResolvedValueOnce('j2');
    api.restoreJob.mockImplementation(async (_companyId: string, id: string) =>
      id === 'j1'
        ? restoreEnded('j1', {
            status: 'step_up_required',
            reason: 'step_up_required',
            report: null,
          })
        : restoreEnded('j2', {}),
    );

    expect(await deletes.restore('c1', { id: 'r1', kind: 'import' })).toBe(true);

    expect(stepUp.request).toHaveBeenCalledTimes(1);
    expect(api.restoreImport).toHaveBeenCalledTimes(2);
    expect(successToasts()).toEqual(['records.import_restored']);
  });

  it('says a restore the worker refused in its words, and one already back as done', async () => {
    api.restoreImport.mockResolvedValue('j1');
    api.restoreJob.mockResolvedValueOnce(
      restoreEnded('j1', { status: 'refused', reason: 'worker_stopped', report: null }),
    );
    expect(await deletes.restore('c1', { id: 'r1', kind: 'import' })).toBe(false);
    expect(failureToasts()).toEqual(['records.errors.worker_stopped']);

    api.restoreImport.mockResolvedValue('j2');
    api.restoreJob.mockResolvedValueOnce(
      restoreEnded('j2', { status: 'refused', reason: 'removal_restored', report: null }),
    );
    expect(await deletes.restore('c1', { id: 'r1', kind: 'import' })).toBe(true);
  });

  it('opens its own words before it asks the API, so a screen that never opened them says the delete in words', async () => {
    const order: string[] = [];
    texts.open.mockImplementation(async (name: string) => void order.push(`texts:${name}`));
    api.remove.mockImplementation(async () => (order.push('remove'), REMOVAL));
    api.restore.mockImplementation(async () => (order.push('restore'), REMOVAL));

    expect(await deletes.remove('c1', 'vendor', [{ id: 'v1', label: 'F-001 Sotumag' }])).toBe(true);
    expect(await deletes.restore('c1', REMOVAL)).toBe(true);

    expect(order).toEqual(['texts:records', 'remove', 'texts:records', 'restore']);
  });

  it('deletes nothing when its words cannot be fetched, as the network refused it', async () => {
    texts.open.mockRejectedValue(new HttpErrorResponse({ status: 0 }));

    expect(await deletes.remove('c1', 'vendor', [{ id: 'v1', label: 'F-001 Sotumag' }])).toBe(
      false,
    );

    expect(api.remove).not.toHaveBeenCalled();
    expect(failureToasts()).toEqual(['records.errors.network']);
  });

  it('counts several records rather than naming them', async () => {
    api.remove.mockResolvedValue({
      ...REMOVAL,
      items: [...REMOVAL.items, { id: 'v2', label: 'F-002 Visserie' }],
    });

    await deletes.remove('c1', 'vendor', REMOVAL.items);

    expect(effectToasts()).toEqual(['records.deleted_many:annulable']);
    expect(lastParams()).toEqual({ count: 2 });
  });

  it('names what still uses each record, in words and counts, when nothing is deleted', async () => {
    api.remove.mockRejectedValue(
      new RemovalRefused('record_used', [
        {
          id: 'v1',
          label: 'F-001 Sotumag',
          uses: [
            { table: 'stock_movement', column: 'vendor_id', count: 2 },
            { table: 'purchase_order', column: 'vendor_id', count: 1 },
            { table: 'something_new', column: 'vendor_id', count: 1 },
          ],
        },
      ]),
    );

    expect(await deletes.remove('c1', 'vendor', REMOVAL.items)).toBe(false);

    expect(failureToasts()).toEqual(['records.in_use']);
    expect(lastParams()).toEqual({
      records:
        '«\u00a0F-001 Sotumag\u00a0» figure dans 2 mouvements de stock, 1 commande fournisseur et 1 autre fiche',
    });
  });

  it('says nothing more of a delete or a restore an interceptor refused in words already', async () => {
    api.remove.mockRejectedValue(refusedByTheDemo(new RemovalRefused('not_found')));
    api.restore.mockRejectedValue(refusedByTheDemo(new RemovalRefused('not_found')));

    expect(await deletes.remove('c1', 'vendor', [{ id: 'v1', label: 'F-001 Sotumag' }])).toBe(
      false,
    );
    expect(await deletes.restore('c1', REMOVAL)).toBe(false);

    expect(failureToasts()).toEqual([]);
  });

  it('says why a restore was refused', async () => {
    api.restore.mockRejectedValue(new RemovalRefused('restore_conflict'));

    expect(await deletes.restore('c1', REMOVAL)).toBe(false);

    expect(failureToasts()).toEqual(['records.errors.restore_conflict']);
  });

  it.each([
    ['removal_restored', 'records.restored_already'],
    ['merge_undone', 'records.merge_undone_already'],
  ] as const)(
    'says a %s refusal as the outcome it is: what was taken is back already',
    async (code, said) => {
      api.restore.mockRejectedValue(new RemovalRefused(code));

      expect(await deletes.restore('c1', REMOVAL)).toBe(true);

      expect(successToasts()).toEqual([said]);
      expect(failureToasts()).toEqual([]);
    },
  );

  const KEPT = { id: 'k1', label: 'Visserie' };
  const MERGE: RecordRemoval = {
    ...REMOVAL,
    id: 'm1',
    subject: 'product_category',
    kind: 'merge',
    kept: KEPT,
    items: [{ id: 'c2', label: 'Vis' }],
  };

  it('merges once who is at the screen is proved, and its « Annuler » undoes the merge after a proof too', async () => {
    api.merge
      .mockRejectedValueOnce(new RemovalRefused('step_up_required'))
      .mockResolvedValueOnce(MERGE);
    api.restore
      .mockRejectedValueOnce(new RemovalRefused('step_up_required'))
      .mockResolvedValueOnce({ ...MERGE, state: 'restored' });

    expect(await deletes.merge('c1', 'product_category', KEPT, MERGE.items)).toBe(true);

    expect(api.merge).toHaveBeenCalledTimes(2);
    expect(api.merge).toHaveBeenLastCalledWith('c1', 'product_category', 'k1', ['c2']);
    expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_change');
    expect(effectToasts()).toEqual(['records.merged_one:annulable']);
    expect(lastParams()).toEqual({ name: 'Vis', kept: 'Visserie' });

    offeredNext()?.run();
    await vi.waitFor(() => expect(successToasts().at(-1)).toBe('records.merge_undone'));
    expect(lastParams()).toEqual({ kept: 'Visserie' });
    expect(api.restore).toHaveBeenCalledTimes(2);
  });

  it('counts several records merged, and merges nothing when the proof is not given', async () => {
    api.merge.mockResolvedValueOnce({
      ...MERGE,
      items: [...MERGE.items, { id: 'c3', label: 'Clous' }],
    });
    await deletes.merge('c1', 'product_category', KEPT, MERGE.items);
    expect(effectToasts()).toEqual(['records.merged_many:annulable']);
    expect(lastParams()).toEqual({ count: 2, kept: 'Visserie' });

    api.merge.mockRejectedValueOnce(new RemovalRefused('step_up_required'));
    stepUp.request.mockResolvedValueOnce(false);
    expect(await deletes.merge('c1', 'product_category', KEPT, MERGE.items)).toBe(false);
    expect(api.merge).toHaveBeenCalledTimes(2);
    expect(failureToasts()).toEqual(['records.errors.step_up_required']);
  });

  it('says why a merge was refused', async () => {
    api.merge.mockRejectedValue(new RemovalRefused('merge_cycle'));

    expect(await deletes.merge('c1', 'product_category', KEPT, MERGE.items)).toBe(false);

    expect(failureToasts()).toEqual(['records.errors.merge_cycle']);
    expect(stepUp.request).not.toHaveBeenCalled();
  });

  it('names what the records disagree on when it says it, and the plain refusal otherwise', async () => {
    api.merge.mockRejectedValueOnce(new RemovalRefused('merge_mismatch', [], 'identifiers'));
    expect(await deletes.merge('c1', 'vendor', KEPT, MERGE.items)).toBe(false);
    api.merge.mockRejectedValueOnce(new RemovalRefused('merge_mismatch', [], 'colour'));
    expect(await deletes.merge('c1', 'vendor', KEPT, MERGE.items)).toBe(false);

    expect(failureToasts()).toEqual([
      'records.mismatch.identifiers',
      'records.errors.merge_mismatch',
    ]);
  });

  it('says why a module refused a merge, naming what it named, and the plain refusal for a reason it does not know', async () => {
    api.merge.mockRejectedValueOnce(
      new RemovalRefused('merge_refused', [], null, [], 'cost_pending', { reference: 'VIS-6' }),
    );
    expect(await deletes.merge('c1', 'product', KEPT, MERGE.items)).toBe(false);
    expect(lastParams()).toEqual({ reference: 'VIS-6' });
    api.merge.mockRejectedValueOnce(new RemovalRefused('merge_refused', [], null, [], 'weather'));
    expect(await deletes.merge('c1', 'product', KEPT, MERGE.items)).toBe(false);
    api.merge.mockRejectedValueOnce(
      new RemovalRefused('merge_refused', [], null, [], 'main_contacts'),
    );
    expect(await deletes.merge('c1', 'customer', KEPT, MERGE.items)).toBe(false);

    expect(failureToasts()).toEqual([
      'records.merge_refused.cost_pending',
      'records.errors.merge_refused',
      'records.merge_refused.main_contacts',
    ]);
  });

  it('says a merge waits for the one made since into another, when its record kept was merged in turn', async () => {
    api.restore.mockRejectedValue(new RemovalRefused('merge_alias'));

    expect(await deletes.restore('c1', MERGE)).toBe(false);

    expect(failureToasts()).toEqual(['records.errors.merge_alias_undo']);
  });

  it('says what the record kept did since, when its merge is no longer undone', async () => {
    api.restore.mockRejectedValue(
      new RemovalRefused('merge_transacted', [], null, [
        { table: 'stock_movement', count: 2 },
        { table: 'purchase_order', count: 1 },
      ]),
    );

    expect(await deletes.restore('c1', MERGE)).toBe(false);

    expect(failureToasts()).toEqual(['records.traded_since']);
    expect(lastParams()).toEqual({ uses: '2 mouvements de stock et 1 commande fournisseur' });
  });

  it('merges the records but the one the dialog kept, and nothing when it is closed', async () => {
    api.merge.mockResolvedValue(MERGE);
    const candidates = [
      { ...KEPT, moves: [] },
      { id: 'c2', label: 'Vis', moves: [{ table: 'product', count: 2 }] },
    ];
    dialog.open.mockReturnValueOnce({ afterClosed: () => of(KEPT) });

    expect(
      await deletes.offerMerge('c1', { subject: 'product_category', candidates, settings: true }),
    ).toBe(true);
    expect(dialog.open.mock.calls[0][1]).toMatchObject({
      data: { subject: 'product_category', candidates },
    });
    expect(api.merge).toHaveBeenCalledWith('c1', 'product_category', 'k1', ['c2']);

    dialog.open.mockReturnValueOnce({ afterClosed: () => of(null) });
    expect(
      await deletes.offerMerge('c1', { subject: 'product_category', candidates, settings: true }),
    ).toBe(false);
    expect(api.merge).toHaveBeenCalledTimes(1);
  });

  it('says the network, and opens nothing, when the merge dialog could not be fetched', async () => {
    Object.assign(deletes, {
      mergeDialog: () =>
        Promise.reject(new TypeError('Failed to fetch dynamically imported module')),
    });

    expect(
      await deletes.offerMerge('c1', {
        subject: 'product_category',
        candidates: [{ ...KEPT, moves: [] }],
        settings: true,
      }),
    ).toBe(false);

    expect(dialog.open).not.toHaveBeenCalled();
    expect(failureToasts()).toEqual(['records.errors.network']);
  });

  it('asks the API what a merge of aliases moves and leaves, offers it, and merges into the one kept', async () => {
    const preview = [
      { id: 'v1', label: 'F-001 Sotumag', moves: [], stays: [], carries: [] },
      {
        id: 'v2',
        label: 'F-002 Sotumag Sfax',
        moves: [{ table: 'purchase_order', count: 1 }],
        stays: [{ table: 'expense', count: 3 }],
        carries: [],
      },
    ];
    api.previewMerge.mockResolvedValue(preview);
    api.merge.mockResolvedValue({ ...MERGE, subject: 'vendor' });
    dialog.open.mockReturnValueOnce({
      afterClosed: () => of({ id: 'v1', label: 'F-001 Sotumag' }),
    });

    expect(
      await deletes.offerMergeOf('c1', 'vendor', ['v1', 'v2'], { settings: false, aliased: true }),
    ).toBe(true);

    expect(api.previewMerge).toHaveBeenCalledWith('c1', 'vendor', ['v1', 'v2']);
    expect(dialog.open.mock.calls.at(-1)?.[1]).toMatchObject({
      data: { subject: 'vendor', candidates: preview, settings: false, aliased: true },
    });
    expect(api.merge).toHaveBeenCalledWith('c1', 'vendor', 'v1', ['v2']);
  });

  it('offers one merge when asked twice before its dialog opens', async () => {
    api.previewMerge.mockResolvedValue([]);
    dialog.open.mockClear();
    dialog.open.mockReturnValueOnce({ afterClosed: () => of(null) });
    const shape = { settings: false, aliased: true };

    const first = deletes.offerMergeOf('c1', 'vendor', ['v1', 'v2'], shape);
    const again = deletes.offerMergeOf('c1', 'vendor', ['v1', 'v2'], shape);

    expect(await Promise.all([first, again])).toEqual([false, false]);
    expect(api.previewMerge).toHaveBeenCalledOnce();
    expect(dialog.open).toHaveBeenCalledOnce();
  });

  it('opens nothing when the preview is refused, and says why', async () => {
    api.previewMerge.mockRejectedValue(new RemovalRefused('not_found'));
    dialog.open.mockClear();

    expect(
      await deletes.offerMergeOf('c1', 'vendor', ['v1', 'v2'], { settings: false, aliased: true }),
    ).toBe(false);

    expect(dialog.open).not.toHaveBeenCalled();
    expect(failureToasts()).toEqual(['records.errors.record_gone']);
    // What says why is opened before the API is asked, or a screen without those texts would show their key.
    expect(texts.open).toHaveBeenCalled();
    expect(texts.open.mock.invocationCallOrder[0]).toBeLessThan(
      api.previewMerge.mock.invocationCallOrder.at(-1)!,
    );
  });

  // The first sending's answer was lost, or someone else dealt with one of them: the screen shows what is no longer so.
  it('says a delete or a merge finding a record no longer there as such, and reads the screens again', async () => {
    const readAgain = vi.spyOn(TestBed.inject(LiveChanges), 'readAgain');
    api.remove.mockRejectedValue(new RemovalRefused('not_found'));
    api.merge.mockRejectedValue(new RemovalRefused('not_found'));

    expect(await deletes.remove('c1', 'vendor', REMOVAL.items)).toBe(false);
    expect(await deletes.merge('c1', 'vendor', KEPT, MERGE.items)).toBe(false);

    expect(failureToasts()).toEqual(['records.errors.record_gone', 'records.errors.record_gone']);
    expect(readAgain).toHaveBeenCalledTimes(2);
  });

  it('says a removal that is not there to put back in its own words', async () => {
    const readAgain = vi.spyOn(TestBed.inject(LiveChanges), 'readAgain');
    api.restore.mockRejectedValue(new RemovalRefused('not_found'));

    expect(await deletes.restore('c1', REMOVAL)).toBe(false);

    expect(failureToasts()).toEqual(['records.errors.not_found']);
    expect(readAgain).not.toHaveBeenCalled();
  });

  describe('a file put back from « Récemment supprimés »', () => {
    const FILE: RemovedFile = {
      id: 'a1',
      kind: 'expense_attachment',
      name: 'recu.pdf',
      parentId: 'e1',
      parentLabel: 'F-2026-118',
      removedAt: '2026-10-20T04:30:00+00:00',
      effectiveAt: '2026-10-21T04:30:00+00:00',
      restorePath: '/api/companies/c1/expenses/e1/attachments/a1/restore',
    };

    it('goes back through its record and says so by its name, its words opened first', async () => {
      expect(await deletes.restoreFile(FILE)).toBe(true);

      expect(texts.open).toHaveBeenCalledWith('records');
      expect(files.restore).toHaveBeenCalledWith(FILE);
      expect(successToasts()).toEqual(['records.recent.file_restored']);
      expect(lastParams()).toEqual({ name: 'recu.pdf' });
    });

    it('says a record now full in the bin’s own words', async () => {
      files.restore.mockRejectedValue(new FileRestoreRefused('files_full'));

      expect(await deletes.restoreFile(FILE)).toBe(false);
      expect(failureToasts()).toEqual(['records.errors.files_full']);
    });

    it('says the move its record refuses through the record’s own reason', async () => {
      files.restore.mockRejectedValue(
        new FileRestoreRefused('refused', [
          { field: '', reason: 'expense_not_draft_changed', params: {} },
        ]),
      );

      expect(await deletes.restoreFile(FILE)).toBe(false);
      expect(failureToasts()).toHaveLength(1);
      expect(failureToasts()[0]).not.toBe('records.errors.refused');
    });
  });
});
