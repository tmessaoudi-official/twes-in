// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import {
  provideTranslateCompiler,
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { PluralCompiler } from '../shared/i18n/plural-compiler';
import { LiveChanges } from '../shared/realtime/live-changes';
import { RecordDeletes } from '../shared/records/record-deletes';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { failureToasts, provideQuietFeedback, successToasts } from '../shared/testing/feedback';
import { refusedByTheDemo } from '../shared/testing/said-answers';
import { RecurringApi, RecurringRefused } from './recurring-api';
import { RecurringPage } from './recurring-page';
import type { RecurringInvoiceRow } from './recurring-types';
import { applyFilters } from '../shared/list/list-view';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      schedule: {
        every: {
          month: '{every, plural, =1 {Chaque mois} other {Tous les {{every}} mois}}',
          year: '{every, plural, =1 {Chaque année} other {Tous les {{every}} ans}}',
        },
        on: {
          last_weekday: '{{every}}, le dernier {{weekday}}',
          date: '{{every}}, le {{day}}',
        },
        in_month: '{{on}}, en {{month}}',
        stopped: { invoice: { cancelled: 'Le brouillon copié a été abandonné.' } },
      },
      recurring: {
        states: { active: 'Active', paused: 'En pause', ended: 'Terminée' },
        errors: { not_found: 'Cette facture récurrente n’existe plus.' },
      },
      import: { rejections: { last_day_before_first: 'Trop tôt.' } },
    });
  }
}

const rent: RecurringInvoiceRow = {
  id: 'r1',
  modelInvoiceId: 'i1',
  modelNumber: 'F-2026-0007',
  customerName: 'Atelier Ben Salah',
  schedule: {
    unit: 'month',
    every: 2,
    anchor: 'last_weekday',
    monthDay: null,
    ordinal: null,
    weekday: 5,
  },
  startsOn: '2026-10-31',
  endsOn: null,
  paused: false,
  stoppedBy: null,
  nextOn: '2026-11-30',
  drafted: 1,
  lastInvoiceId: 'i9',
  version: 3,
};

const over: RecurringInvoiceRow = {
  ...rent,
  id: 'r2',
  customerName: 'Café du Port',
  schedule: { unit: 'year', every: 1, anchor: 'date', monthDay: 31, ordinal: null, weekday: null },
  nextOn: null,
  drafted: 2,
  lastInvoiceId: null,
};

describe('RecurringPage', () => {
  const api = { list: vi.fn(), revise: vi.fn() };
  const deletes = { remove: vi.fn() };
  const live = { reloadOn: vi.fn(), onReconnected: vi.fn() };
  const auth = {
    me: () => ({
      user: { id: 'u1' },
      company: { id: 'c1', name: 'Acme', timezone: 'Africa/Tunis' },
    }),
    hasPermission: vi.fn(),
    hasModule: () => true,
  };
  let fixture: ComponentFixture<RecurringPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const inMenu = (testId: string): HTMLElement | null =>
    document.body.querySelector(
      `.cdk-overlay-container [data-testid="${testId}"]`,
    ) as HTMLElement | null;

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(RecurringPage);
    await settle();
    await Promise.resolve();
    await settle();
  }

  /** A row's action, a button when it shows as one, else from its « ⋮ ». */
  async function rowAction(id: string, rowId: string): Promise<void> {
    const button = q(`row-action-${id}-${rowId}`);
    if (button !== null) {
      button.click();
    } else {
      q(`row-more-${rowId}`)!.click();
      await settle();
      inMenu(`row-menu-${id}-${rowId}`)!.click();
    }
    await settle();
  }

  /** What a row offers, as buttons and in its « ⋮ ». */
  async function offered(rowId: string): Promise<string[]> {
    q(`row-more-${rowId}`)?.click();
    await settle();
    const shown = document.body.querySelectorAll<HTMLElement>(
      `[data-testid^="row-action-"][data-testid$="-${rowId}"], [data-testid^="row-menu-"][data-testid$="-${rowId}"]`,
    );
    return [...shown]
      .map((one) => one.dataset['testid'] ?? '')
      .map((id) => id.split('-').slice(2, -1).join('-'));
  }

  beforeEach(() => {
    api.list.mockReset().mockResolvedValue([rent, over]);
    api.revise.mockReset().mockResolvedValue({ ...rent, paused: true });
    deletes.remove.mockReset().mockResolvedValue(true);
    live.reloadOn.mockReset();
    auth.hasPermission.mockReset().mockReturnValue(true);
    TestBed.configureTestingModule({
      imports: [RecurringPage],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
          compiler: provideTranslateCompiler(PluralCompiler),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: RecurringApi, useValue: api },
        { provide: LiveChanges, useValue: live },
        { provide: RecordDeletes, useValue: deletes },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  it('lists each with the invoice it copies, when in words, the next draft and where it stands', async () => {
    await open();

    expect(api.list).toHaveBeenCalledWith('c1');
    const row = q('recurring-r1')?.textContent ?? '';
    expect(row).toContain('Atelier Ben Salah');
    expect(row).toContain('F-2026-0007');
    expect(row).toContain('Tous les 2 mois, le dernier vendredi');
    expect(q('recurring-r2')?.textContent).toContain('Chaque année, le 31, en octobre');
    expect(row).toContain('Active');
    expect(q('recurring-r2')?.textContent).toContain('Terminée');
    // It reads again when another tab or member changes one, or the model or customer a row shows (S5.27d lf-stale).
    expect(live.reloadOn).toHaveBeenCalledWith(
      ['recurring_invoice', 'invoice', 'customer'],
      expect.any(Function),
      expect.anything(),
    );
  });

  it('says beside « En pause » what stopped one by itself', async () => {
    api.list.mockResolvedValue([{ ...rent, paused: true, stoppedBy: 'cancelled' }]);
    await open();
    expect(q('recurring-r1')?.textContent).toContain('En pause');
    expect(q('recurring-r1')?.textContent).toContain('Le brouillon copié a été abandonné.');
  });

  it('says nothing beside « En pause » where a person paused it', async () => {
    api.list.mockResolvedValue([{ ...rent, paused: true }]);
    await open();
    expect(q('recurring-r1')?.textContent).toContain('En pause');
    expect(q('stopped-r1')).toBeNull();
  });

  it('narrows by several states at once: « Active » and « En pause » together', async () => {
    await open();
    const filters = fixture.componentInstance['list']().filters ?? [];

    expect(filters.map((filter) => [filter.id, filter.multiple])).toEqual([['state', true]]);
    expect(
      applyFilters([rent, over], filters, { state: 'active,paused' }).map((row) => row.id),
    ).toEqual(['r1']);
    expect(
      applyFilters([rent, over], filters, { state: 'active,ended' }).map((row) => row.id),
    ).toEqual(['r1', 'r2']);
  });

  it('sits beside the invoices as a tab of Factures', async () => {
    await open();

    expect(q('invoices-tab')?.getAttribute('href')).toBe('/invoices');
    expect(q('recurring-tab')?.getAttribute('href')).toBe('/invoices/recurring');
  });

  it('pauses one, keeping its schedule and last day, and says so', async () => {
    await open();

    await rowAction('pause', 'r1');

    expect(api.revise).toHaveBeenCalledWith('c1', 'r1', {
      schedule: rent.schedule,
      endsOn: null,
      paused: true,
      version: 3,
    });
    await vi.waitFor(() => expect(successToasts()).toEqual(['recurring.paused']));
    expect(q('recurring-r1')?.textContent).toContain('En pause');
    // One that is over has nothing left to pause.
    expect(await offered('r2')).not.toContain('pause');
  });

  describe('revised through the dialog', () => {
    const changed = new RecurringRefused('record_changed');

    function type(testId: string, value: string): void {
      const input = document.body.querySelector<HTMLInputElement>(`[data-testid="${testId}"]`)!;
      input.value = value;
      input.dispatchEvent(new Event('input'));
    }
    async function confirm(): Promise<void> {
      expect(inMenu('dialog-subject')?.textContent).toContain('F-2026-0007');
      inMenu('make-recurring-confirm')!.click();
      await settle();
    }

    it('takes a new interval on the version the row was read at, its last day and pause kept', async () => {
      const until: RecurringInvoiceRow = { ...rent, endsOn: '2027-06-30' };
      api.list.mockResolvedValue([until, over]);
      api.revise.mockResolvedValue({
        ...until,
        schedule: { ...rent.schedule, every: 3 },
        version: 4,
      });
      await open();

      await rowAction('revise', 'r1');
      // Its first day has passed or is kept: the revision does not ask it.
      expect(inMenu('field-startsOn')).toBeNull();
      type('field-every', '3');
      await confirm();

      await vi.waitFor(() =>
        expect(api.revise).toHaveBeenCalledWith('c1', 'r1', {
          schedule: { ...rent.schedule, every: 3 },
          endsOn: '2027-06-30',
          paused: false,
          version: 3,
        }),
      );
      await vi.waitFor(() => expect(successToasts()).toEqual(['recurring.revised']));
      await settle();
      expect(q('recurring-r1')?.textContent).toContain('Tous les 3 mois');
    });

    it("says nothing more of a refusal already said in words, the demo's own", async () => {
      api.revise.mockRejectedValue(refusedByTheDemo(new RecurringRefused('not_found')));
      await open();

      await rowAction('revise', 'r1');
      type('field-every', '3');
      await confirm();

      await vi.waitFor(() => expect(api.revise).toHaveBeenCalledTimes(1));
      await settle();
      expect(failureToasts()).toEqual([]);
      expect(successToasts()).toEqual([]);
    });

    it('is offered on one that is over too, which a later last day takes up again', async () => {
      const ended: RecurringInvoiceRow = { ...rent, endsOn: '2026-11-15', nextOn: null };
      api.list.mockResolvedValue([ended]);
      api.revise.mockResolvedValue({ ...rent, version: 4 });
      await open();

      await rowAction('revise', 'r1');
      type('field-endsOn', '');
      await confirm();

      await vi.waitFor(() =>
        expect(api.revise).toHaveBeenCalledWith('c1', 'r1', {
          schedule: rent.schedule,
          endsOn: null,
          paused: false,
          version: 3,
        }),
      );
    });

    it('says a revision sent again after its answer was lost as made, the row holding what was sent', async () => {
      api.revise.mockRejectedValueOnce(changed);
      await open();
      api.list.mockResolvedValue([
        { ...rent, version: 4, schedule: { ...rent.schedule, every: 3 } },
        over,
      ]);

      await rowAction('revise', 'r1');
      type('field-every', '3');
      await confirm();

      await vi.waitFor(() => expect(successToasts()).toEqual(['recurring.revised']));
      expect(failureToasts()).toEqual([]);
      expect(api.revise).toHaveBeenCalledTimes(1);
    });

    it('asks again over the version saved since, keeping what was typed and offering theirs where both changed it', async () => {
      api.revise.mockRejectedValueOnce(changed);
      await open();
      api.list.mockResolvedValue([
        {
          ...rent,
          version: 4,
          endsOn: '2027-06-30',
          paused: true,
          schedule: { ...rent.schedule, every: 4 },
        },
        over,
      ]);

      await rowAction('revise', 'r1');
      type('field-every', '3');
      await confirm();

      await vi.waitFor(() => expect(failureToasts()).toEqual(['live.saved_since']));
      await vi.waitFor(() => expect(inMenu('field-conflict-every')).not.toBeNull());
      inMenu('field-take-theirs-every')!.click();
      await settle();
      await confirm();

      await vi.waitFor(() =>
        expect(api.revise).toHaveBeenLastCalledWith('c1', 'r1', {
          schedule: { ...rent.schedule, every: 4 },
          endsOn: '2027-06-30',
          paused: true,
          version: 4,
        }),
      );
    });

    it('says what the API refused under its field, the dialog open on what was typed', async () => {
      api.revise.mockRejectedValueOnce(
        new RecurringRefused('invalid', [
          { field: 'endsOn', reason: 'last_day_before_first', params: {} },
        ]),
      );
      await open();

      await rowAction('revise', 'r1');
      type('field-every', '3');
      await confirm();

      await vi.waitFor(() =>
        expect(inMenu('field-error-endsOn')?.textContent).toContain('Trop tôt.'),
      );
      expect(inMenu('make-recurring-refused')).toBeNull();
      expect((inMenu('field-every') as HTMLInputElement).value).toBe('3');
      expect(failureToasts()).toEqual([]);
      expect(q('recurring-r1')?.textContent).toContain('Tous les 2 mois');

      type('field-endsOn', '');
      await confirm();
      await vi.waitFor(() => expect(successToasts()).toEqual(['recurring.revised']));
      await vi.waitFor(() => expect(inMenu('make-recurring-title')).toBeNull());
    });

    it('says a refusal no field shows on a line of the dialog', async () => {
      api.revise.mockRejectedValueOnce(
        new RecurringRefused('invalid', [
          { field: 'elsewhere', reason: 'last_day_before_first', params: {} },
        ]),
      );
      await open();

      await rowAction('revise', 'r1');
      await confirm();

      await vi.waitFor(() =>
        expect(inMenu('make-recurring-refused')?.textContent).toContain('Trop tôt.'),
      );
    });

    it('keeps what was typed when the server did not answer, and sends it again on asking', async () => {
      api.revise.mockRejectedValueOnce(new RecurringRefused('network'));
      await open();

      await rowAction('revise', 'r1');
      type('field-every', '3');
      await confirm();

      await vi.waitFor(() => expect(failureToasts()).toEqual(['recurring.errors.network']));
      await settle();
      expect((inMenu('field-every') as HTMLInputElement).value).toBe('3');
      await confirm();
      await vi.waitFor(() => expect(successToasts()).toEqual(['recurring.revised']));
      expect(api.revise).toHaveBeenCalledTimes(2);
    });

    it('sends once however often it is pressed, and closes on one that is gone', async () => {
      let answer!: (error: unknown) => void;
      api.revise.mockReturnValueOnce(new Promise((_, reject) => (answer = reject)));
      await open();

      await rowAction('revise', 'r1');
      const press = inMenu('make-recurring-confirm') as HTMLButtonElement;
      press.click();
      press.click();
      fixture.detectChanges();
      expect(api.revise).toHaveBeenCalledTimes(1);

      answer(new RecurringRefused('not_found'));
      await vi.waitFor(() => expect(failureToasts()).toEqual(['recurring.errors.not_found']));
      await vi.waitFor(() => expect(inMenu('make-recurring-title')).toBeNull());
    });

    it('puts the person on the first field to put right', async () => {
      await open();

      await rowAction('revise', 'r1');
      type('field-every', '0');
      await confirm();

      expect(api.revise).not.toHaveBeenCalled();
      expect(document.activeElement).toBe(inMenu('field-every'));
    });
  });

  it('deletes one asking nothing, named by its customer, as a record the toast takes back', async () => {
    await open();

    q('row-more-r1')!.click();
    await settle();
    inMenu('row-menu-delete-r1')!.click();
    await settle();

    expect(document.querySelector('[data-testid="confirm-run"]')).toBeNull();
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'recurring_invoice', [
      { id: 'r1', label: 'Atelier Ben Salah' },
    ]);
    await settle();
    expect(q('recurring-r1')).toBeNull();
    expect(live.reloadOn.mock.calls[0]?.[0]).toContain('recurring_invoice');
  });

  it('keeps the row when the delete was refused', async () => {
    deletes.remove.mockResolvedValue(false);
    await open();

    q('row-more-r1')!.click();
    await settle();
    inMenu('row-menu-delete-r1')!.click();
    await settle();

    expect(q('recurring-r1')).not.toBeNull();
  });

  it('says what the API refused', async () => {
    api.revise.mockRejectedValue(new RecurringRefused('not_found'));
    await open();

    await rowAction('pause', 'r1');

    await vi.waitFor(() => expect(q('recurring-error')?.textContent).toContain('n’existe plus'));
  });

  /** A draft made by the run since the list was read moves the version: the pause is refused and the list read again. */
  it('reads the list again and says nothing was saved when the pause was refused as made over a version saved since', async () => {
    api.revise.mockRejectedValue(new RecurringRefused('record_changed'));
    await open();
    api.list.mockClear().mockResolvedValue([{ ...rent, version: 4, drafted: 2 }, over]);

    await rowAction('pause', 'r1');

    await vi.waitFor(() => expect(failureToasts()).toEqual(['live.saved_since']));
    expect(api.list).toHaveBeenCalledWith('c1');
    expect(q('recurring-error')).toBeNull();
    expect(successToasts()).toEqual([]);
  });

  it('says a pause sent again after its answer was lost as done, the row being paused', async () => {
    api.revise.mockRejectedValue(new RecurringRefused('record_changed'));
    await open();
    api.list.mockClear().mockResolvedValue([{ ...rent, version: 4, paused: true }, over]);

    await rowAction('pause', 'r1');

    await vi.waitFor(() => expect(successToasts()).toEqual(['recurring.paused']));
    expect(failureToasts()).toEqual([]);
  });

  it('offers no delete to whoever may remove invoices but not change them, since only a writer takes one back', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'invoice.write');
    await open();

    expect(q('recurring-r1')).not.toBeNull();
    expect(await offered('r1')).toEqual(['last-draft']);
  });

  it('offers a reader no change', async () => {
    auth.hasPermission.mockReturnValue(false);
    await open();

    expect(await offered('r1')).toEqual(['last-draft']);
  });
});
