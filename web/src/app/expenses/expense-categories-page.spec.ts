// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { computed, signal } from '@angular/core';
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
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { ExpenseCategoriesPage } from './expense-categories-page';
import { ExpensesFacade } from './expenses-facade';
import type { ExpenseCategoryRow, ExpensesError } from './expenses-types';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { Feedback } from '../shared/feedback/feedback';
import {
  provideQuietFeedback,
  type RecordedFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { RecordDeletes } from '../shared/records/record-deletes';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      expenses: {
        errors: { invalid: 'La modification a été refusée.' },
      },
      import: {
        rejections: {
          under_itself: 'Rien ne se range sous lui-même.',
          name_taken: 'Ce nom est déjà pris ici.',
        },
      },
    });
  }
}

const vehicles: ExpenseCategoryRow = {
  id: 'k1',
  name: 'Véhicules',
  parentId: null,
  isActive: true,
  version: 1,
};
const fuel: ExpenseCategoryRow = {
  id: 'k2',
  name: 'Carburant',
  parentId: 'k1',
  isActive: false,
  version: 1,
};

describe('ExpenseCategoriesPage', () => {
  const error = signal<ExpensesError | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const categories = signal<readonly ExpenseCategoryRow[]>([vehicles, fuel]);
  const facade = {
    categories: categories.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    refusals: refusals.asReadonly(),
    readFailed: computed(() => error() !== null),
    loadCategories: vi.fn(),
    createCategory: vi.fn(),
    reviseCategory: vi.fn(),
    clearError: vi.fn(),
  };
  const deletes = { remove: vi.fn() };
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
    hasPermission: vi.fn(),
    hasModule: () => true,
  };
  let fixture: ComponentFixture<ExpenseCategoriesPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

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

  async function create(): Promise<void> {
    fixture = TestBed.createComponent(ExpenseCategoriesPage);
    await settle();
  }

  beforeEach(() => {
    error.set(null);
    refusals.set([]);
    categories.set([vehicles, fuel]);
    error.set(null);
    facade.loadCategories.mockReset().mockResolvedValue(undefined);
    facade.clearError.mockReset().mockImplementation(() => error.set(null));
    facade.createCategory.mockReset().mockResolvedValue(true);
    facade.reviseCategory.mockReset().mockResolvedValue(true);
    auth.hasPermission.mockReset().mockReturnValue(true);
    deletes.remove.mockReset().mockResolvedValue(true);
    TestBed.configureTestingModule({
      imports: [ExpenseCategoriesPage],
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
        { provide: ExpensesFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: RecordDeletes, useValue: deletes },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  it('lists the categories by their path, each active or not', async () => {
    await create();
    expect(facade.loadCategories).toHaveBeenCalledWith('c1');
    const row = q('expense-category-Carburant')?.textContent ?? '';
    expect(row).toContain('Véhicules › Carburant');
    expect(row).toContain('expenses.categories.statuses.inactive');
    expect(q('expenses-tab')?.getAttribute('href')).toBe('/expenses');
  });

  it('adds an active category at the top, keeping what was typed while the list is read again', async () => {
    await create();
    q('expense-category-add')!.click();
    await settle();
    type('field-name', 'Péages');

    categories.set([
      vehicles,
      fuel,
      { id: 'k3', name: 'Bureau', parentId: null, isActive: true, version: 1 },
    ]);
    await settle();
    fixture.detectChanges();
    q('expense-category-save')!.click();
    await settle();

    expect(facade.createCategory).toHaveBeenCalledWith('c1', {
      name: 'Péages',
      parentId: null,
      isActive: true,
    });
    expect(successToasts()).toContain('expenses.categories.saved');
    expect(q('expense-category-form')).toBeNull();
  });

  it('reactivates a category under its parent by its identifier', async () => {
    await create();
    q('row-action-edit-k2')!.click();
    await settle();
    (q('field-isActive')!.querySelector('input') as HTMLInputElement).click();
    fixture.detectChanges();
    q('expense-category-save')!.click();
    await settle();

    expect(facade.reviseCategory).toHaveBeenCalledWith(
      'c1',
      'k2',
      {
        name: 'Carburant',
        parentId: 'k1',
        isActive: true,
      },
      1,
    );
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    await create();
    q('row-action-edit-k2')!.click();
    await settle();
    facade.reviseCategory.mockImplementationOnce(async () => {
      error.set('record_changed');
      return false;
    });
    facade.loadCategories.mockImplementationOnce(async () =>
      categories.set([vehicles, { ...fuel, name: 'Gazole', version: 2 }]),
    );

    (q('field-isActive')!.querySelector('input') as HTMLInputElement).click();
    fixture.detectChanges();
    q('expense-category-save')!.click();
    await settle();
    await vi.waitFor(() => expect((q('field-name') as HTMLInputElement).value).toBe('Gazole'));

    expect(q('expense-categories-error')).toBeNull();
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toContainEqual({
      kind: 'failure',
      key: 'live.saved_since',
      params: undefined,
    });

    fixture.detectChanges();

    q('expense-category-save')!.click();
    await settle();
    expect(facade.reviseCategory).toHaveBeenLastCalledWith(
      'c1',
      'k2',
      { name: 'Gazole', parentId: 'k1', isActive: true },
      2,
    );
  });

  it('takes into the open form what another person saved on the same category', async () => {
    await create();
    q('row-action-edit-k2')!.click();
    await settle();
    facade.loadCategories.mockImplementationOnce(async () =>
      categories.set([vehicles, { ...fuel, name: 'Gazole', version: 2 }]),
    );

    await announceSaved('expense_category', 'k2');
    await settle();

    expect((q('field-name') as HTMLInputElement).value).toBe('Gazole');
  });

  it('keeps the form open and says a name already taken under the name, and nothing more above', async () => {
    facade.createCategory.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'name', reason: 'name_taken', params: {} }]);
      return false;
    });
    await create();
    q('expense-category-add')!.click();
    await settle();
    type('field-name', 'Carburant');
    fixture.detectChanges();
    q('expense-category-save')!.click();
    await settle();

    expect(q('expense-category-form')).not.toBeNull();
    expect(q('field-error-name')?.textContent).toContain('Ce nom est déjà pris ici.');
    expect(q('expense-categories-error')).toBeNull();
  });

  it('says under its field what a save was refused for, and nothing more above the form', async () => {
    await create();
    q('row-action-edit-k2')!.click();
    await settle();
    facade.reviseCategory.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'parentId', reason: 'under_itself', params: {} }]);
      return false;
    });
    type('field-name', 'Carburant et péages');
    fixture.detectChanges();
    q('expense-category-save')!.click();
    await settle();

    expect(facade.reviseCategory).toHaveBeenCalled();
    expect(q('field-error-parentId')?.textContent).toContain('Rien ne se range sous lui-même.');
    expect(q('expense-categories-error')).toBeNull();
  });

  it('offers no delete to whoever may remove expenses but not change them, since only a writer takes one back', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission !== 'expense.write');
    await create();

    expect(q('expense-categories-table')).not.toBeNull();
    expect(q('row-more-k2')).toBeNull();
  });

  it('offers no change to a reader', async () => {
    auth.hasPermission.mockReturnValue(false);
    await create();
    expect(q('expense-category-add')).toBeNull();
    expect(q('row-action-edit-k2')).toBeNull();
    expect(q('row-more-k2')).toBeNull();
  });

  // A save from there would be refused, the row being no more.
  it('closes the editor of a category deleted from its own row', async () => {
    await create();
    const anywhere = (testId: string) =>
      document.body.querySelector<HTMLElement>(`[data-testid="${testId}"]`);
    q('row-action-edit-k2')!.click();
    await settle();
    deletes.remove.mockResolvedValueOnce(false);
    q('row-more-k2')!.click();
    await settle();
    anywhere('row-menu-delete-k2')!.click();
    await settle();
    // Refused, the row is still there to be edited.
    expect(q('expense-category-form')).not.toBeNull();

    q('row-more-k2')!.click();
    await settle();
    anywhere('row-menu-delete-k2')!.click();
    await settle();
    expect(q('expense-category-form')).toBeNull();
  });

  it('deletes a category from its « ⋮ » without asking, the toast offering to take it back', async () => {
    await create();
    q('row-more-k2')!.click();
    await settle();
    const entry = document.body.querySelector(
      '.cdk-overlay-container [data-testid="row-menu-delete-k2"]',
    ) as HTMLElement;
    expect(entry.getAttribute('data-kind')).toBe('annulable');
    entry.click();
    await settle();

    expect(document.querySelector('[data-testid="confirm-message"]')).toBeNull();
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'expense_category', [
      { id: 'k2', label: 'Carburant' },
    ]);
  });
});
