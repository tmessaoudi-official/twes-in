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
import changeReachFr from '../../../public/i18n/change-reach/fr.json';
import {
  ChangeReachDialog,
  type ChangeReachData,
} from '../shared/change-reach/change-reach-dialog';
import { PluralCompiler } from '../shared/i18n/plural-compiler';

// FC#32's dialog in the shipped French: each kind counted in its plural form, and what follows for each list. It reads a
// texts file, which shared/ may not, so it lives beside the taxes, the first change that opens it.
class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      ...changeReachFr,
      actions: { kind: { corrigeable: 'Corrigeable' } },
    });
  }
}

describe('ChangeReachDialog', () => {
  const close = vi.fn();

  function render(data: ChangeReachData): HTMLElement {
    close.mockReset();
    TestBed.configureTestingModule({
      imports: [ChangeReachDialog],
      providers: [
        provideTranslateService({
          lang: 'fr',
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

  it('says a reach it could not count and still lets the person save', () => {
    const host = render({ change: 'customer_regime', uses: [], lacking: [], unread: true });

    expect(text(host, 'change-reach-unread')).toContain('n’a pas pu être compté');
    (host.querySelector('[data-testid="change-reach-save"]') as HTMLButtonElement).click();
    expect(close).toHaveBeenCalledWith(true);
  });
});
