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
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { provideStillAppearance } from '../shared/testing/appearance';
import { failureToasts, provideQuietFeedback, successToasts } from '../shared/testing/feedback';
import { ACCOUNT_NAME_MAX, AccountName } from './account-name';
import { AccountNameApi, AccountNameRefused } from './account-name-api';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

describe('AccountName', () => {
  const api = { save: vi.fn() };
  const me = signal({ user: { displayName: 'Nadia' } });
  const auth = {
    me,
    accountCorrected: (corrected: { displayName: string }) => me.set({ user: corrected }),
  };
  let fixture: ComponentFixture<AccountName>;

  beforeEach(async () => {
    api.save.mockReset().mockResolvedValue(undefined);
    me.set({ user: { displayName: 'Nadia' } });
    await TestBed.configureTestingModule({
      imports: [AccountName],
      providers: [
        provideStillAppearance(),
        provideQuietFeedback(),
        { provide: AccountNameApi, useValue: api },
        { provide: AuthFacade, useValue: auth },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    }).compileComponents();
    fixture = TestBed.createComponent(AccountName);
    fixture.detectChanges();
  });

  const at = <T extends HTMLElement>(id: string) =>
    (fixture.nativeElement as HTMLElement).querySelector<T>(`[data-testid="${id}"]`);
  const field = () => at<HTMLInputElement>('account-name-field')!;
  const button = () => at<HTMLButtonElement>('account-name-submit')!;
  const problem = () => at('account-name-error')?.textContent?.trim() ?? null;

  function type(value: string): void {
    field().value = value;
    field().dispatchEvent(new Event('input'));
    fixture.detectChanges();
  }

  async function press(): Promise<void> {
    button().click();
    await fixture.whenStable();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  it('saves a corrected name, trimmed, and has nothing left to save', async () => {
    expect(field().value).toBe('Nadia');
    expect(button().disabled).toBe(true);
    type('  Nadia Trabelsi ');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);

    await press();

    expect(api.save).toHaveBeenCalledExactlyOnceWith('Nadia Trabelsi');
    expect(successToasts()).toEqual(['account.name.saved']);
    expect(field().value).toBe('Nadia Trabelsi');
    expect(button().disabled).toBe(true);
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('asks for a name before anything is sent, and says how long one may be', () => {
    type('   ');
    expect(problem()).toBe('account.name.problems.value_required');
    expect(button().disabled).toBe(true);

    type('é'.repeat(ACCOUNT_NAME_MAX));
    expect(problem()).toBeNull();
    expect(button().disabled).toBe(false);

    type('é'.repeat(ACCOUNT_NAME_MAX + 1));
    expect(problem()).toContain('form.errors.max_length');
    expect(problem()).toContain(`${ACCOUNT_NAME_MAX + 1} / ${ACCOUNT_NAME_MAX}`);
    expect(button().disabled).toBe(true);
  });

  it('keeps what was typed when it could not be saved, saying why under the field', async () => {
    api.save.mockRejectedValue(new AccountNameRefused('network'));
    type('Nadia T.');
    await press();

    expect(field().value).toBe('Nadia T.');
    expect(problem()).toBe('account.name.problems.network');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);
    expect(failureToasts()).toEqual([]);

    api.save.mockRejectedValue(new AccountNameRefused({ unknown: 'of_tomorrow' }));
    type('Nadia Tr.');
    expect(problem()).toBeNull();
    await press();
    expect(problem()).toBe('feedback.unknown_refusal');
  });

  it('sends the same name again once the server answers, without a letter changed', async () => {
    api.save.mockRejectedValueOnce(new AccountNameRefused('network'));
    type('Nadia T.');
    await press();
    expect(problem()).toBe('account.name.problems.network');
    expect(button().disabled).toBe(false);

    await press();

    expect(api.save).toHaveBeenCalledTimes(2);
    expect(successToasts()).toEqual(['account.name.saved']);
    expect(problem()).toBeNull();
  });

  it('keeps what is typed while a save is on its way, still to be saved', async () => {
    let answer: () => void = () => undefined;
    api.save.mockReturnValueOnce(new Promise<void>((resolve) => (answer = resolve)));
    type('Nadia T.');
    button().click();
    type('Nadia Trabelsi');
    answer();
    await vi.waitFor(() => expect(successToasts()).toEqual(['account.name.saved']));
    fixture.detectChanges();

    expect(field().value).toBe('Nadia Trabelsi');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);
    expect(button().disabled).toBe(false);
  });

  it('shows the name another tab corrected, unless one is being typed here', () => {
    me.set({ user: { displayName: 'Nadia B.' } });
    fixture.detectChanges();
    expect(field().value).toBe('Nadia B.');

    type('Nadia C.');
    me.set({ user: { displayName: 'Nadia D.' } });
    fixture.detectChanges();
    expect(field().value).toBe('Nadia C.');
  });
});
