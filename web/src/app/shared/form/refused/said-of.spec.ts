// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { type ComponentFixture, TestBed } from '@angular/core/testing';
import { MatCheckbox } from '@angular/material/checkbox';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { SaidOf } from './said-of';

@Component({
  imports: [MatCheckbox, MatFormFieldModule, MatInputModule, SaidOf],
  template: `
    <mat-form-field>
      <input #price matInput data-testid="price" />
      <mat-hint id="price-hint">in dinars</mat-hint>
    </mat-form-field>
    <mat-checkbox #back data-testid="back" />
    <span [appHintOf]="back" data-testid="back-hint">what coming back means</span>
    <fieldset #row data-testid="row" aria-describedby="row-expected">
      <p id="row-expected">two expected</p>
    </fieldset>
    @if (refused()) {
      <span id="price-said" [appRefusalOf]="price" data-testid="price-said">too long</span>
      <span [appRefusalOf]="back" data-testid="back-said">nothing to give back</span>
      <span [appRefusalOf]="row" data-testid="row-said">too many</span>
    }
  `,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
class Page {
  readonly refused = signal(false);
}

describe('a sentence said of a control', () => {
  let fixture: ComponentFixture<Page>;
  const q = (id: string): HTMLElement =>
    (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>(`[data-testid="${id}"]`)!;
  const described = (control: HTMLElement): string[] =>
    (control.getAttribute('aria-describedby') ?? '')
      .split(' ')
      .filter((id) => id !== '')
      .map((id) => document.getElementById(id)?.textContent?.trim() ?? `no element ${id}`);
  const box = (): HTMLInputElement => q('back').querySelector('input')!;

  beforeEach(async () => {
    fixture = TestBed.createComponent(Page);
    document.body.appendChild(fixture.nativeElement as HTMLElement);
    await fixture.whenStable();
  });
  afterEach(() => (fixture.nativeElement as HTMLElement).remove());

  it('is read with its control while it stands, beside what already described it', async () => {
    expect(described(q('price'))).toEqual(['in dinars']);
    expect(described(box())).toEqual(['what coming back means']);
    expect(described(q('row'))).toEqual(['two expected']);

    fixture.componentInstance.refused.set(true);
    await fixture.whenStable();
    expect(described(q('price')).sort()).toEqual(['in dinars', 'too long']);
    expect(described(box())).toEqual(['what coming back means', 'nothing to give back']);
    expect(described(q('row'))).toEqual(['two expected', 'too many']);
    expect(q('price-said').id).toBe('price-said');

    fixture.componentInstance.refused.set(false);
    await fixture.whenStable();
    expect(described(q('price'))).toEqual(['in dinars']);
    expect(described(box())).toEqual(['what coming back means']);
    expect(described(q('row'))).toEqual(['two expected']);
  });

  it('marks a checkbox wrong for a refusal, never for a hint', async () => {
    expect(box().hasAttribute('aria-invalid')).toBe(false);
    fixture.componentInstance.refused.set(true);
    await fixture.whenStable();
    expect(box().getAttribute('aria-invalid')).toBe('true');
    fixture.componentInstance.refused.set(false);
    await fixture.whenStable();
    expect(box().hasAttribute('aria-invalid')).toBe(false);
  });
});
