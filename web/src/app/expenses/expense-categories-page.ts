// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  linkedSignal,
  OnInit,
  signal,
  viewChild,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { editorActions } from '../shared/form/editor-actions';
import { RecordBar } from '../shared/form/record-bar';
import {
  buildFormGroup,
  valuesAsTyped,
  type DescriptorFormGroup,
} from '../shared/form/form-builder';
import type { FormDescriptor, FormValues } from '../shared/form/form-types';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { DataList, DataListCell } from '../shared/list/data-list';
import { PageTabs } from '../shared/ui/page-tabs';
import { StatusBadge } from '../shared/ui/status-badge';
import {
  EXPENSE_CATEGORIES_LIST,
  categoryForm,
  categoryInput,
  categoryListRows,
  categoryValues,
  type ExpenseCategoryListRow,
} from './expense-forms';
import { ExpensesFacade } from './expenses-facade';
import { expensesTabs, RECURRING_EXPENSES_MODULE } from './expenses-nav';
import type { ExpenseCategoryRow } from './expenses-types';
import { Feedback } from '../shared/feedback/feedback';
import { listRecord } from '../shared/form/list-record';
import { RecordChanged } from '../shared/form/record-changed';
import { RecordDeletes } from '../shared/records/record-deletes';
import { RefusalLine } from '../shared/documents/refusal-line';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { editorOnAddress } from '../shared/list/editor-address';

/**
 * The tree expenses are filed in: a category sits under another or at the top. One still in use is deactivated; one
 * nothing names is deleted, and « Récemment supprimés » keeps it a day.
 */
@Component({
  selector: 'app-expense-categories-page',
  imports: [
    PageTabs,
    RecordChanged,
    MatButtonModule,
    MatCardModule,
    TranslatePipe,
    DataList,
    DataListCell,
    DescriptorForm,
    RecordBar,
    StatusBadge,
  ],
  templateUrl: './expense-categories-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ExpenseCategoriesPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  /** Récurrentes sits between them while the company has the module. */
  protected readonly tabs = computed(() =>
    expensesTabs(this.auth.hasModule(RECURRING_EXPENSES_MODULE)),
  );
  private readonly facade = inject(ExpensesFacade);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);
  private readonly deletes = inject(RecordDeletes);

  /**
   * Editing is what a person came for, so it is a button; deleting is destructive, so it sits behind « ⋮ », asks
   * nothing and is taken back from its toast. A category an expense, a subcategory or a vendor's default still names
   * is refused, the toast saying what names it.
   */
  protected readonly list = computed<ListDescriptor<ExpenseCategoryListRow>>(() => ({
    // Only where « Modifier » is offered: a reader opens no editor.
    ...(this.mayWrite() ? this.address : {}),
    ...EXPENSE_CATEGORIES_LIST,
    actions: [
      {
        id: 'edit',
        label: 'expenses.categories.edit',
        labelParams: (row) => ({ name: row.name }),
        icon: 'edit',
        run: (row) => this.open(row),
        disabled: () => this.busy(),
        shown: () => this.mayWrite(),
      },
      {
        id: 'delete',
        label: 'expenses.categories.delete_named',
        labelParams: (row) => ({ name: row.name }),
        icon: 'delete',
        destructive: true,
        undoable: true,
        run: (row) => void this.remove(row),
        disabled: () => this.busy(),
        shown: () => this.mayRemove(),
      },
    ],
  }));
  protected readonly rows = computed(() => categoryListRows(this.facade.categories()));
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  /** The line above the form: what no field took, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.facade.refusals,
    'expenses.errors.',
    inject(TranslateService),
    inject(RefusalFigures),
  );
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer » on the list that could not be read: read as on opening, the activity bar showing it. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadCategories(companyId);
  }
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'label',
    title: 'expenses.categories.none',
    action: {
      id: 'create',
      label: 'expenses.categories.add',
      icon: 'add',
      run: () => this.open('new'),
      shown: this.mayWrite() && this.editing() === null && this.company() !== null,
    },
  }));
  protected readonly mayWrite = computed(() => this.auth.hasPermission('expense.write'));
  /** Only a writer can take a delete back, so nobody else is offered one its toast could not undo. */
  protected readonly mayRemove = computed(
    () => this.mayWrite() && this.auth.hasPermission('expense.remove'),
  );
  protected readonly rowTestId = (row: ExpenseCategoryListRow): string =>
    `expense-category-${row.name}`;

  protected readonly editing = signal<ExpenseCategoryRow | 'new' | null>(null);
  protected readonly descriptor = computed(() => {
    const editing = this.editing();
    return categoryForm(
      this.facade.categories(),
      editing === null || editing === 'new' ? null : editing,
    );
  });
  /** Keeps what was typed while the categories are read again; opening another category starts from that one. */
  protected readonly form = linkedSignal<
    { editing: ExpenseCategoryRow | 'new' | null; descriptor: FormDescriptor },
    DescriptorFormGroup | null
  >({
    source: () => ({ editing: this.editing(), descriptor: this.descriptor() }),
    computation: ({ editing, descriptor }, previous) => {
      if (editing === null) return null;
      const typed =
        previous?.value && previous.source.editing === editing
          ? valuesAsTyped(previous.value)
          : null;
      return buildFormGroup(
        descriptor,
        typed ?? categoryValues(editing === 'new' ? null : editing),
      );
    },
  });

  /** The saved version the open form stands on, and what another person's save changed in it. */
  protected readonly sync = listRecord({
    kind: 'expense_category',
    editing: this.editing,
    rows: this.facade.categories,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      if (companyId) await this.facade.loadCategories(companyId);
    },
    values: categoryValues,
  });

  /** The row's name opens its editor, as « Modifier » does, and the address names what is open. */
  private readonly address = editorOnAddress({
    rows: this.facade.categories,
    editing: this.editing,
    open: (row) => this.open(row),
  });
  private readonly editor = viewChild(DescriptorForm);
  /** The open editor's bar: what is unsaved, its close and its save, which goes through the form's own submit. */
  protected readonly editorActions = editorActions({
    changes: this.sync.changes,
    busy: this.busy,
    save: () => this.editor()?.submit(),
    close: () => this.cancel(),
    closeLabel: 'expenses.cancel',
    saveLabel: 'expenses.save',
  });

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(
        ['expense_category', 'expense'],
        () => this.facade.loadCategories(companyId),
        this.destroyRef,
      );
      await this.facade.loadCategories(companyId);
    }
  }

  protected open(target: ExpenseCategoryRow | 'new'): void {
    this.facade.clearError();
    this.editing.set(target);
  }

  protected cancel(): void {
    this.editing.set(null);
    this.facade.clearError();
  }

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const editing = this.editing();
    if (!companyId || editing === null || this.busy()) return;
    const input = categoryInput(values);
    const accepted =
      editing === 'new'
        ? await this.facade.createCategory(companyId, input)
        : await this.facade.reviseCategory(companyId, editing.id, input, this.sync.version());
    if (accepted) {
      this.editing.set(null);
      this.feedback.success('expenses.categories.saved');
    } else if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere()) === 'mine') {
        this.editing.set(null);
        this.feedback.success('expenses.categories.saved');
      }
    } else {
      // Each field the API refused said on that field; the line above the form says what none of them took.
      const refused = this.facade.refusals();
      this.refusalLine.placed(refused, this.editor()?.showRefused(refused) ?? refused);
    }
  }

  protected async remove(row: ExpenseCategoryRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    await this.deletes.remove(companyId, 'expense_category', [{ id: row.id, label: row.name }]);
  }
}
