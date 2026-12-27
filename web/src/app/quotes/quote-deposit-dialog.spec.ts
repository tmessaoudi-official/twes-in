// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { provideTranslateService } from '@ngx-translate/core';
import { FormatFacade } from '../shared/i18n/format-facade';
import { QuoteDepositDialog } from './quote-deposit-dialog';

describe('QuoteDepositDialog', () => {
  it('puts the cursor on the share the API refused, not on the button pressed', async () => {
    const draw = vi.fn().mockResolvedValue({
      refused: [{ field: 'percentage', reason: 'above_left', params: {} }],
    });
    TestBed.configureTestingModule({
      imports: [QuoteDepositDialog],
      providers: [
        provideTranslateService({ lang: 'fr', fallbackLang: 'fr' }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close: vi.fn() } },
        {
          provide: FormatFacade,
          useValue: { decimal: (value: string) => value, amount: (value: string) => value },
        },
        {
          provide: MAT_DIALOG_DATA,
          useValue: { subject: ['DEV-2026-00001'], total: '595.000', scale: 3, draw },
        },
      ],
    });
    const fixture = TestBed.createComponent(QuoteDepositDialog);
    await fixture.whenStable();
    const q = (id: string) =>
      (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>(`[data-testid="${id}"]`);
    const value = q('quote-deposit-value') as HTMLInputElement;
    value.value = '30';
    value.dispatchEvent(new Event('input'));
    await fixture.whenStable();
    const confirm = q('quote-deposit-confirm')!;
    confirm.focus();
    confirm.click();

    await vi.waitFor(() => expect(q('quote-deposit-value-error')).not.toBeNull());
    await vi.waitFor(() => expect(document.activeElement).toBe(value));
  });
});
