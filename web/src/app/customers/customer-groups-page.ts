// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  OnInit,
  signal,
  viewChild,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { TranslatePipe } from '@ngx-translate/core';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { AuthFacade } from '../auth/auth-facade';
import { keptForm } from '../shared/form/kept/kept-form';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { editorActions } from '../shared/form/editor-actions';
import { RecordBar } from '../shared/form/record-bar';
import type { FormValues } from '../shared/form/form-types';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { DataList } from '../shared/list/data-list';
import { GROUP_FORM, GROUPS_LIST, groupInput, groupValues } from './customer-forms';
import { CustomersFacade } from './customers-facade';
import { PartyDefaults } from './party-defaults';
import type { CustomerGroupRow } from './customers-types';
import { PageTabs } from '../shared/ui/page-tabs';
import { CUSTOMERS_TABS } from './customers-nav';
import { Feedback } from '../shared/feedback/feedback';
import { editedId, listRecord } from '../shared/form/list-record';
import { RecordChanged } from '../shared/form/record-changed';
import { RecordDeletes } from '../shared/records/record-deletes';
import { editorOnAddress } from '../shared/list/editor-address';

/** The groups customers are sorted into; a group's settings apply to every customer in it. */
@Component({
  selector: 'app-customer-groups-page',
  imports: [
    PageTabs,
    RecordChanged,
    MatButtonModule,
    MatCardModule,
    TranslatePipe,
    RefusalPipe,
    DataList,
    DescriptorForm,
    RecordBar,
    PartyDefaults,
  ],
  templateUrl: './customer-groups-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CustomerGroupsPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly tabs = CUSTOMERS_TABS;
  private readonly facade = inject(CustomersFacade);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);
  private readonly deletes = inject(RecordDeletes);

  /** Editing is what a person came for; deleting a group is destructive and sits behind "⋮". */
  protected readonly list = computed<ListDescriptor<CustomerGroupRow>>(() => ({
    // Only where « Modifier » is offered: a reader opens no editor.
    ...(this.mayWrite() ? this.address : {}),
    ...GROUPS_LIST,
    actions: [
      {
        id: 'edit',
        label: 'customers.edit',
        icon: 'edit',
        run: (row) => this.open(row),
        disabled: () => this.busy(),
        shown: () => this.mayWrite(),
      },
      {
        id: 'delete',
        label: 'customers.groups.delete_named',
        labelParams: (row) => ({ name: row.name }),
        icon: 'delete',
        destructive: true,
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps it a day; a group still used is refused by name.
        undoable: true,
        run: (row) => void this.remove(row),
        disabled: () => this.busy(),
        shown: () => this.mayRemove(),
      },
    ],
  }));
  protected readonly descriptor = GROUP_FORM;
  protected readonly groups = this.facade.groups;
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer » on the list that could not be read: read as on opening, the activity bar showing it. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadGroups(companyId);
  }
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'label',
    title: 'customers.groups.none',
    action: {
      id: 'create',
      label: 'customers.groups.add',
      icon: 'add',
      run: () => this.open('new'),
      shown: this.mayWrite() && this.editing() === null && this.company() !== null,
    },
  }));
  protected readonly mayWrite = computed(() => this.auth.hasPermission('customer.write'));
  /** Only a writer can take a delete back, so nobody else is offered one its toast could not undo. */
  protected readonly mayRemove = computed(
    () => this.mayWrite() && this.auth.hasPermission('customer.remove'),
  );
  protected readonly rowTestId = (row: CustomerGroupRow): string => `customer-group-${row.name}`;

  protected readonly editing = signal<CustomerGroupRow | 'new' | null>(null);
  protected readonly form = keptForm({
    id: () => editedId(this.editing()),
    descriptor: () => GROUP_FORM,
    values: () => {
      const editing = this.editing();
      return groupValues(editing === 'new' ? null : editing);
    },
  });

  /** The subject of the defaults panel: the group being edited, once it exists. */
  protected readonly defaultsSubject = computed(() => {
    const editing = this.editing();
    return editing === null || editing === 'new' ? null : { customerGroupId: editing.id };
  });

  /** The row's own defaults, a form of their own in the same editor. */
  private readonly defaults = viewChild(PartyDefaults);
  /** The saved version the open form stands on, and what another person's save changed in it. */
  protected readonly sync = listRecord({
    kind: 'customer_group',
    editing: this.editing,
    rows: this.facade.groups,
    beside: () => this.defaults()?.changes() ?? 0,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      if (companyId) await this.facade.loadGroups(companyId);
    },
    values: groupValues,
  });

  /** The row's name opens its editor, as « Modifier » does, and the address names what is open. */
  private readonly address = editorOnAddress({
    rows: this.facade.groups,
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
    closeLabel: 'customers.cancel',
    saveLabel: 'customers.save',
  });

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(
        ['customer_group', 'customer'],
        () => this.facade.loadGroups(companyId),
        this.destroyRef,
      );
      await this.facade.loadGroups(companyId);
    }
  }

  protected open(target: CustomerGroupRow | 'new'): Promise<boolean> {
    return this.sync.leaving(() => {
      this.facade.clearError();
      this.editing.set(target);
    });
  }

  protected cancel(): void {
    void this.sync.closing(() => {
      this.editing.set(null);
      this.facade.clearError();
    });
  }

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const editing = this.editing();
    if (!companyId || editing === null || this.busy()) return;
    const sent = this.sync.sending();
    const input = groupInput(values);
    const accepted =
      editing === 'new'
        ? await this.facade.createGroup(companyId, input)
        : await this.facade.reviseGroup(companyId, editing.id, input, this.sync.version());
    if (accepted) {
      this.sync.closeSaved(this.form(), sent, () => this.editing.set(null));
      this.feedback.success('customers.groups.saved');
    } else if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine') {
        this.sync.closeSaved(this.form(), null, () => this.editing.set(null));
        this.feedback.success('customers.groups.saved');
      }
    } else {
      // Each field the API refused said on that field; the line above the form stays for what it says as a whole.
      const refused = this.facade.refusals();
      if (refused.length > 0) this.editor()?.showRefused(refused);
    }
  }

  protected async remove(row: CustomerGroupRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    const gone = await this.deletes.remove(companyId, 'customer_group', [
      { id: row.id, label: row.name },
    ]);
    // Its editor goes with it: a save from there would be refused, the row being no more.
    if (gone && editedId(this.editing()) === row.id) {
      this.editing.set(null);
      this.facade.clearError();
    }
  }
}
