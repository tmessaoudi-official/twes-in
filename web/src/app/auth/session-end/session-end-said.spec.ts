// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { Feedback } from '../../shared/feedback/feedback';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { TextsParts } from '../../shared/i18n/texts-part';
import { provideQuietFeedback, type RecordedFeedback } from '../../shared/testing/feedback';
import { SessionEndSaid } from './session-end-said';

describe('SessionEndSaid', () => {
  const texts = { open: vi.fn(async () => undefined) };

  beforeEach(() => {
    texts.open.mockClear();
    TestBed.configureTestingModule({
      providers: [
        provideQuietFeedback(),
        { provide: TextsParts, useValue: texts },
        { provide: FormatFacade, useValue: { day: (day: string) => `le ${day.slice(0, 10)}` } },
      ],
    });
  });

  const said = () => (TestBed.inject(Feedback) as RecordedFeedback).said;

  it('says a changed password in the words its own change says it in', async () => {
    await TestBed.inject(SessionEndSaid).say({ done: 'password_changed', finalAt: null });

    expect(texts.open).toHaveBeenCalledWith('account');
    expect(said()).toMatchObject([{ kind: 'success', key: 'account.password.changed' }]);
  });

  it('says a closed account with the day its deletion is final, which signing in before takes back', async () => {
    await TestBed.inject(SessionEndSaid).say({
      done: 'account_deletion',
      finalAt: '2026-10-20T15:00:00+00:00',
    });

    expect(said()).toMatchObject([
      { key: 'account.deletion.done', params: { day: 'le 2026-10-20' } },
    ]);
  });
});
