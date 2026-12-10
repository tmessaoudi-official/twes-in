// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MatMenuModule } from '@angular/material/menu';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { buildFormGroup } from './form-builder';
import { DescriptorForm } from './descriptor-form';
import { LastPress } from '../a11y/last-press';
import type { FormDescriptor } from './form-types';

const unit: FormDescriptor = {
  id: 'unit',
  sections: [
    {
      id: 'main',
      title: 'u.main',
      fields: [
        { id: 'name', label: 'u.name', kind: 'text' },
        { id: 'symbol', label: 'u.symbol', kind: 'text' },
      ],
    },
  ],
};

/**
 * A list with its editor: « Ajouter » and a row's « Modifier » open it, as a person's press does; `opensAs` stands
 * for what the page had focused when the editor appeared (nothing, the page's heading after a navigation, a tab).
 */
@Component({
  imports: [DescriptorForm, MatMenuModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h1 data-testid="heading">Units</h1>
    <div role="tab" tabindex="0" data-testid="tab">Units</div>
    <a
      href="#units"
      role="tab"
      data-testid="tab-link"
      (click)="$event.preventDefault(); open.set(true)"
      >Units</a
    >
    <button type="button" data-testid="add" (click)="open.set(true)">Add</button>
    <button type="button" data-testid="other">Other</button>
    <button type="button" data-testid="save" data-saves (click)="open.set(true)">Save</button>
    @if (!open()) {
      <button type="button" data-testid="add-hidden" (click)="open.set(true)">Add</button>
    }
    <button type="button" data-testid="row-menu" [matMenuTriggerFor]="rowMenu">More</button>
    <mat-menu #rowMenu="matMenu">
      <button type="button" mat-menu-item data-testid="edit" (click)="open.set(true)">Edit</button>
    </mat-menu>
    @if (open()) {
      <app-descriptor-form
        [descriptor]="descriptor"
        [form]="form"
        [readOnly]="readOnly()"
        [focusOnOpen]="focusOnOpen()"
      />
    }
  `,
})
class Host {
  readonly descriptor = unit;
  readonly form = buildFormGroup(unit);
  readonly open = signal(false);
  readonly readOnly = signal(false);
  readonly focusOnOpen = signal(true);
}

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({ u: { main: 'Unit', name: 'Name', symbol: 'Symbol' } });
  }
}

function focused(): string | null {
  return (
    document.activeElement?.getAttribute('data-testid') ?? document.activeElement?.tagName ?? null
  );
}

async function page() {
  const fixture = TestBed.createComponent(Host);
  await fixture.whenStable();
  const root = fixture.nativeElement as HTMLElement;
  document.body.appendChild(root);
  return {
    fixture,
    root,
    at: (id: string) => root.querySelector<HTMLElement>(`[data-testid="${id}"]`),
  };
}

describe('DescriptorForm, the cursor when a person opens it', () => {
  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [Host],
      providers: [
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        provideTranslateService({ fallbackLang: 'en', lang: 'en' }),
        provideTranslateLoader(StaticLoader),
      ],
    });
    // The application starts it with itself, so it hears the first press.
    TestBed.inject(LastPress);
  });

  afterEach(() => {
    document.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  it('puts it in the first field when « Ajouter » opened the editor', async () => {
    const { fixture, at } = await page();
    // Focused before the press, as a keyboard or a click leaves it (a focus set after the click proves nothing).
    at('add')?.focus();
    at('add')?.click();
    await fixture.whenStable();

    expect(focused()).toBe('field-name');
  });

  it('puts it in the first field when « Ajouter » left the screen as the editor opened, as on every list', async () => {
    const { fixture, at } = await page();
    at('add-hidden')?.focus();
    at('add-hidden')?.click();
    await fixture.whenStable();

    expect(focused()).toBe('field-name');
  });

  it('puts it in the first field when the editor opens a while after the press, its record read first', async () => {
    const { fixture, at } = await page();
    at('other')?.focus();
    at('other')?.click();
    await fixture.whenStable();
    fixture.componentInstance.open.set(true);
    await fixture.whenStable();

    expect(focused()).toBe('field-name');
  });

  it('leaves it on a save whose press drew the form again, as a new record saved at its own address', async () => {
    // A save opens nothing: landing in the first field, a customer's picker, opened its list over the save's own bar.
    const { fixture, at } = await page();
    at('save')?.focus();
    at('save')?.click();
    await fixture.whenStable();

    expect(focused()).toBe('save');
  });

  it('leaves it where it is when a key was pressed between the press and the opening', async () => {
    const { fixture, at } = await page();
    at('other')?.focus();
    at('other')?.click();
    at('other')?.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', bubbles: true }));
    fixture.componentInstance.open.set(true);
    await fixture.whenStable();

    expect(focused()).toBe('other');
  });

  it('leaves it on a button the cursor only rests on, nothing pressed (another tab opened the row)', async () => {
    const { fixture, at } = await page();
    at('add')?.focus();
    fixture.componentInstance.open.set(true);
    await fixture.whenStable();

    expect(focused()).toBe('add');
  });

  it('puts it in the first field when a row menu’s « Modifier » opened it, after the menu gave the focus back', async () => {
    const { fixture, at } = await page();
    at('row-menu')?.focus();
    at('row-menu')?.click();
    await fixture.whenStable();
    document.querySelector<HTMLElement>('[data-testid="edit"]')?.click();
    await fixture.whenStable();

    expect(focused()).toBe('field-name');
  });

  it('leaves it on a tab whose press showed the form, as a page’s tab strip does', async () => {
    const { fixture, at } = await page();
    at('tab-link')?.focus();
    at('tab-link')?.click();
    await fixture.whenStable();

    expect(focused()).toBe('tab-link');
  });

  it.each([
    ['nothing is focused (the page as the browser opened it)', null],
    ['the page’s heading is (focus moved there by a navigation)', 'heading'],
    ['a tab is', 'tab'],
  ])('leaves it where it is when %s', async (_case, before) => {
    const { fixture, at } = await page();
    const heading = at('heading');
    if (before === 'heading') heading?.setAttribute('tabindex', '-1');
    if (before !== null) at(before)?.focus();
    fixture.componentInstance.open.set(true);
    await fixture.whenStable();

    expect(focused()).toBe(before ?? 'BODY');
  });

  it.each([
    ['the form is only read', 'readOnly'],
    ['the screen asked it not to', 'focusOnOpen'],
  ] as const)('leaves it on the button when %s', async (_case, input) => {
    const { fixture, at } = await page();
    if (input === 'readOnly') fixture.componentInstance.readOnly.set(true);
    else fixture.componentInstance.focusOnOpen.set(false);
    at('add')?.focus();
    at('add')?.click();
    await fixture.whenStable();

    expect(focused()).toBe('add');
  });
});
