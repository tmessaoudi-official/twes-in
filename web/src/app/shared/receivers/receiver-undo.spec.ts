// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslateService, TranslateService } from '@ngx-translate/core';
import type { FormAnswer } from '../feedback/request-state';
import type { KeepsError } from '../feedback/undone-elsewhere';
import { effectToasts, failuresSaid, offeredNext, provideQuietFeedback } from '../testing/feedback';
import type { Receiver, ReceiverChoice } from './receiver';
import { ReceiverCorrections } from './receiver-undo';

const karim: Receiver = { name: 'Karim', contactId: 'kc1' };
const leila: Receiver = { name: 'Leila', contactId: null };
const chosen = {
  karim: { contactId: 'kc1', name: null, addToContacts: false },
  leila: { contactId: null, name: 'Leila', addToContacts: false },
};

describe('ReceiverCorrections', () => {
  const error = signal<ReturnType<KeepsError['error']>>(null);
  const facade: KeepsError = { error, clearError: () => error.set(null) };
  const correct =
    vi.fn<(receivedBy: ReceiverChoice | null) => Promise<FormAnswer<Receiver | null>>>();
  const kept = vi.fn();

  beforeEach(() => {
    error.set(null);
    correct.mockReset();
    kept.mockReset();
    TestBed.configureTestingModule({
      providers: [provideTranslateService({ lang: 'fr' }), provideQuietFeedback()],
    });
  });

  function say(before: Receiver | null, now: Receiver | null): void {
    TestBed.inject(ReceiverCorrections).say<Receiver | null>({
      said: 'quotes.receiver_corrected',
      before,
      now,
      correct,
      receiverOf: (answered) => answered,
      kept,
      facade,
      errors: 'quotes.errors',
    });
  }

  /** Presses the last « Annuler » offered, once `times` corrections in all are said. */
  async function undo(times: number): Promise<void> {
    offeredNext()!.run();
    await vi.waitFor(() => expect(effectToasts()).toHaveLength(times));
  }

  it('names the same two people however often it is undone, from what the API answered alone', async () => {
    correct.mockImplementation(async (receivedBy) => ({
      kept: receivedBy?.contactId === 'kc1' ? karim : leila,
    }));
    say(karim, leila);

    await undo(2);
    await undo(3);
    await undo(4);

    expect(correct.mock.calls).toEqual([[chosen.karim], [chosen.leila], [chosen.karim]]);
    expect(kept.mock.calls).toEqual([[karim], [leila], [karim]]);
    expect(effectToasts()[3]).toBe('quotes.receiver_corrected:corrigeable');
  });

  it('names nobody again where nobody was named', async () => {
    correct.mockResolvedValue({ kept: null });
    say(null, leila);

    await undo(2);

    expect(correct).toHaveBeenCalledExactlyOnceWith(null);
  });

  it('says what the API refused it for, and offers nothing more', async () => {
    TestBed.inject(TranslateService).setTranslation('fr', {
      import: { rejections: { unknown_choice: 'Ce choix n’existe plus.' } },
    });
    correct.mockResolvedValue({
      refused: [{ field: 'receivedBy', reason: 'unknown_choice', params: {} }],
    });
    say(karim, leila);
    offeredNext()!.run();

    await vi.waitFor(() =>
      expect(failuresSaid()).toEqual([
        {
          key: 'receivers.undo_refused',
          params: { why: 'Ce choix n’existe plus.' },
        },
      ]),
    );
    expect(effectToasts()).toHaveLength(1);
  });

  it('says any other failure as a toast, taken off the screen, which may show another document', async () => {
    correct.mockImplementation(async () => {
      error.set('network');
      return null;
    });
    say(karim, leila);
    offeredNext()!.run();

    await vi.waitFor(() =>
      expect(failuresSaid().map(({ key }) => key)).toEqual(['quotes.errors.network']),
    );
    expect(error()).toBeNull();
    expect(kept).not.toHaveBeenCalled();
  });
});
