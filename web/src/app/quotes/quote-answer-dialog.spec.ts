// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { formatDay } from '../shared/i18n/format';
import { FormatFacade } from '../shared/i18n/format-facade';
import { QuoteAnswerDialog, type QuoteAnswerDialogData } from './quote-answer-dialog';
import { REFUSAL_REASON_MAX } from './quote-forms';
import { Session } from '../shared/session/session';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      form: { errors: { date: 'Saisissez un jour valide.' } },
      receivers: {
        received_by: 'Reçu par',
        required: 'Nommez qui a reçu.',
        add_to_contacts: 'Ajouter à ses contacts',
      },
      import: {
        rejections: {
          on_or_after: 'Date refusée : le {{day}} au plus tôt.',
          lines_required: 'Ajoutez au moins une ligne.',
          receiver_off: '« Reçu par » est désactivé pour ce document : videz ce champ.',
        },
      },
    });
  }
}

// A refusal said only by a disabled button: the answer's confirmation greyed out on a wrong day said nothing.
describe('QuoteAnswerDialog', () => {
  const ref = { close: vi.fn() };
  const answer = vi.fn<QuoteAnswerDialogData['answer']>();

  async function open(data: Omit<QuoteAnswerDialogData, 'answer' | 'subject'>) {
    ref.close.mockReset();
    answer.mockReset().mockResolvedValue({ kept: true });
    TestBed.configureTestingModule({
      imports: [QuoteAnswerDialog],
      providers: [
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        {
          provide: Session,
          useValue: {
            me: () => null,
            hasPermission: (permission: string) => permission === 'customer.write',
            hasModule: () => true,
          },
        },
        { provide: MAT_DIALOG_DATA, useValue: { subject: ['DEV-2026-00001'], ...data, answer } },
        { provide: MatDialogRef, useValue: ref },
        {
          provide: FormatFacade,
          useValue: {
            locale: () => 'fr-TN',
            dateFormat: () => 'auto',
            day: (value: string) => formatDay(value, 'fr-TN', 'auto'),
          },
        },
      ],
    });
    const fixture = TestBed.createComponent(QuoteAnswerDialog);
    await fixture.whenStable();
    const el = fixture.nativeElement as HTMLElement;
    const q = <T extends HTMLElement>(id: string) => el.querySelector<T>(`[data-testid="${id}"]`);
    const typeDay = async (text: string) => {
      const input = q<HTMLInputElement>('quote-answered-on')!;
      input.value = text;
      input.dispatchEvent(new Event('input'));
      await fixture.whenStable();
    };
    const confirm = async () => {
      q<HTMLButtonElement>('quote-answer-confirm')!.click();
      await fixture.whenStable();
    };
    const typeName = async (text: string) => {
      const input = q<HTMLInputElement>('quote-receiver-name')!;
      input.value = text;
      input.dispatchEvent(new Event('input'));
      await fixture.whenStable();
    };
    return { q, typeDay, confirm, typeName, fixture };
  }

  const contacts = Promise.resolve([{ contactId: 'k1-c1', name: 'Ahmed Ben Salah' }]);

  it('asks nobody where the customer’s quotes name nobody', async () => {
    const { q, confirm } = await open({ kind: 'accept' });

    expect(q('quote-receiver-name')).toBeNull();
    await confirm();
    expect(answer).toHaveBeenCalledWith(expect.objectContaining({ receivedBy: null }));
  });

  it('names who answered as typed, added to the customer’s contacts only when ticked, empty and unticked as it opens', async () => {
    const { q, confirm, typeName, fixture } = await open({
      kind: 'refuse',
      receiver: { required: false, contacts },
    });

    expect(q<HTMLInputElement>('quote-receiver-name')!.value).toBe('');
    expect(q('quote-receiver-add')).toBeNull();
    await typeName(' Sami Trabelsi ');
    const tick = q('quote-receiver-add')?.querySelector('input');
    expect((tick as HTMLInputElement).checked).toBe(false);
    tick!.click();
    await fixture.whenStable();
    await confirm();

    expect(answer).toHaveBeenCalledWith({
      answeredOn: '',
      refusalReason: '',
      signed: null,
      receivedBy: { contactId: null, name: 'Sami Trabelsi', addToContacts: true },
    });
    expect(ref.close).toHaveBeenCalledWith(true);
  });

  it('says under « Reçu par » that it is required, and answers nothing until someone is named', async () => {
    const { q, confirm, typeName } = await open({
      kind: 'accept',
      receiver: { required: true, contacts },
    });

    await confirm();
    expect(answer).not.toHaveBeenCalled();
    expect(q('quote-receiver-error')?.textContent).toContain('Nommez qui a reçu.');

    await typeName('Sami');
    await confirm();
    expect(answer).toHaveBeenCalledWith(
      expect.objectContaining({
        receivedBy: { contactId: null, name: 'Sami', addToContacts: false },
      }),
    );
  });

  it('says a refusal of who answered under « Reçu par » and stays open', async () => {
    const { q, confirm, typeName } = await open({
      kind: 'accept',
      receiver: { required: false, contacts },
    });
    answer.mockResolvedValueOnce({
      refused: [{ field: 'receivedBy', reason: 'receiver_off', params: {} }],
    });

    await typeName('Sami');
    await confirm();

    expect(ref.close).not.toHaveBeenCalled();
    expect(q('quote-receiver-error')?.textContent).toContain('« Reçu par » est désactivé');
    expect(q('quote-answer-refused')).toBeNull();
  });

  it.each([
    ['answeredOn', 'quote-answered-on'],
    ['refusalReason', 'quote-refusal-reason'],
    ['receivedBy', 'quote-receiver-name'],
  ])('puts the cursor on the field the API refused: %s', async (field, testId) => {
    const { q, confirm } = await open({ kind: 'refuse', receiver: { required: false, contacts } });
    answer.mockResolvedValue({ refused: [{ field, reason: 'lines_required', params: {} }] });
    q('quote-answer-confirm')!.focus();
    await confirm();

    await vi.waitFor(() => expect(document.activeElement).toBe(q(testId)));
  });

  it('puts the cursor on a reason too long to be sent, rather than doing nothing', async () => {
    const { q, confirm, fixture } = await open({ kind: 'refuse' });
    const reason = q<HTMLTextAreaElement>('quote-refusal-reason')!;
    reason.value = 'x'.repeat(REFUSAL_REASON_MAX + 1);
    reason.dispatchEvent(new Event('input'));
    await fixture.whenStable();
    await confirm();

    expect(answer).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(reason);
  });

  it('says a day that is not one under its field, stays open and puts the cursor there', async () => {
    const { q, typeDay, confirm } = await open({ kind: 'refuse' });

    await typeDay('31/02/2026');
    expect(q<HTMLButtonElement>('quote-answer-confirm')!.disabled).toBe(false);
    await confirm();

    expect(ref.close).not.toHaveBeenCalled();
    expect(answer).not.toHaveBeenCalled();
    expect(q('quote-answered-on-error')?.textContent).toContain('Saisissez un jour valide.');
    expect(document.activeElement).toBe(q('quote-answered-on'));
  });

  it('answers on the day written, and closes once the answer is kept', async () => {
    const { typeDay, confirm } = await open({ kind: 'accept' });

    await typeDay('01/10/2026');
    await confirm();

    expect(answer).toHaveBeenCalledWith({
      answeredOn: '2026-10-01',
      refusalReason: '',
      signed: null,
      receivedBy: null,
    });
    expect(ref.close).toHaveBeenCalledWith(true);
  });

  it('answers on the company’s today when no day is written', async () => {
    const { q, confirm } = await open({ kind: 'accept' });

    await confirm();

    expect(q('quote-answered-on-error')).toBeNull();
    expect(answer).toHaveBeenCalledWith({
      answeredOn: '',
      refusalReason: '',
      signed: null,
      receivedBy: null,
    });
  });

  it('stays open on a refused day, saying why under it in its figures, and what no field takes below', async () => {
    const { q, typeDay, confirm } = await open({ kind: 'refuse' });
    answer.mockResolvedValueOnce({
      refused: [
        { field: 'answeredOn', reason: 'on_or_after', params: { day: '2026-10-05' } },
        { field: 'quote', reason: 'lines_required', params: {} },
      ],
    });

    await typeDay('01/10/2026');
    await confirm();

    expect(ref.close).not.toHaveBeenCalled();
    expect(q('quote-answered-on-error')?.textContent).toContain(
      `Date refusée : le ${formatDay('2026-10-05', 'fr-TN', 'auto')} au plus tôt.`,
    );
    expect(q('quote-answer-refused')?.textContent?.trim()).toBe('Ajoutez au moins une ligne.');

    await typeDay('06/10/2026');
    expect(q('quote-answered-on-error')).toBeNull();
  });
});
