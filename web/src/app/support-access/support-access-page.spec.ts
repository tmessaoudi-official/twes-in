// SPDX-License-Identifier: AGPL-3.0-or-later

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
import { Feedback } from '../shared/feedback/feedback';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { StepUp } from '../shared/step-up/step-up';
import { effectToasts, provideQuietFeedback, RecordedFeedback } from '../shared/testing/feedback';
import { announceToEveryone } from '../shared/testing/live';
import {
  SupportAccessApi,
  SupportAccessRefused,
  type SupportAccessState,
} from './support-access-api';
import { SupportAccessPage } from './support-access-page';
import { refusedByTheDemo } from '../shared/testing/said-answers';
import { UnsavedChanges } from '../shared/form/unsaved-changes';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

// The proof dialog is answered by the test; `retrying` itself is StepUp's own.
const stepUp = Object.assign(Object.create(StepUp.prototype) as StepUp, {
  request: vi.fn<(intro?: string) => Promise<boolean>>(),
});

const CLOSED: SupportAccessState = {
  startsAt: null,
  endsAt: null,
  reason: null,
  operator: null,
  operatorGone: false,
  operators: [],
  hours: [1, 24, 72],
  defaultHours: 24,
  reasonMax: 500,
};
// A window open around the moment the spec runs: one ended is shown closed.
const OPEN: SupportAccessState = {
  startsAt: new Date(Date.now() - 3_600_000).toISOString(),
  endsAt: new Date(Date.now() + 23 * 3_600_000).toISOString(),
  reason: null,
  operator: null,
  operatorGone: false,
  operators: [],
  hours: [1, 24, 72],
  defaultHours: 24,
  reasonMax: 500,
};

describe('SupportAccessPage', () => {
  let fixture: ComponentFixture<SupportAccessPage>;
  const api = {
    read: vi.fn<(companyId: string) => Promise<SupportAccessState>>(),
    grant:
      vi.fn<
        (
          companyId: string,
          hours: number,
          reason: string | null,
          operator: string | null,
        ) => Promise<SupportAccessState>
      >(),
    end: vi.fn<(companyId: string) => Promise<void>>(),
  };
  const refresh = vi.fn(async () => undefined);

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(SupportAccessPage);
    await settle();
  }

  beforeEach(() => {
    api.read.mockReset().mockResolvedValue(CLOSED);
    api.grant.mockReset().mockResolvedValue(OPEN);
    api.end.mockReset().mockResolvedValue(undefined);
    refresh.mockClear();
    TestBed.configureTestingModule({
      imports: [SupportAccessPage],
      providers: [
        ...provideQuietFeedback(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: SupportAccessApi, useValue: api },
        { provide: StepUp, useValue: stepUp },
        {
          provide: AuthFacade,
          useValue: {
            me: () => ({
              user: { id: 'u1' },
              company: { id: 'c1', name: 'Carthage', timezone: 'Africa/Tunis', role: 'owner' },
            }),
            refresh,
          },
        },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  it('offers the windows the operator set, the first one checked, never a window of its own', async () => {
    api.read.mockResolvedValue({ ...CLOSED, hours: [1, 4], defaultHours: 4 });
    await open();

    expect(q('support-access-hours-24')).toBeNull();
    const checked = q('support-access-hours-4')?.querySelector('input') as HTMLInputElement;
    expect(checked.checked).toBe(true);
  });

  it('offers an hour, a day or three, a day first, and opens the company for the window chosen', async () => {
    await open();

    expect(q('support-access-closed')).not.toBeNull();
    const checked = q('support-access-hours-24')?.querySelector('input') as HTMLInputElement;
    expect(checked.checked).toBe(true);

    (q('support-access-hours-72')!.querySelector('input') as HTMLInputElement).click();
    await settle();
    q('support-access-grant')!.click();
    await settle();

    expect(api.grant).toHaveBeenCalledExactlyOnceWith('c1', 72, null, null);
    expect(q('support-access-open')).not.toBeNull();
    expect(effectToasts()).toEqual(['support_access.granted:corrigeable']);
    // The banner reads the session, which says until when.
    expect(refresh).toHaveBeenCalledOnce();
  });

  it('sends what is wrong with the window, counts it unsaved until sent, and shows it while open', async () => {
    // Workflow hunt SUP-1: the operator opened the company with no idea where to look.
    const said = 'La facture du 3 mars s’imprime sans le timbre';
    api.grant.mockResolvedValue({ ...OPEN, reason: said });
    await open();
    const unsaved = TestBed.inject(UnsavedChanges);

    const field = q('support-access-reason') as HTMLTextAreaElement;
    field.value = said;
    field.dispatchEvent(new Event('input'));
    await settle();
    expect(unsaved.count()).toBe(1);
    expect(q('support-access-reason-count')?.textContent).toContain(`${said.length} / 500`);

    q('support-access-grant')!.click();
    await settle();

    expect(api.grant).toHaveBeenCalledExactlyOnceWith('c1', 24, said, null);
    expect(q('support-access-reason-said')?.textContent).toContain(said);
    expect(field.value).toBe('');
    expect(unsaved.count()).toBe(0);
  });

  it('keeps a reason typed again while the window is being opened, as unsaved', async () => {
    await open();
    const field = q('support-access-reason') as HTMLTextAreaElement;
    const type = (said: string): void => {
      field.value = said;
      field.dispatchEvent(new Event('input'));
    };
    type('Les étiquettes');
    api.grant.mockImplementationOnce(async () => {
      type('Les étiquettes sortent vides');
      return OPEN;
    });
    await settle();

    q('support-access-grant')!.click();
    await settle();

    expect(field.value).toBe('Les étiquettes sortent vides');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);
  });

  it('sends no reason for one left blank', async () => {
    await open();
    const field = q('support-access-reason') as HTMLTextAreaElement;
    field.value = '   ';
    field.dispatchEvent(new Event('input'));
    await settle();

    q('support-access-grant')!.click();
    await settle();

    expect(api.grant).toHaveBeenCalledExactlyOnceWith('c1', 24, null, null);
  });

  // Row 215: the field cut a paste at 500 unsaid, and a reason the API refused was said only after the step-up.
  it('keeps a reason longer than the API takes whole, says so under it and asks nothing', async () => {
    await open();
    const field = q('support-access-reason') as HTMLTextAreaElement;
    expect(field.hasAttribute('maxlength')).toBe(false);

    field.value = `${'é'.repeat(500)} `;
    field.dispatchEvent(new Event('input'));
    await settle();
    // Five hundred characters with a space at the end are five hundred, as the API counts them.
    expect(q('support-access-reason-error')).toBeNull();

    field.value = 'é'.repeat(501);
    field.dispatchEvent(new Event('input'));
    await settle();
    expect(q('support-access-reason-error')).not.toBeNull();
    // Material shows the error in place of the hints: the count the person must cut to goes with it.
    expect(q('support-access-reason-error')?.textContent).toContain('501 / 500');
    expect(field.closest('mat-form-field')?.classList.contains('mat-form-field-invalid')).toBe(
      true,
    );
    expect(field.value).toHaveLength(501);

    q('support-access-grant')!.click();
    await settle();
    expect(api.grant).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(field);
  });

  it('closes an open window when the owner asks', async () => {
    api.read.mockResolvedValueOnce(OPEN).mockResolvedValueOnce(CLOSED);
    await open();
    expect(q('support-access-open')).not.toBeNull();

    q('support-access-end')!.click();
    await settle();

    expect(api.end).toHaveBeenCalledExactlyOnceWith('c1');
    expect(q('support-access-closed')).not.toBeNull();
    expect(effectToasts()).toEqual(['support_access.ended:corrigeable']);
  });

  it('says the window closed when it ends by itself, on a page left open, without asking the API', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      const ends = new Date(Date.now() + 10 * 60_000).toISOString();
      api.read.mockResolvedValue({ ...OPEN, endsAt: ends });
      await open();
      expect(q('support-access-open')).not.toBeNull();
      expect(q('support-access-end')).not.toBeNull();

      await vi.advanceTimersByTimeAsync(10 * 60_000 + 5);
      fixture.detectChanges();

      expect(q('support-access-open')).toBeNull();
      expect(q('support-access-end')).toBeNull();
      expect(q('support-access-closed')).not.toBeNull();
      expect(api.read).toHaveBeenCalledOnce();
    } finally {
      vi.useRealTimers();
    }
  });

  it('says a first read that failed in place of the page, and reads it again on « Réessayer »', async () => {
    api.read.mockRejectedValueOnce(new SupportAccessRefused('network'));
    await open();
    expect(q('support-access-unread')?.textContent).toContain('support_page.refused.network');
    expect(q('support-access-grant')).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);

    q('support-access-retry')!.click();
    await settle();

    expect(q('support-access-unread')).toBeNull();
    expect(q('support-access-grant')).not.toBeNull();
  });

  it('keeps what the owner typed when the page read again fails', async () => {
    await open();
    const field = q('support-access-reason') as HTMLTextAreaElement;
    field.value = 'Le timbre manque';
    field.dispatchEvent(new Event('input'));
    api.read.mockRejectedValue(new SupportAccessRefused('network'));

    await announceToEveryone('support_grant', 'support_grant.opened');
    await settle();

    expect(q('support-access-unread')).not.toBeNull();
    expect((q('support-access-reason') as HTMLTextAreaElement).value).toBe('Le timbre manque');
  });

  it('says that only the owner opens it, to anyone else who reaches the page', async () => {
    api.read.mockRejectedValue(new SupportAccessRefused('owner_only'));
    await open();

    expect(q('support-access-owner-only')).not.toBeNull();
    expect(q('support-access-grant')).toBeNull();
  });

  // docs/SPEC.md § 7, the step-up list: opening the company to support waits for the owner to prove who they are again.
  it('asks the owner for the proof the API wants, then opens the window', async () => {
    stepUp.request.mockReset().mockResolvedValue(true);
    api.grant.mockReset();
    api.grant
      .mockRejectedValueOnce(new SupportAccessRefused('step_up_required'))
      .mockResolvedValueOnce(OPEN);
    await open();

    q('support-access-grant')!.click();
    await settle();

    expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_change');
    expect(api.grant).toHaveBeenCalledTimes(2);
    expect(q('support-access-open')).not.toBeNull();
  });

  // B2: the owner may name the one operator who comes in; naming no one is what support always was.
  it('offers every operator first, then each one a grant lets in, and opens it to the one chosen', async () => {
    const operators = [
      { id: 'op-1', name: 'Sami' },
      { id: 'op-2', name: 'Lina' },
    ];
    api.read.mockResolvedValue({ ...CLOSED, operators });
    api.grant.mockResolvedValue({ ...OPEN, operators, operator: operators[1]! });
    await open();

    const every = q('support-access-operator-any')?.querySelector('input') as HTMLInputElement;
    expect(every.checked).toBe(true);
    expect(q('support-access-operator-op-1')?.textContent).toContain('Sami');
    (q('support-access-operator-op-2')!.querySelector('input') as HTMLInputElement).click();
    await settle();
    q('support-access-grant')!.click();
    await settle();

    expect(api.grant).toHaveBeenCalledExactlyOnceWith('c1', 24, null, 'op-2');
    expect(q('support-access-open-to')?.textContent).toContain('support_page.open_to');
    expect(q('support-access-open')).toBeNull();
    // Opening it again starts from whom it is open to now.
    const named = q('support-access-operator-op-2')?.querySelector('input') as HTMLInputElement;
    expect(named.checked).toBe(true);
  });

  it('starts from whom it is open to now, so opening it again never quietly widens it', async () => {
    const operators = [{ id: 'op-2', name: 'Lina' }];
    api.read.mockResolvedValue({ ...OPEN, operators, operator: operators[0]! });
    await open();

    const named = q('support-access-operator-op-2')?.querySelector('input') as HTMLInputElement;
    expect(named.checked).toBe(true);
    q('support-access-grant')!.click();
    await settle();

    expect(api.grant).toHaveBeenCalledExactlyOnceWith('c1', 24, null, 'op-2');
  });

  it('says it is open to no one once the operator named has no account, never to every operator', async () => {
    api.read.mockResolvedValue({ ...OPEN, operatorGone: true });
    await open();

    expect(q('support-access-open-to-gone')?.textContent).toContain('support_page.open_to_gone');
    expect(q('support-access-open')).toBeNull();
    expect(q('support-access-open-to')).toBeNull();
  });

  it('asks no choice of operator when no operator could be named', async () => {
    await open();

    expect(q('support-access-operator')).toBeNull();
  });

  it('says a name no longer offered was refused, and reads again whom it may name', async () => {
    api.read.mockResolvedValue({ ...CLOSED, operators: [{ id: 'op-1', name: 'Sami' }] });
    api.grant.mockReset().mockRejectedValue(new SupportAccessRefused('support_operator'));
    await open();
    expect(api.read).toHaveBeenCalledOnce();
    (q('support-access-operator-op-1')!.querySelector('input') as HTMLInputElement).click();
    await settle();

    q('support-access-grant')!.click();
    await settle();

    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(said.map(({ kind, key }) => `${kind}:${key}`)).toEqual([
      'failure:support_page.refused.support_operator',
    ]);
    expect(api.read).toHaveBeenCalledTimes(2);
  });

  it('says nothing changed when the owner does not give the proof', async () => {
    stepUp.request.mockReset().mockResolvedValue(false);
    api.grant.mockReset().mockRejectedValue(new SupportAccessRefused('step_up_required'));
    await open();

    q('support-access-grant')!.click();
    await settle();

    expect(api.grant).toHaveBeenCalledOnce();
    expect(q('support-access-closed')).not.toBeNull();
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(said.map(({ kind, key }) => `${kind}:${key}`)).toEqual([
      'failure:support_page.refused.step_up_required',
    ]);
  });

  it("adds nothing of its own to the demo's refusal, which the toast has said", async () => {
    api.grant.mockReset().mockRejectedValue(refusedByTheDemo(new SupportAccessRefused('network')));
    await open();

    q('support-access-grant')!.click();
    await settle();

    expect(q('support-access-closed')).not.toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);
  });

  it('keeps the operator picked when the page is read again and it is open to the same one', async () => {
    const operators = [
      { id: 'op-1', name: 'Sami' },
      { id: 'op-2', name: 'Lina' },
    ];
    api.read.mockImplementation(async () => ({ ...CLOSED, operators }));
    await open();
    (q('support-access-operator-op-2')!.querySelector('input') as HTMLInputElement).click();
    await settle();

    await announceToEveryone('support_grant', 'support_grant.revoked');
    await settle();

    const named = q('support-access-operator-op-2')?.querySelector('input') as HTMLInputElement;
    expect(named.checked).toBe(true);
  });
});
