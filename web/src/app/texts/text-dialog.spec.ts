// SPDX-License-Identifier: AGPL-3.0-or-later

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { TextDialog, type TextDialogData } from './text-dialog';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      form: { errors: { max_length: 'Au plus {{max}} caractères.' } },
      feedback: { unknown_refusal: 'Refusé (code : {{code}}).' },
      texts: {
        dialog: { marks: 'Gardez : {{marks}}', forms: 'Deux formes séparées par « | ».' },
        refusals: {
          empty: 'Écrivez un texte.',
          placeholders: 'Gardez les repères.',
          forms: 'Gardez deux formes.',
        },
      },
    });
  }
}

describe('TextDialog', () => {
  let fixture: ComponentFixture<TextDialog>;
  const close = vi.fn();
  const save = vi.fn();
  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function open(data: Partial<TextDialogData> = {}): Promise<void> {
    close.mockReset();
    save.mockReset();
    TestBed.configureTestingModule({
      imports: [TextDialog],
      providers: [
        provideTranslateService({
          lang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close } },
        {
          provide: MAT_DIALOG_DATA,
          useValue: {
            language: 'fr',
            original: 'Facture %number%',
            installation: 'Facture de vente %number%',
            value: 'Facture de vente %number%',
            marks: ['%number%'],
            counted: false,
            save,
            ...data,
          } satisfies TextDialogData,
        },
      ],
    });
    fixture = TestBed.createComponent(TextDialog);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  function type(value: string): void {
    const field = q('text-dialog-value') as HTMLTextAreaElement;
    field.value = value;
    field.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  }

  async function press(testId: string): Promise<void> {
    q(testId)?.click();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  it('shows the original beside the field, the installation’s wording and the marks to keep', async () => {
    await open();

    expect(q('text-dialog-original')?.textContent?.trim()).toBe('Facture %number%');
    expect(q('text-dialog-installation')?.textContent?.trim()).toBe('Facture de vente %number%');
    expect((q('text-dialog-value') as HTMLTextAreaElement).value).toBe('Facture de vente %number%');
    expect(q('text-dialog-marks')?.textContent?.trim()).toBe('Gardez : %number%');
  });

  it('answers with what was kept', async () => {
    await open({ installation: null });
    expect(q('text-dialog-installation')).toBeNull();
    save.mockResolvedValue({ kept: true, answer: { value: 'Note %number%', version: 2 } });
    type('Note %number%');

    await press('text-dialog-save');

    expect(save).toHaveBeenCalledWith('Note %number%');
    expect(close).toHaveBeenCalledWith({ value: 'Note %number%', version: 2 });
  });

  it('says a wording past what the API keeps under the field with its count, and sends nothing', async () => {
    await open();
    type('a'.repeat(2001));

    await press('text-dialog-save');

    expect(save).not.toHaveBeenCalled();
    expect(q('text-dialog-refusal')?.textContent?.replace(/\s+/g, ' ').trim()).toBe(
      'Au plus 2000 caractères. 2001 / 2000',
    );
    expect((q('text-dialog-value') as HTMLTextAreaElement).value).toHaveLength(2001);
  });

  it('says a refusal under the field and keeps what was typed, until it is typed again', async () => {
    await open();
    save.mockResolvedValue({ kept: false, refusal: 'placeholders' });
    type('Facture');

    await press('text-dialog-save');

    expect(close).not.toHaveBeenCalled();
    expect(q('text-dialog-refusal')?.textContent?.trim()).toBe('Gardez les repères.');
    expect(document.activeElement).toBe(q('text-dialog-value'));
    expect((q('text-dialog-value') as HTMLTextAreaElement).value).toBe('Facture');
    type('Facture %number%');
    expect(q('text-dialog-refusal')).toBeNull();
  });

  it('says an answer it has no words for by its code under the field', async () => {
    await open();
    save.mockResolvedValue({ kept: false, refusal: { unknown: 'brand_new' } });
    type('Facture');

    await press('text-dialog-save');

    expect(q('text-dialog-refusal')?.textContent?.trim()).toBe('Refusé (code : brand_new).');
  });

  it('says beside a text its code counts with how its forms are written', async () => {
    await open({
      original: 'Valable %hours% heure.|Valable %hours% heures.',
      marks: ['%hours%'],
      counted: true,
    });
    expect(q('text-dialog-forms')?.textContent?.trim()).toBe('Deux formes séparées par « | ».');
  });

  // Arabic's original has one form, yet its count is handed all the same: a « | » typed there splits it.
  it('says it beside a counted text whose original has one form', async () => {
    await open({
      language: 'ar',
      original: 'الأجل بالأيام: %days%',
      marks: ['%days%'],
      counted: true,
    });
    expect(q('text-dialog-forms')).not.toBeNull();
  });

  // A « | » in a text no count reaches is written as typed.
  it('says nothing of forms beside a text no count reaches', async () => {
    await open({ original: 'Facture|avoir %number%', counted: false });
    expect(q('text-dialog-forms')).toBeNull();
  });

  it('says a refusal of forms no count chooses from under the field', async () => {
    await open({
      original: 'Valable %hours% heure.|Valable %hours% heures.',
      marks: ['%hours%'],
      counted: true,
    });
    save.mockResolvedValue({ kept: false, refusal: 'forms' });
    type('{0} Valable %hours% heure.|{1} Valable %hours% heures.');

    await press('text-dialog-save');

    expect(close).not.toHaveBeenCalled();
    expect(q('text-dialog-refusal')?.textContent?.trim()).toBe('Gardez deux formes.');
  });

  it('refuses a text of spaces alone without asking the API', async () => {
    await open();
    type('   ');

    await press('text-dialog-save');

    expect(save).not.toHaveBeenCalled();
    expect(q('text-dialog-refusal')?.textContent?.trim()).toBe('Écrivez un texte.');
    expect(document.activeElement).toBe(q('text-dialog-value'));
  });

  it('stays open and says nothing more of a refusal already said elsewhere', async () => {
    await open();
    save.mockResolvedValue({ kept: false, refusal: null });

    await press('text-dialog-save');

    expect(close).not.toHaveBeenCalled();
    expect(q('text-dialog-refusal')).toBeNull();
  });
});
