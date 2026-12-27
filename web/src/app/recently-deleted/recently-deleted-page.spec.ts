// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { FormatFacade } from '../shared/i18n/format-facade';
import { LiveChanges } from '../shared/realtime/live-changes';
import { RecordDeletes } from '../shared/records/record-deletes';
import { RecordRemovalsApi, type RecordRemoval } from '../shared/records/record-removals-api';
import { RemovedFilesApi, type RemovedFile } from '../shared/records/removed-files-api';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { RecentlyDeletedPage } from './recently-deleted-page';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      records: {
        recent: {
          title: 'Récemment supprimés',
          intro: 'Gardé {{duration}}.',
          none: 'Rien de supprimé.',
          columns: { what: 'Retiré', removed_at: 'Retiré le', until: 'Réversible jusqu’au' },
          restore: 'Remettre',
          merged_into: 'Fusionnés dans {{kept}} :',
          undo_merge: 'Annuler la fusion',
          subjects: {
            vendor: 'Fournisseurs : {{count}}',
            product_category: 'Catégories : {{count}}',
          },
          files: {
            expense_attachment: 'Fichier d’une dépense',
            quote_attachment: 'Fichier d’un devis',
          },
        },
        errors: { network: 'Le serveur ne répond pas.' },
      },
      duration: { hours: '{{count}} h' },
      feedback: { unknown_refusal: 'L’API a répondu {{code}}.' },
    });
  }
}

const two: RecordRemoval = {
  id: 'r2',
  subject: 'vendor',
  kind: 'delete',
  kept: null,
  items: [
    { id: 'v2', label: 'F-002 Visserie' },
    { id: 'v3', label: 'F-003 Quincaillerie du Sud' },
  ],
  removedAt: '2026-10-20T05:00:00+00:00',
  effectiveAt: '2026-10-21T05:00:00+00:00',
  state: 'pending',
};
const one: RecordRemoval = {
  id: 'r1',
  subject: 'vendor',
  kind: 'delete',
  kept: null,
  items: [{ id: 'v1', label: 'F-001 Sotumag' }],
  removedAt: '2026-10-20T04:00:00+00:00',
  effectiveAt: '2026-10-21T04:00:00+00:00',
  state: 'pending',
};

const merge: RecordRemoval = {
  id: 'm1',
  subject: 'product_category',
  kind: 'merge',
  kept: { id: 'k1', label: 'Visserie' },
  items: [{ id: 'k2', label: 'Vis' }],
  removedAt: '2026-10-20T06:00:00+00:00',
  effectiveAt: '2026-10-21T06:00:00+00:00',
  state: 'pending',
};

const receipt: RemovedFile = {
  id: 'a1',
  kind: 'expense_attachment',
  name: 'recu.pdf',
  parentId: 'e1',
  parentLabel: 'F-2026-118',
  removedAt: '2026-10-20T04:30:00+00:00',
  effectiveAt: '2026-10-21T04:30:00+00:00',
  restorePath: '/api/companies/c1/expenses/e1/attachments/a1/restore',
};

describe('RecentlyDeletedPage', () => {
  const me = signal<unknown>({ user: { id: 'u1' }, company: { id: 'c1' } });
  const api = { pending: vi.fn() };
  const files = { pending: vi.fn() };
  const deletes = { restore: vi.fn(), restoreFile: vi.fn() };
  const live = { reloadOn: vi.fn(), onReconnected: vi.fn() };
  let fixture: ComponentFixture<RecentlyDeletedPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const restoreOf = (id: string): HTMLButtonElement | null =>
    q(`row-action-restore-${id}`) as HTMLButtonElement | null;
  /** What a button says, in words or, folded to its icon, in its name. */
  const said = (button: HTMLElement | null): string =>
    `${button?.textContent ?? ''} ${button?.getAttribute('aria-label') ?? ''}`;
  const cell = (row: string, column: string): string =>
    q(row)?.querySelector(`[data-column="${column}"]`)?.textContent ?? '';

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    // The page reads its deletes and its files together, a promise `whenStable()` does not wait for: one macrotask
    // lets every microtask of that read run first.
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  /** Until what is awaited after a press is done: `whenStable()` does not wait for a promise chained on a promise. */
  async function until(check: () => void): Promise<void> {
    await vi.waitFor(() => {
      fixture.detectChanges();
      check();
    });
  }

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(RecentlyDeletedPage);
    await settle();
  }

  beforeEach(() => {
    api.pending.mockReset().mockResolvedValue([two, one]);
    files.pending.mockReset().mockResolvedValue([]);
    deletes.restore.mockReset().mockResolvedValue(true);
    deletes.restoreFile.mockReset().mockResolvedValue(true);
    live.reloadOn.mockReset();
    TestBed.configureTestingModule({
      imports: [RecentlyDeletedPage],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: AuthFacade, useValue: { me } },
        { provide: Session, useValue: { me } },
        { provide: FormatFacade, useValue: { moment: (value: string) => value } },
        { provide: RecordRemovalsApi, useValue: api },
        { provide: RemovedFilesApi, useValue: files },
        { provide: RecordDeletes, useValue: deletes },
        { provide: LiveChanges, useValue: live },
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  it('lists each delete still restorable, the newest first, with what it took and until when', async () => {
    await open();

    expect(api.pending).toHaveBeenCalledWith('c1');
    const shown = [...fixture.nativeElement.querySelectorAll('[data-testid^="removal-r"]')].map(
      (each) => (each as HTMLElement).getAttribute('data-testid'),
    );
    expect(shown).toEqual(['removal-r2', 'removal-r1']);
    const first = q('removal-r2')!;
    expect(first.textContent).toContain('Fournisseurs : 2');
    expect(
      [...first.querySelectorAll('[data-column="what"] li bdi')].map((each) =>
        (each as HTMLElement).textContent?.trim(),
      ),
    ).toEqual(['F-002 Visserie', 'F-003 Quincaillerie du Sud']);
    expect(cell('removal-r2', 'removedAt')).toContain('2026-10-20T05:00:00+00:00');
    expect(cell('removal-r2', 'until')).toContain('2026-10-21T05:00:00+00:00');
  });

  it('says the working company’s own window, which its deletes keep, never the operator’s', async () => {
    const before = me();
    me.set({ user: { id: 'u1' }, company: { id: 'c1', recordsUndoableSeconds: 7200 } });
    try {
      await open();

      expect(q('recently-deleted-page')!.textContent).toContain('Gardé 2 h.');
    } finally {
      me.set(before);
    }
  });

  it('puts a delete back, then reads the list again, refused or not', async () => {
    await open();
    api.pending.mockResolvedValue([two]);

    restoreOf('r1')!.click();
    await settle();

    await until(() => {
      expect(q('removal-r1')).toBeNull();
      expect(restoreOf('r2')!.disabled).toBe(false);
    });
    expect(deletes.restore).toHaveBeenCalledWith('c1', one);

    // Refused because its day ran out meanwhile: the list read again no longer holds it.
    deletes.restore.mockResolvedValue(false);
    api.pending.mockResolvedValue([]);
    restoreOf('r2')!.click();
    await until(() => expect(q('removals-empty')).not.toBeNull());
    expect(q('removal-r2')).toBeNull();
  });

  it('keeps a delete whose restore was refused while it is still restorable, its button free again', async () => {
    deletes.restore.mockResolvedValue(false);
    await open();

    restoreOf('r1')!.click();
    await until(() => expect(restoreOf('r1')!.disabled).toBe(false));
    expect(api.pending).toHaveBeenCalledTimes(2);
    expect(q('removal-r1')).not.toBeNull();
  });

  it('holds every button while one delete is put back', async () => {
    let answer: (restored: boolean) => void = () => undefined;
    deletes.restore.mockReturnValue(new Promise<boolean>((resolve) => (answer = resolve)));
    await open();

    restoreOf('r1')!.click();
    fixture.detectChanges();
    expect(['r1', 'r2'].map((id) => restoreOf(id)!.disabled)).toEqual([true, true]);

    answer(true);
    await until(() => expect(restoreOf('r2')!.disabled).toBe(false));
  });

  it('reads the list again when a delete or a restore is made anywhere', async () => {
    await open();
    expect(live.reloadOn.mock.calls[0][0]).toEqual([
      'record_removal',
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
      'stock_movement',
      'company',
    ]);

    api.pending.mockResolvedValue([]);
    await (live.reloadOn.mock.calls[0][1] as () => Promise<void>)();
    fixture.detectChanges();

    expect(q('removals-empty')?.textContent).toContain('Rien de supprimé.');
  });

  it('says when the list cannot be read, naming what the API answered', async () => {
    api.pending.mockRejectedValue(
      new HttpErrorResponse({ status: 409, error: { error: 'quota_spent' } }),
    );
    await open();

    expect(q('list-failed')?.textContent).toContain('L’API a répondu quota_spent.');

    expect(q('list-failed-state')?.getAttribute('role')).toBe('alert');
    expect(q('removals-empty')).toBeNull();
  });

  it('says a read again that failed in place of the rows it can no longer vouch for', async () => {
    await open();
    expect(q('removal-r1')).not.toBeNull();

    api.pending.mockRejectedValue(new HttpErrorResponse({ status: 0 }));
    await (live.reloadOn.mock.calls[0][1] as () => Promise<void>)();
    fixture.detectChanges();

    expect(q('list-failed')).not.toBeNull();
    expect(q('removal-r1')).toBeNull();
  });

  it('reads the list again on « Réessayer »', async () => {
    api.pending.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 })).mockResolvedValue([]);
    await open();
    expect(q('list-failed')).not.toBeNull();

    q('list-retry')!.click();
    await settle();

    expect(api.pending).toHaveBeenCalledTimes(2);
    expect(q('list-failed')).toBeNull();
  });

  it('shows a merge with the record kept, and undoes it from its own button', async () => {
    api.pending.mockResolvedValue([merge, one]);
    await open();

    const shown = q('removal-m1')!;
    expect(shown.textContent).toContain('Catégories : 1');
    expect(shown.textContent).toContain('Fusionnés dans Visserie :');
    expect(cell('removal-m1', 'removedAt')).toContain('2026-10-20T06:00:00+00:00');
    expect(cell('removal-m1', 'until')).toContain('2026-10-21T06:00:00+00:00');
    expect(said(restoreOf('m1'))).toContain('Annuler la fusion');
    expect(said(restoreOf('r1'))).toContain('Remettre');

    restoreOf('m1')!.click();
    await until(() => expect(deletes.restore).toHaveBeenCalledWith('c1', merge));
  });

  it('lists a file taken off a record beside the deletes, the newest first, and puts it back through its record', async () => {
    files.pending.mockResolvedValue([receipt]);
    await open();

    expect(files.pending).toHaveBeenCalledWith('c1');
    const shown = [
      ...fixture.nativeElement.querySelectorAll(
        '[data-testid^="removal-"], [data-testid^="removed-file-"]',
      ),
    ].map((each) => (each as HTMLElement).getAttribute('data-testid'));
    expect(shown).toEqual(['removal-r2', 'removed-file-a1', 'removal-r1']);
    const row = q('removed-file-a1')!;
    expect(
      [...row.querySelectorAll('[data-column="what"] bdi')].map((each) => each.textContent?.trim()),
    ).toEqual(['recu.pdf', 'F-2026-118']);
    expect(cell('removed-file-a1', 'what')).toContain('Fichier d’une dépense');
    expect(cell('removed-file-a1', 'until')).toContain('2026-10-21T04:30:00+00:00');
    expect(said(restoreOf('a1'))).toContain('Remettre');

    files.pending.mockResolvedValue([]);
    restoreOf('a1')!.click();
    await until(() => expect(q('removed-file-a1')).toBeNull());
    expect(deletes.restoreFile).toHaveBeenCalledWith(receipt);
    expect(deletes.restore).not.toHaveBeenCalled();
  });

  it('names a file of a record that has no name yet by its file alone', async () => {
    files.pending.mockResolvedValue([{ ...receipt, kind: 'quote_attachment', parentLabel: null }]);
    await open();

    expect(cell('removed-file-a1', 'what')).toContain('Fichier d’un devis');
    expect(q('removed-file-a1')!.querySelectorAll('[data-column="what"] bdi').length).toBe(1);
  });

  it('says the list cannot be read when its files cannot, rather than show the deletes alone', async () => {
    files.pending.mockRejectedValue(new HttpErrorResponse({ status: 0 }));
    await open();

    expect(q('list-failed')).not.toBeNull();
    expect(q('removal-r1')).toBeNull();
  });
});
