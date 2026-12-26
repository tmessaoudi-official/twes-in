// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { provideTranslateService } from '@ngx-translate/core';
import { FormatFacade } from '../shared/i18n/format-facade';
import { InvoicePartDialog } from './invoice-part-dialog';

describe('InvoicePartDialog', () => {
  it('puts the cursor on the quantity the API refused, not on the button pressed', async () => {
    const ask = vi.fn().mockResolvedValue({
      refused: [{ field: 'quantities[l2]', reason: 'above_left', params: {} }],
    });
    TestBed.configureTestingModule({
      imports: [InvoicePartDialog],
      providers: [
        provideTranslateService({ lang: 'fr', fallbackLang: 'fr' }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close: vi.fn() } },
        {
          provide: FormatFacade,
          useValue: { decimal: (value: string) => value, quantity: (value: string) => value },
        },
        {
          provide: MAT_DIALOG_DATA,
          useValue: {
            subject: ['BL-2026-00001'],
            lines: [
              { lineId: 'l1', description: 'Perceuse', left: '2.000' },
              { lineId: 'l2', description: 'Foret', left: '5.000' },
            ],
            invoice: ask,
          },
        },
      ],
    });
    const fixture = TestBed.createComponent(InvoicePartDialog);
    await fixture.whenStable();
    const q = (id: string) =>
      (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>(`[data-testid="${id}"]`);
    const confirm = q('invoice-part-confirm')!;
    confirm.focus();
    confirm.click();

    await vi.waitFor(() => expect(q('invoice-part-error-1')).not.toBeNull());
    await vi.waitFor(() => expect(document.activeElement).toBe(q('invoice-part-quantity-1')));
  });
});
