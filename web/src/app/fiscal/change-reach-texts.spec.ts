// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateCompiler,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import changeReachAr from '../../../public/i18n/change-reach/ar.json';
import changeReachEn from '../../../public/i18n/change-reach/en.json';
import changeReachFr from '../../../public/i18n/change-reach/fr.json';
import {
  ChangeReachDialog,
  type ChangeReachData,
} from '../shared/change-reach/change-reach-dialog';
import { PluralCompiler } from '../shared/i18n/plural-compiler';

// The dialog in its shipped words: each kind counted in its plural form, and what follows for each list. It reads a
// texts file, which shared/ may not, so it lives beside the taxes, the first change that opens it.
class StaticLoader implements TranslateLoader {
  getTranslation(lang: string) {
    return of({
      ...({ fr: changeReachFr, en: changeReachEn, ar: changeReachAr }[lang] ?? {}),
      actions: { kind: { corrigeable: 'Corrigeable' } },
    });
  }
}

describe('ChangeReachDialog', () => {
  const close = vi.fn();

  function render(data: ChangeReachData, lang = 'fr'): HTMLElement {
    close.mockReset();
    TestBed.configureTestingModule({
      imports: [ChangeReachDialog],
      providers: [
        provideTranslateService({
          lang,
          loader: provideTranslateLoader(() => new StaticLoader()),
          compiler: { provide: TranslateCompiler, useClass: PluralCompiler },
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close } },
        { provide: MAT_DIALOG_DATA, useValue: data },
      ],
    });
    const fixture = TestBed.createComponent(ChangeReachDialog);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  const text = (host: HTMLElement, id: string) =>
    (host.querySelector(`[data-testid="${id}"]`)?.textContent ?? '').replace(/\s+/g, ' ').trim();

  it('counts each kind a regime refuses and each it leaves bare, and says what follows for each', () => {
    const host = render({
      change: 'vat_regime',
      uses: [
        { kind: 'invoice.draft', count: 2 },
        { kind: 'recurring_invoice.model', count: 1 },
      ],
      lacking: [{ kind: 'delivery_note.draft', count: 1 }],
      unread: false,
    });

    expect(text(host, 'change-reach-title')).toBe('Changer le régime de TVA de l’entreprise');
    expect(text(host, 'change-reach-uses')).toBe('2 brouillons de facture 1 facture récurrente');
    expect(text(host, 'change-reach-lacking')).toBe('1 bon de livraison en brouillon');
    const said = host.textContent ?? '';
    expect(said).toContain('refusés à l’émission tant que ces taxes y restent');
    expect(said).toContain('émis tels quels, sans ces taxes, tant que vous ne les modifiez pas');
    expect(text(host, 'change-reach-kind')).toContain('Corrigeable');
    expect(host.querySelector('[data-testid="change-reach-unread"]')).toBeNull();
  });

  it('says a tax change issues the drafts at its new values, and keeps the form on the first answer', () => {
    const host = render({
      change: 'tax',
      uses: [{ kind: 'quote.draft', count: 3 }],
      lacking: [],
      unread: false,
    });

    expect(text(host, 'change-reach-uses')).toBe('3 devis en brouillon');
    expect(host.textContent).toContain('établis avec ses nouvelles valeurs');
    expect(host.querySelector('[data-testid="change-reach-lacking"]')).toBeNull();
    (host.querySelector('[data-testid="change-reach-keep"]') as HTMLButtonElement).click();
    expect(close).toHaveBeenCalledWith(false);
  });

  it('says a tax switched off stays on the drafts carrying it and is charged when they are issued', () => {
    const host = render({
      change: 'tax_retired',
      uses: [{ kind: 'invoice.draft', count: 1 }],
      lacking: [],
      unread: false,
    });

    expect(text(host, 'change-reach-title')).toBe('Désactiver une taxe encore portée');
    expect(text(host, 'change-reach-uses')).toBe('1 brouillon de facture');
    expect(host.textContent).toContain('elle sera facturée à leur émission');
    expect(text(host, 'change-reach-kind')).toContain('se réactive depuis sa fiche');
  });

  // Its copies go through the checks of an expense typed anew, which refuse a tax switched off: nothing is drafted.
  it.each([
    ['fr', 'elle passe en pause', 'elle sera facturée'],
    ['en', 'it is paused', 'it will be charged'],
    ['ar', 'يُوقَف مؤقتًا', 'سيُحتسب'],
  ])(
    'says a recurring expense stops when its tax is switched off, and never that it is charged (%s)',
    (lang, stops, charged) => {
      const host = render(
        {
          change: 'tax_retired',
          uses: [{ kind: 'recurring_expense.model', count: 1 }],
          lacking: [],
          unread: false,
        },
        lang,
      );

      expect(text(host, 'change-reach-own-recurring_expense.model')).toContain(stops);
      expect(host.textContent).not.toContain(charged);
    },
  );

  it.each([
    ['fr', 'elle passe en pause', 'établis avec ses nouvelles valeurs'],
    ['en', 'it is paused', 'drawn up with its new values'],
    ['ar', 'يُوقَف مؤقتًا', 'ستُعدّ بقيمه الجديدة'],
  ])(
    'says apart what a new value does to drafts and to a recurring expense copying a printed amount (%s)',
    (lang, stops, drawn) => {
      const host = render(
        {
          change: 'tax',
          uses: [
            { kind: 'invoice.draft', count: 2 },
            { kind: 'recurring_expense.model', count: 1 },
          ],
          lacking: [],
          unread: false,
        },
        lang,
      );

      expect(host.textContent).toContain(drawn);
      expect(text(host, 'change-reach-own-recurring_expense.model')).toContain(stops);
    },
  );

  it('says a reach it could not count and still lets the person save', () => {
    const host = render({ change: 'customer_regime', uses: [], lacking: [], unread: true });

    expect(text(host, 'change-reach-unread')).toContain('n’a pas pu être compté');
    (host.querySelector('[data-testid="change-reach-save"]') as HTMLButtonElement).click();
    expect(close).toHaveBeenCalledWith(true);
  });
});
