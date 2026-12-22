// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { FormatFacade } from '../shared/i18n/format-facade';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { DeliveryNoteCreditNotice } from './delivery-note-credit-notice';
import { DeliveryNotesFacade } from './delivery-notes-facade';
import type { DeliveryNoteCredit } from './delivery-notes-types';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      delivery_notes: {
        credit_over: 'Dépassé : {{owed}} + {{total}} sur {{limit}} {{currency}}',
        credit_unchecked: 'Plafond non vérifié',
      },
    });
  }
}

const position = (over: boolean): DeliveryNoteCredit => ({
  limit: '1200.000',
  owed: '1000.000',
  noteTotal: '300.000',
  afterDelivery: '1300.000',
  over,
});

describe('DeliveryNoteCreditNotice', () => {
  const credit = vi.fn();

  async function render(inputs: Record<string, unknown> = {}) {
    await TestBed.configureTestingModule({
      imports: [DeliveryNoteCreditNotice],
      providers: [
        provideQuietFeedback(),
        provideTranslateService({
          fallbackLang: 'fr',
          loader: provideTranslateLoader(StaticLoader),
        }),
        { provide: FormatFacade, useValue: { amount: (v: string) => v, locale: () => 'fr' } },
        { provide: DeliveryNotesFacade, useValue: { credit } },
      ],
    }).compileComponents();
    const fixture = TestBed.createComponent(DeliveryNoteCreditNotice);
    const all = {
      companyId: 'c1',
      noteId: 'n1',
      customerId: 'k1',
      status: 'draft',
      total: '300.000',
      currency: 'TND',
      scale: 3,
      ...inputs,
    };
    for (const [name, value] of Object.entries(all)) fixture.componentRef.setInput(name, value);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    return { fixture, el: fixture.nativeElement as HTMLElement };
  }
  const notice = (el: HTMLElement) => el.querySelector('[data-testid="delivery-note-credit-over"]');
  const unchecked = (el: HTMLElement) =>
    el.querySelector('[data-testid="delivery-note-credit-unchecked"]');

  beforeEach(() => credit.mockReset());

  it('warns, as an alert naming what is owed, the note and the limit, when the delivery passes the limit', async () => {
    credit.mockResolvedValue(position(true));
    const { el } = await render();

    expect(credit).toHaveBeenCalledWith('c1', 'n1');
    expect(notice(el)?.textContent?.trim()).toBe('Dépassé : 1000.000 + 300.000 sur 1200.000 TND');
    expect(notice(el)?.getAttribute('role')).toBe('alert');
  });

  it('says nothing when the delivery stays under the limit', async () => {
    credit.mockResolvedValue(position(false));
    const { el } = await render();
    expect(notice(el)).toBeNull();
    expect(unchecked(el)).toBeNull();
  });

  // Audit 2026-10-06, G-12: the warning exists to stop a delivery past the limit, so its absence must not be silent.
  it('says the limit was not checked when the position could not be read', async () => {
    credit.mockResolvedValue(null);
    const { el } = await render();

    expect(notice(el)).toBeNull();
    expect(unchecked(el)?.textContent?.trim()).toBe('Plafond non vérifié');
  });

  it('reads again when the note’s total changes, since that changes the answer', async () => {
    credit.mockResolvedValue(position(false));
    const { fixture, el } = await render();
    expect(credit).toHaveBeenCalledTimes(1);

    credit.mockResolvedValue(position(true));
    fixture.componentRef.setInput('total', '900.000');
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(credit).toHaveBeenCalledTimes(2);
    expect(notice(el)).not.toBeNull();
  });

  // Another customer, the same total: the former one's answer let the delivery pass the limit unsaid.
  it('reads again for another customer, saying nothing of the former one meanwhile', async () => {
    credit.mockResolvedValue(position(true));
    const { fixture, el } = await render();
    let answer: (credit: DeliveryNoteCredit) => void = () => undefined;
    credit.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    fixture.componentRef.setInput('customerId', 'k2');
    fixture.detectChanges();
    expect(credit).toHaveBeenCalledTimes(2);
    expect(notice(el)).toBeNull();

    answer(position(true));
    await fixture.whenStable();
    fixture.detectChanges();
    expect(notice(el)).not.toBeNull();
  });

  it('keeps the answer to the last question, whichever comes last', async () => {
    let late: (credit: DeliveryNoteCredit) => void = () => undefined;
    credit.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    const { fixture, el } = await render();
    credit.mockResolvedValue(position(true));
    fixture.componentRef.setInput('total', '900.000');
    fixture.detectChanges();
    await fixture.whenStable();
    late(position(false));
    await fixture.whenStable();
    fixture.detectChanges();
    expect(notice(el)).not.toBeNull();
  });

  it.each(['invoice', 'customer'])(
    'reads again when a change of its %s moves what the customer owes or may owe',
    async (kind) => {
      credit.mockResolvedValue(position(false));
      const { fixture, el } = await render();
      credit.mockResolvedValue(position(true));
      await announceSaved(kind, 'x1');
      // whenStable() does not wait for the mocked facade's answer.
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
      expect(notice(el)).not.toBeNull();
    },
  );
});
