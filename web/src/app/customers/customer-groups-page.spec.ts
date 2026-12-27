// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { RecordDeletes } from '../shared/records/record-deletes';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { CustomerGroupsPage } from './customer-groups-page';
import { CustomersFacade } from './customers-facade';
import { PartySettings } from './party-settings-facade';
import type { SettingRow } from '../shared/settings/settings-types';
import type { CustomerGroupRow, CustomersError } from './customers-types';
import { Feedback } from '../shared/feedback/feedback';
import { provideQuietFeedback, type RecordedFeedback } from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import type { FieldRefusal } from '../shared/form/field-refusals';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      customers: {
        groups: {
          errors: { invalid: 'Le groupe a été refusé. Vérifiez son nom.' },
        },
      },
      import: {
        rejections: {
          invalid_text: 'Texte refusé : {{max}} caractères au plus.',
          name_taken: 'Ce nom est déjà pris ici.',
        },
      },
    });
  }
}

const wholesalers: CustomerGroupRow = {
  id: 'g1',
  name: 'Grossistes',
  description: 'Remise 5 %',
  customerCount: 3,
  version: 1,
};

const terms: SettingRow = {
  key: 'document.payment_terms_days',
  chain: 'parties',
  type: 'int',
  labelKey: 'settings.document.payment_terms_days',
  module: 'core',
  defaultValue: 30,
  value: 45,
  source: 'customer_group',
  levels: [{ level: 'customer_group', value: 45 }],
  overridableLevels: ['company', 'customer_group', 'customer', 'document'],
  versions: { customer_group: 1 },
  writableLevels: ['customer'],
  choices: [],
  min: 0,
  max: 365,
  maxLength: null,
  pattern: null,
};

describe('CustomerGroupsPage', () => {
  const error = signal<CustomersError | null>(null);
  const readFailed = signal(false);
  const groups = signal<readonly CustomerGroupRow[]>([wholesalers]);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const deletes = { remove: vi.fn() };
  const facade = {
    groups: groups.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    loadGroups: vi.fn(),
    createGroup: vi.fn(),
    reviseGroup: vi.fn(),
    clearError: vi.fn(),
  };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: vi.fn(),
  };
  const partyRows = signal<readonly SettingRow[]>([]);
  const partySettings = {
    rows: partyRows.asReadonly(),
    busy: signal(false).asReadonly(),
    error: signal(null).asReadonly(),
    readFailed: signal(false).asReadonly(),
    refusals: signal([]).asReadonly(),
    load: vi.fn(),
    refresh: vi.fn(async () => undefined),
    save: vi.fn(),
    reset: vi.fn(),
    clearError: vi.fn(),
  };
  let fixture: ComponentFixture<CustomerGroupsPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  // A menu opens in the CDK overlay, which hangs off the body rather than the component.
  const inMenu = (testId: string): HTMLElement | null =>
    document.body.querySelector(
      `.cdk-overlay-container [data-testid="${testId}"]`,
    ) as HTMLElement | null;

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  function type(testId: string, value: string): void {
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  beforeEach(async () => {
    error.set(null);
    readFailed.set(false);
    refusals.set([]);
    groups.set([wholesalers]);
    error.set(null);
    facade.loadGroups.mockReset().mockResolvedValue(undefined);
    facade.clearError.mockReset().mockImplementation(() => error.set(null));
    facade.createGroup.mockReset().mockResolvedValue(true);
    facade.reviseGroup.mockReset().mockResolvedValue(true);
    deletes.remove.mockReset().mockResolvedValue(true);
    auth.hasPermission.mockReset().mockReturnValue(true);
    partyRows.set([]);
    partySettings.load.mockReset().mockResolvedValue(undefined);
    TestBed.configureTestingModule({
      imports: [CustomerGroupsPage],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: CustomersFacade, useValue: facade },
        { provide: PartySettings, useValue: partySettings },
        { provide: AuthFacade, useValue: auth },
        { provide: RecordDeletes, useValue: deletes },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(CustomerGroupsPage);
    await settle();
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  it('lists the groups with how many customers each holds', () => {
    expect(facade.loadGroups).toHaveBeenCalledWith('c1');
    expect(q('customer-group-Grossistes')?.textContent).toContain('3');
  });

  it('leads back to the customers through the tabs of the customers screens', () => {
    expect(q('customers-tab')?.getAttribute('href')).toBe('/customers');
    expect(q('customer-groups-link')?.closest('nav')).not.toBeNull();
  });

  it('adds a group', async () => {
    q('customer-group-add')!.click();
    await settle();
    type('field-name', 'Export');
    fixture.detectChanges();
    q('customer-group-save')!.click();
    await settle();

    expect(facade.createGroup).toHaveBeenCalledWith('c1', { name: 'Export', description: null });
  });

  it('counts what is typed in the open editor, holds the page while it is unsaved, and closes without asking', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    q('row-action-edit-g1')!.click();
    await settle();
    expect(q('customer-group-bar')).not.toBeNull();
    expect((q('customer-group-save') as HTMLButtonElement).disabled).toBe(true);
    expect(unsaved.count()).toBe(0);

    type('field-name', 'Grossistes TN');
    await settle();

    expect(q('customer-group-changes')?.dataset['count']).toBe('1');
    expect(unsaved.count()).toBe(1);
    const leaving = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(leaving);
    expect(leaving.defaultPrevented).toBe(true);

    q('customer-group-cancel')!.click();
    await settle();
    expect(q('customer-group-form')).toBeNull();
    expect(unsaved.count()).toBe(0);
    expect(facade.reviseGroup).not.toHaveBeenCalled();
  });

  it('says a refusal of a save under its field', async () => {
    q('row-action-edit-g1')!.click();
    await settle();
    facade.reviseGroup.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'description', reason: 'invalid_text', params: { max: 500 } }]);
      return false;
    });
    type('field-name', 'Grossistes TN');
    fixture.detectChanges();
    q('customer-group-save')!.click();
    await settle();

    expect(facade.reviseGroup).toHaveBeenCalled();
    expect(q('field-error-description')?.textContent).toContain(
      'Texte refusé : 500 caractères au plus.',
    );
  });

  // A save from there would be refused, the row being no more.
  it('closes the editor of a group deleted from its own row', async () => {
    q('row-action-edit-g1')!.click();
    await settle();
    deletes.remove.mockResolvedValueOnce(false);
    q('row-more-g1')!.click();
    await settle();
    inMenu('row-menu-delete-g1')!.click();
    await settle();
    // Refused, the row is still there to be edited.
    expect(q('customer-group-form')).not.toBeNull();

    q('row-more-g1')!.click();
    await settle();
    inMenu('row-menu-delete-g1')!.click();
    await settle();
    expect(q('customer-group-form')).toBeNull();
  });

  it('renames a group and deletes one by its identifier', async () => {
    q('row-action-edit-g1')!.click();
    await settle();
    expect(partySettings.load).toHaveBeenCalledWith('c1', { customerGroupId: 'g1' });
    type('field-name', 'Grossistes TN');
    fixture.detectChanges();
    q('customer-group-save')!.click();
    await settle();
    expect(facade.reviseGroup).toHaveBeenCalledWith(
      'c1',
      'g1',
      {
        name: 'Grossistes TN',
        description: 'Remise 5 %',
      },
      1,
    );

    // Deleting is destructive, so it sits behind "⋮" rather than under the pointer.
    q('row-more-g1')!.click();
    await settle();
    inMenu('row-menu-delete-g1')!.click();
    await settle();
    // Annulable: it asks nothing, the shared delete says it with « Annuler », naming the row.
    expect(document.querySelector('[data-testid="confirm-message"]')).toBeNull();
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'customer_group', [
      { id: 'g1', label: 'Grossistes' },
    ]);
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    q('row-action-edit-g1')!.click();
    await settle();
    facade.reviseGroup.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    facade.loadGroups.mockImplementationOnce(async () =>
      groups.set([{ ...wholesalers, description: 'Remise 8 %', version: 2 }]),
    );

    type('field-name', 'Grossistes TN');
    fixture.detectChanges();
    q('customer-group-save')!.click();
    await settle();
    await vi.waitFor(() =>
      expect((q('field-description') as HTMLTextAreaElement).value).toBe('Remise 8 %'),
    );

    expect((q('field-name') as HTMLInputElement).value).toBe('Grossistes TN');
    expect(q('customer-groups-error')).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'failure',
      key: 'live.saved_since',
      params: undefined,
    });

    fixture.detectChanges();

    q('customer-group-save')!.click();
    await settle();
    expect(facade.reviseGroup).toHaveBeenLastCalledWith(
      'c1',
      'g1',
      { name: 'Grossistes TN', description: 'Remise 8 %' },
      2,
    );
  });

  it('takes into the open form what another person saved on the same group', async () => {
    q('row-action-edit-g1')!.click();
    await settle();
    facade.loadGroups.mockImplementationOnce(async () =>
      groups.set([{ ...wholesalers, name: 'Revendeurs', version: 2 }]),
    );

    await announceSaved('customer_group', 'g1');
    await settle();

    expect((q('field-name') as HTMLInputElement).value).toBe('Revendeurs');
  });

  it('says a name already taken under the name', async () => {
    q('row-action-edit-g1')!.click();
    await settle();
    facade.reviseGroup.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'name', reason: 'name_taken', params: {} }]);
      return false;
    });
    type('field-name', 'Revendeurs');
    fixture.detectChanges();
    q('customer-group-save')!.click();
    await settle();

    expect(q('field-error-name')?.textContent).toContain('Ce nom est déjà pris ici.');
    refusals.set([]);
  });

  it('says a refused save on an empty list as a refusal, never as a list it could not read', async () => {
    groups.set([]);
    error.set('invalid');
    await settle();

    expect(q('customer-groups-error')?.textContent).toContain('Vérifiez son nom');
    expect(q('list-failed')).toBeNull();
    expect(q('list-retry')).toBeNull();
  });

  it('offers to read the groups again when they could not be read', async () => {
    groups.set([]);
    error.set('network');
    readFailed.set(true);
    await settle();

    expect(q('list-failed')).not.toBeNull();
    q('list-retry')!.click();
    await settle();
    expect(facade.loadGroups).toHaveBeenCalledTimes(2);
  });

  it('offers a writer who may not remove customers the edit of a group but not its delete', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'customer.remove');
    fixture = TestBed.createComponent(CustomerGroupsPage);
    await settle();

    expect(q('customer-group-add')).not.toBeNull();
    expect(q('row-action-edit-g1')).not.toBeNull();
    // The delete was the menu's one entry, so no "⋮" is drawn.
    expect(q('row-more-g1')).toBeNull();
  });

  it('offers no delete to whoever may remove customers but not change them, since only a writer takes one back', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'customer.write');
    fixture = TestBed.createComponent(CustomerGroupsPage);
    await settle();

    expect(q('customer-groups-table')).not.toBeNull();
    expect(q('row-more-g1')).toBeNull();
  });

  it('offers no change to a reader', async () => {
    auth.hasPermission.mockReturnValue(false);
    fixture = TestBed.createComponent(CustomerGroupsPage);
    await settle();

    expect(q('customer-group-add')).toBeNull();
    expect(q('row-more-g1')).toBeNull();
  });

  describe('the defaults typed beside the group', () => {
    const terms10 = 'field-document__payment_terms_days';

    beforeEach(async () => {
      partyRows.set([terms]);
      groups.set([wholesalers, { ...wholesalers, id: 'g2', name: 'Export' }]);
      await settle();
      q('row-action-edit-g1')!.click();
      await settle();
      await settle();
      type(terms10, '10');
      await settle();
    });

    it('keep the editor open once the group is saved', async () => {
      type('field-name', 'Grossistes TN');
      await settle();
      q('customer-group-save')!.click();
      await settle();

      expect(facade.reviseGroup).toHaveBeenCalled();
      expect((q(terms10) as HTMLInputElement).value).toBe('10');
      expect(TestBed.inject(UnsavedChanges).count()).toBeGreaterThan(0);
    });

    it('are asked about before the editor closes or another group takes it', async () => {
      const asked = vi
        .spyOn(TestBed.inject(UnsavedChanges), 'confirmLeave')
        .mockReturnValue(of(false));
      q('customer-group-cancel')!.click();
      await settle();
      expect(asked).toHaveBeenLastCalledWith(1);
      expect((q(terms10) as HTMLInputElement).value).toBe('10');

      q('row-action-edit-g2')!.click();
      await settle();
      expect(asked).toHaveBeenCalledTimes(2);
      expect((q('field-name') as HTMLInputElement).value).toBe('Grossistes');

      asked.mockReturnValue(of(true));
      q('row-action-edit-g2')!.click();
      await settle();
      expect((q('field-name') as HTMLInputElement).value).toBe('Export');
    });
  });
});
