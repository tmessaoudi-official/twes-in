// SPDX-License-Identifier: AGPL-3.0-or-later

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MatDialog } from '@angular/material/dialog';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../../auth/auth-facade';
import type { ActionConfirm } from '../../shared/actions/screen-action';
import { todayIn } from '../../shared/i18n/format';
import { Session } from '../../shared/session/session';
import { BrowserStorageSettings } from '../../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../../shared/settings/settings-facade';
import { effectToasts, provideQuietFeedback } from '../../shared/testing/feedback';
import { ClosingApi, ClosingRefused, type CompanyClosing } from './closing-api';
import { ClosingPage } from './closing-page';
import { UnsavedChanges } from '../../shared/form/unsaved-changes';
import { refusedByTheDemo } from '../../shared/testing/said-answers';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      import: { rejections: { on_or_before: 'Date refusée : le {{day}} au plus tard.' } },
    });
  }
}

describe('ClosingPage', () => {
  let fixture: ComponentFixture<ClosingPage>;
  let answer = true;
  const asked: ActionConfirm[] = [];
  const api = {
    read: vi.fn<() => Promise<CompanyClosing>>(),
    closeThrough: vi.fn<(companyId: string, day: string) => Promise<CompanyClosing>>(),
  };
  const dialog = {
    open: vi.fn((_component: unknown, config: { data: ActionConfirm }) => {
      asked.push(config.data);
      return { afterClosed: () => of(answer) };
    }),
  };

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  async function open(closing: CompanyClosing): Promise<void> {
    api.read.mockResolvedValue(closing);
    fixture = TestBed.createComponent(ClosingPage);
    await settle();
  }

  async function closeThrough(day: string): Promise<void> {
    const input = q('closing-day') as HTMLInputElement;
    input.value = day;
    input.dispatchEvent(new Event('input'));
    (q('closing-close') as HTMLButtonElement).click();
    await settle();
  }

  beforeEach(() => {
    answer = true;
    asked.length = 0;
    api.read.mockReset();
    api.closeThrough.mockReset();
    dialog.open.mockClear();
    TestBed.configureTestingModule({
      imports: [ClosingPage],
      providers: [
        ...provideQuietFeedback(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: ClosingApi, useValue: api },
        { provide: MatDialog, useValue: dialog },
        {
          provide: AuthFacade,
          useValue: {
            me: () => ({ user: { id: 'u1' }, company: { id: 'c1', timezone: 'Africa/Tunis' } }),
          },
        },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  it('says nothing is closed, and offers closing through yesterday at the latest', async () => {
    await open({ closedThrough: null, writable: true });

    expect(api.read).toHaveBeenCalledWith('c1');
    expect(q('closing-state')?.textContent).toContain('company.closing.none');
    const input = q('closing-day') as HTMLInputElement;
    expect(input.max).toMatch(/^\d{4}-\d{2}-\d{2}$/);
    expect(input.max < todayIn('Africa/Tunis')).toBe(true);
  });

  it('asks before closing, says it is final, and shows the day closed', async () => {
    await open({ closedThrough: '2026-08-31', writable: true });
    api.closeThrough.mockResolvedValue({ closedThrough: '2026-09-30', writable: true });

    await closeThrough('2026-09-30');

    expect(asked.map((confirm) => confirm.kind)).toEqual(['definitif']);
    expect(api.closeThrough).toHaveBeenCalledWith('c1', '2026-09-30');
    expect(q('closing-state')?.textContent).toContain('company.closing.closed_through');
    expect(effectToasts()).toEqual(['company.closing.closed:definitif']);
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('keeps another day typed while the closing is on its way', async () => {
    await open({ closedThrough: '2026-08-31', writable: true });
    api.closeThrough.mockImplementationOnce(async () => {
      const input = q('closing-day') as HTMLInputElement;
      input.value = '2026-10-31';
      input.dispatchEvent(new Event('input'));
      return { closedThrough: '2026-09-30', writable: true };
    });

    await closeThrough('2026-09-30');

    expect(effectToasts()).toEqual(['company.closing.closed:definitif']);
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);
  });

  it('closes nothing when the question is answered no', async () => {
    await open({ closedThrough: null, writable: true });
    answer = false;

    await closeThrough('2026-09-30');

    expect(api.closeThrough).not.toHaveBeenCalled();
    // The day typed stays, and leaving or reloading the page is held until it is closed or emptied.
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);
  });

  // A day that is not one went on to the API, and an empty one was refused with nothing said under the field.
  it.each([
    ['31/02/2026', 'form.errors.date'],
    ['', 'form.errors.required'],
  ])(
    'says « %s » is not a day to close through under the field, asking nothing',
    async (typed, said) => {
      await open({ closedThrough: null, writable: true });

      await closeThrough(typed);

      expect(dialog.open).not.toHaveBeenCalled();
      expect(api.closeThrough).not.toHaveBeenCalled();
      expect(q('closing-day-error')?.textContent).toContain(said);
      expect(document.activeElement).toBe(q('closing-day'));
    },
  );

  it('says why a day was refused', async () => {
    await open({ closedThrough: '2026-09-30', writable: true });
    api.closeThrough.mockRejectedValue(new ClosingRefused('invalid'));

    await closeThrough('2026-09-15');

    expect(q('closing-error')?.textContent).toContain('company.closing.errors.invalid');
    // A refused day is not undone by reading again.
    expect(q('closing-retry')).toBeNull();
  });

  it('says the rule a day broke under the day, with its own day, which typing another takes away', async () => {
    await open({ closedThrough: '2026-09-30', writable: true });
    api.closeThrough.mockRejectedValue(
      new ClosingRefused('invalid', [
        { field: 'closedThrough', reason: 'on_or_before', params: { day: '2026-10-14' } },
      ]),
    );

    await closeThrough('2026-10-15');

    expect(q('closing-day-error')?.textContent?.trim()).toMatch(
      /^Date refusée : le .*14.* au plus tard\.$/,
    );
    expect(q('closing-error')).toBeNull();
    expect(document.activeElement).toBe(q('closing-day'));

    const input = q('closing-day') as HTMLInputElement;
    input.value = '2026-10-13';
    input.dispatchEvent(new Event('input'));
    await settle();
    expect(q('closing-day-error')).toBeNull();
  });

  it('says the closing could not be read, and reads it again on « Réessayer »', async () => {
    api.read.mockRejectedValueOnce(new ClosingRefused('network'));
    fixture = TestBed.createComponent(ClosingPage);
    await settle();
    expect(q('closing-error')).not.toBeNull();
    api.read.mockResolvedValue({ closedThrough: '2026-09-30', writable: true });

    q('closing-retry')!.click();
    await settle();

    expect(api.read).toHaveBeenCalledTimes(2);
    expect(q('closing-error')).toBeNull();
  });

  it("adds nothing of its own to the demo's refusal, which the toast has said", async () => {
    await open({ closedThrough: '2026-09-30', writable: true });
    api.closeThrough.mockRejectedValue(refusedByTheDemo(new ClosingRefused('invalid')));

    await closeThrough('2026-10-15');

    expect(q('closing-error')).toBeNull();
  });

  it('shows the closed day to whoever may not close further, without the form', async () => {
    await open({ closedThrough: '2026-09-30', writable: false });

    expect(q('closing-state')).not.toBeNull();
    expect(q('closing-day')).toBeNull();
  });
});
