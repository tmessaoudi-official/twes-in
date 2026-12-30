// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { type ComponentFixture, TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Feedback } from '../shared/feedback/feedback';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { FormatFacade } from '../shared/i18n/format-facade';
import { StepUp } from '../shared/step-up/step-up';
import { provideStillAppearance } from '../shared/testing/appearance';
import { provideQuietFeedback, RecordedFeedback, successToasts } from '../shared/testing/feedback';
import { AccountEmail } from './account-email';
import { AccountEmailApi, AccountEmailRefused, type WaitingEmail } from './account-email-api';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

const OLD = 'nadia@exemple.tn';
const NEW = 'nadia.t@exemple.tn';

describe('AccountEmail', () => {
  const waiting = { email: NEW, expiresAt: '2026-12-26T20:15:00+00:00' };
  const api = { waiting: vi.fn(), ask: vi.fn(), confirm: vi.fn(), takeBack: vi.fn() };
  const me = signal({ user: { email: OLD } });
  const auth = {
    me,
    accountCorrected: (corrected: { email: string }) => me.set({ user: corrected }),
    refresh: vi.fn(),
  };
  const request = vi.fn();
  let fixture: ComponentFixture<AccountEmail>;

  beforeEach(async () => {
    api.waiting.mockReset().mockResolvedValue(null);
    api.ask.mockReset().mockResolvedValue(waiting);
    api.confirm.mockReset().mockResolvedValue(undefined);
    api.takeBack.mockReset().mockResolvedValue(undefined);
    request.mockReset().mockResolvedValue(true);
    auth.refresh.mockReset().mockResolvedValue(undefined);
    me.set({ user: { email: OLD } });
    await TestBed.configureTestingModule({
      imports: [AccountEmail],
      providers: [
        provideStillAppearance(),
        provideQuietFeedback(),
        { provide: AccountEmailApi, useValue: api },
        { provide: AuthFacade, useValue: auth },
        { provide: FormatFacade, useValue: { time: () => '21:15' } },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    }).compileComponents();
    vi.spyOn(TestBed.inject(StepUp), 'request').mockImplementation(request);
  });

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(AccountEmail);
    fixture.detectChanges();
    await settled();
  }

  async function settled(): Promise<void> {
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  const at = <T extends HTMLElement>(id: string) =>
    (fixture.nativeElement as HTMLElement).querySelector<T>(`[data-testid="${id}"]`);
  const said = (id: string) => at(id)?.textContent?.trim() ?? null;

  function type(id: string, value: string): void {
    const field = at<HTMLInputElement>(id)!;
    field.value = value;
    field.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  }

  async function press(id: string): Promise<void> {
    at<HTMLButtonElement>(id)!.click();
    await settled();
  }

  it('mails a code to the new address, then waits for it, the old one still in force', async () => {
    await open();
    expect(said('account-email-current')).toBe(OLD);
    expect(at<HTMLButtonElement>('account-email-submit')!.disabled).toBe(true);

    type('account-email-field', ` ${NEW} `);
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);
    await press('account-email-submit');

    expect(api.ask).toHaveBeenCalledWith(NEW);
    expect(successToasts()).toEqual(['account.email.sent']);
    expect(said('account-email-waiting')).toContain(NEW);
    expect(said('account-email-current')).toBe(OLD);
    expect(at('account-email-ask')).toBeNull();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('puts the new address in force once its code is typed, spaces and all', async () => {
    api.waiting.mockResolvedValue(waiting);
    await open();

    type('account-email-code', '123 456');
    await press('account-email-confirm-submit');

    expect(api.confirm).toHaveBeenCalledWith('123456');
    expect(said('account-email-current')).toBe(NEW);
    expect(successToasts()).toEqual(['account.email.changed']);
    expect(at('account-email-ask')).not.toBeNull();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('asks who is at the screen when the API does, and says so when nobody proves it', async () => {
    api.ask.mockRejectedValueOnce(new AccountEmailRefused('step_up_required'));
    await open();
    type('account-email-field', NEW);
    await press('account-email-submit');
    expect(request).toHaveBeenCalledWith('account.email.step_up');
    expect(api.ask).toHaveBeenCalledTimes(2);
    expect(at('account-email-waiting')).not.toBeNull();

    api.ask.mockReset().mockRejectedValue(new AccountEmailRefused('step_up_required'));
    request.mockResolvedValue(false);
    await press('account-email-again');
    expect(api.ask).toHaveBeenCalledTimes(1);
    expect(said('account-email-code-error')).toBe('account.email.problems.step_up_required');
  });

  it('refuses an address that is not one before sending it, and says what the API refused', async () => {
    await open();
    type('account-email-field', 'nadia@exemple');
    await press('account-email-submit');
    expect(api.ask).not.toHaveBeenCalled();
    expect(said('account-email-error')).toBe('account.email.problems.invalid_email');

    type('account-email-field', OLD);
    expect(at('account-email-error')).toBeNull();
    api.ask.mockRejectedValue(new AccountEmailRefused('unchanged'));
    await press('account-email-submit');
    expect(said('account-email-error')).toBe('account.email.problems.unchanged');
    expect(at<HTMLInputElement>('account-email-field')!.value).toBe(OLD);

    type('account-email-field', `${'a'.repeat(250)}@exemple.tn`);
    expect(said('account-email-error')).toContain('form.errors.max_length');
  });

  it('keeps the code asked for after a wrong one', async () => {
    api.waiting.mockResolvedValue(waiting);
    api.confirm.mockRejectedValue(new AccountEmailRefused('invalid_code'));
    await open();
    type('account-email-code', '000000');
    await press('account-email-confirm-submit');
    expect(said('account-email-code-error')).toBe('account.email.problems.invalid_code');
    expect(at('account-email-waiting')).not.toBeNull();
    expect(said('account-email-current')).toBe(OLD);
  });

  it.each(['email_change_over', 'email_taken'] as const)(
    'goes back to the address, still written, once the change ended as %s',
    async (code) => {
      api.waiting.mockResolvedValue(waiting);
      api.confirm.mockRejectedValue(new AccountEmailRefused(code));
      await open();
      type('account-email-code', '123456');
      await press('account-email-confirm-submit');
      expect(at('account-email-waiting')).toBeNull();
      expect(at<HTMLInputElement>('account-email-field')!.value).toBe(NEW);
      expect(said('account-email-error')).toBe(`account.email.problems.${code}`);
    },
  );

  // « Demandez-en un autre », said under the address: the button that asks for it answers.
  it('asks another code for the same address once the last one is worth nothing', async () => {
    api.waiting.mockResolvedValue(waiting);
    api.confirm.mockRejectedValue(new AccountEmailRefused('email_change_over'));
    await open();
    type('account-email-code', '123456');
    await press('account-email-confirm-submit');
    expect(at<HTMLButtonElement>('account-email-submit')!.disabled).toBe(false);

    await press('account-email-submit');

    expect(api.ask).toHaveBeenCalledExactlyOnceWith(NEW);
    expect(at('account-email-waiting')).not.toBeNull();
  });

  it.each([
    'network',
    'too_many_attempts',
    'step_up_required',
    'invalid',
    { unknown: 'of_tomorrow' },
  ] as const)(
    'sends the same address again after %s, and holds only what the address itself must change',
    async (code) => {
      api.ask.mockRejectedValue(new AccountEmailRefused(code));
      if (code === 'step_up_required') request.mockResolvedValue(false);
      await open();
      type('account-email-field', NEW);
      await press('account-email-submit');
      expect(at('account-email-error')).not.toBeNull();
      expect(at<HTMLButtonElement>('account-email-submit')!.disabled).toBe(false);

      for (const wrong of ['unchanged', 'email_taken', 'invalid_email'] as const) {
        api.ask.mockRejectedValue(new AccountEmailRefused(wrong));
        type('account-email-field', NEW);
        await press('account-email-submit');
        expect(at<HTMLButtonElement>('account-email-submit')!.disabled, wrong).toBe(true);
      }
    },
  );

  it('holds the address as sent while its code is on the way', async () => {
    let answer: (waiting: WaitingEmail) => void = () => undefined;
    api.ask.mockReturnValue(new Promise<WaitingEmail>((resolve) => (answer = resolve)));
    await open();
    type('account-email-field', NEW);
    at<HTMLButtonElement>('account-email-submit')!.click();
    fixture.detectChanges();
    expect(at<HTMLInputElement>('account-email-field')!.readOnly).toBe(true);

    answer(waiting);
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(at('account-email-waiting')).not.toBeNull();
    });
  });

  // Asked for again on the phone since, the code typed here is the one of that other address.
  it('names the address put in force, not the one this tab last knew', async () => {
    const other = 'nadia@autre.tn';
    api.waiting.mockResolvedValue(waiting);
    auth.refresh.mockImplementation(async () => me.set({ user: { email: other } }));
    await open();
    type('account-email-code', '123456');
    await press('account-email-confirm-submit');
    expect(said('account-email-current')).toBe(other);
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
      expect.objectContaining({ key: 'account.email.changed', params: { email: other } }),
    ]);
  });

  it('sends another code to the same address, or keeps the current one', async () => {
    api.waiting.mockResolvedValue(waiting);
    await open();
    await press('account-email-again');
    expect(api.ask).toHaveBeenCalledWith(NEW);

    await press('account-email-take-back');
    expect(api.takeBack).toHaveBeenCalledOnce();
    expect(at('account-email-waiting')).toBeNull();
    expect(successToasts()).toEqual(['account.email.sent', 'account.email.taken_back']);
  });

  it('waits no more once another tab confirmed the change', async () => {
    api.waiting.mockResolvedValue(waiting);
    await open();
    me.set({ user: { email: NEW } });
    fixture.detectChanges();
    expect(at('account-email-waiting')).toBeNull();
    expect(said('account-email-current')).toBe(NEW);
  });

  it('says it could not read whether a change waits, and reads again when asked', async () => {
    api.waiting.mockRejectedValueOnce(new AccountEmailRefused('network'));
    await open();
    expect(at('account-email-ask')).toBeNull();
    expect(at('account-email-unread')).not.toBeNull();
    await press('account-email-read-again');
    expect(at('account-email-ask')).not.toBeNull();
  });
});
