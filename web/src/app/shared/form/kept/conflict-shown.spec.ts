// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { Session } from '../../session/session';
import { BrowserStorageSettings } from '../../settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../../settings/settings-facade';
import { DescriptorForm, type PickSource } from '../descriptor-form';
import { buildFormGroup } from '../form-builder';
import type { FieldConflict } from '../form-merge';
import type { FormDescriptor } from '../form-types';

const order: FormDescriptor = {
  id: 'order',
  sections: [
    {
      id: 'order',
      title: 'o.order',
      fields: [
        { id: 'dueOn', label: 'o.due', kind: 'date' },
        { id: 'vendorId', label: 'o.vendor', kind: 'pick' },
        { id: 'parts', label: 'o.parts', kind: 'picks' },
        { id: 'custom', label: 'documents', ownWords: true, kind: 'text' },
        {
          id: 'family',
          label: 'o.family',
          kind: 'select',
          options: [
            { value: 'a', label: 'o.a' },
            { value: 'own', label: 'documents', ownWords: true },
          ],
        },
      ],
    },
  ],
};

const nothing = (): Promise<readonly never[]> => Promise.resolve([]);

@Component({
  imports: [DescriptorForm],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-descriptor-form
      [descriptor]="descriptor"
      [form]="form"
      [pickers]="pickers()"
      [conflicts]="conflicts()"
      testId="order"
    />
  `,
})
class Host {
  readonly descriptor = order;
  readonly form = buildFormGroup(order, { vendorId: 'v1', parts: ['p1'], family: 'own' });
  readonly conflicts = signal<FieldConflict[]>([]);
  readonly pickers = signal<Record<string, PickSource>>({
    vendorId: {
      search: nothing,
      value: { id: 'v1', code: 'FRN-1', name: 'Sotumag' },
      saved: { id: 'v2', code: '', name: 'Export SA' },
    },
    parts: { search: nothing, value: null, values: [{ id: 'p1', code: 'P-1', name: 'Vis' }] },
  });
}

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      o: { order: 'Order', due: 'Due', vendor: 'Vendor', parts: 'Parts', family: 'Family', a: 'A' },
      // A branch of the texts, as the application's own « documents » is.
      documents: { title: 'Documents' },
      live: {
        theirs: 'Their version: {{value}}',
        keep_theirs: 'Take theirs',
        keep_mine: 'Keep mine',
        another_record: 'another record',
      },
      form: { optional: 'optional' },
    });
  }
}

describe('a conflict, in the words a person reads', () => {
  let fixture: ComponentFixture<Host>;

  const root = (): HTMLElement => fixture.nativeElement as HTMLElement;

  async function theirs(field: string, value: FieldConflict['theirs']): Promise<string> {
    fixture.componentInstance.conflicts.set([{ field, mine: '', theirs: value }]);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    return (
      root().querySelector(`[data-testid="field-conflict-${field}"]`)?.textContent ?? ''
    ).replace(/[\u2066-\u2069]/g, '');
  }

  beforeEach(async () => {
    TestBed.configureTestingModule({
      imports: [Host],
      providers: [
        provideTranslateService({
          lang: 'en',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        provideRouter([]),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: Session, useValue: { me: () => null } },
      ],
    });
    fixture = TestBed.createComponent(Host);
    fixture.detectChanges();
    await fixture.whenStable();
  });

  it('writes a day as the screen writes days, never as it is stored', async () => {
    const said = await theirs('dueOn', '2026-09-05');
    expect(said).toContain('Their version: ');
    expect(said).not.toContain('2026-09-05');
    expect(said).toContain('2026');
  });

  it('names the record a pick was moved to, and never its identifier', async () => {
    expect(await theirs('vendorId', 'v2')).toContain('Their version: Export SA');
    expect(await theirs('vendorId', 'v1')).toContain('Their version: FRN-1 · Sotumag');
    expect(await theirs('vendorId', 'v9')).toContain('Their version: another record');
  });

  it('names each record of a field that holds several', async () => {
    expect(await theirs('parts', ['p1', 'p9'])).toContain(
      'Their version: P-1 · Vis, another record',
    );
  });

  it('says a company’s own field and choice as it named them, where a name is also a branch of the texts', async () => {
    expect(await theirs('family', 'own')).toContain('Their version: documents');
    expect(root().textContent).not.toContain('[object');
    expect(
      Array.from(root().querySelectorAll('label'), (label) => label.textContent.trim()),
    ).toContainEqual(expect.stringMatching(/^documents/));
  });
});
