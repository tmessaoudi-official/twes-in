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
import { ActivatedRoute, Router } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import {
  CUSTOM_FIELD_ENTITIES,
  type CustomFieldDefinition,
  type CustomFieldEntity,
} from '../shared/custom-fields/custom-fields-types';
import { keptForm } from '../shared/form/kept/kept-form';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { editorActions } from '../shared/form/editor-actions';
import { RecordBar } from '../shared/form/record-bar';
import { editedId, listRecord } from '../shared/form/list-record';
import { RecordChanged } from '../shared/form/record-changed';
import type { FormValues } from '../shared/form/form-types';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { StatusBadge } from '../shared/ui/status-badge';
import {
  DEFINITIONS_LIST,
  definitionForm,
  definitionFormValues,
  definitionInput,
} from './custom-field-forms';
import { CustomFieldsFacade } from './custom-fields-facade';
import { Feedback } from '../shared/feedback/feedback';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { editorOnAddress } from '../shared/list/editor-address';

/** The fields the company adds to its customers and its products: declared here, retired here, never deleted. */
@Component({
  selector: 'app-custom-fields-page',
  imports: [
    RefusalPipe,
    MatButtonModule,
    MatCardModule,
    TranslatePipe,
    DataList,
    DataListCell,
    DescriptorForm,
    RecordBar,
    StatusBadge,
    RecordChanged,
  ],
  templateUrl: './custom-fields-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CustomFieldsPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly facade = inject(CustomFieldsFacade);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);

  /** Editing is the one thing a field offers, and a field is never deleted — it is retired through the form. */
  protected readonly list = computed<ListDescriptor<CustomFieldDefinition>>(() => ({
    // Only where « Modifier » is offered: a reader opens no editor.
    ...(this.mayManage() ? this.address : {}),
    ...DEFINITIONS_LIST,
    actions: [
      {
        id: 'edit',
        label: 'company.custom_fields.edit',
        icon: 'edit',
        run: (row) => this.edit(row),
        disabled: () => this.busy(),
        shown: () => this.mayManage(),
      },
    ],
  }));
  protected readonly fields = this.facade.fields;
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer » on the list that could not be read: read as on opening, the activity bar showing it. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.facade.load(companyId, this.entity());
  }
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'tune',
    title: 'company.custom_fields.none',
    action: {
      id: 'create',
      label: 'company.custom_fields.add',
      icon: 'add',
      run: () => this.add(),
      shown: this.mayManage() && this.editing() === null && this.company() !== null,
    },
  }));
  protected readonly mayManage = computed(() => this.auth.hasPermission('company.settings'));
  protected readonly rowTestId = (row: CustomFieldDefinition): string => `custom-field-${row.key}`;

  protected readonly entities = CUSTOM_FIELD_ENTITIES;
  private readonly router = inject(Router);
  /**
   * The kind of record whose fields are shown and declared, named in the address beside the row open (`?entity=product`):
   * a reload or a link sent to a colleague looks for that row among its own kind. The first kind is the page's own
   * address.
   */
  protected readonly entity = signal<CustomFieldEntity>(
    CUSTOM_FIELD_ENTITIES.find(
      (each) => each === inject(ActivatedRoute).snapshot.queryParamMap.get('entity'),
    ) ?? CUSTOM_FIELD_ENTITIES[0],
  );
  protected readonly editing = signal<CustomFieldDefinition | 'new' | null>(null);
  protected readonly descriptor = computed(() => {
    const editing = this.editing();
    return definitionForm(editing === 'new' || editing === null ? null : editing);
  });
  protected readonly form = keptForm({
    id: () => editedId(this.editing()),
    descriptor: this.descriptor,
    values: () => {
      const editing = this.editing();
      return definitionFormValues(editing === 'new' ? null : editing);
    },
  });

  /** The saved version the open form stands on, and what another person's save changed in it. */
  protected readonly sync = listRecord({
    kind: 'custom_field',
    editing: this.editing,
    rows: this.facade.fields,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      if (companyId) await this.facade.load(companyId, this.entity());
    },
    values: definitionFormValues,
  });

  /** The row's name opens its editor, as « Modifier » does, and the address names what is open. */
  private readonly address = editorOnAddress({
    rows: this.facade.fields,
    editing: this.editing,
    open: (row) => this.edit(row),
  });
  private readonly editor = viewChild(DescriptorForm);
  /** The open editor's bar: what is unsaved, its close and its save, which goes through the form's own submit. */
  protected readonly editorActions = editorActions({
    changes: this.sync.changes,
    busy: this.busy,
    save: () => this.editor()?.submit(),
    close: () => this.cancel(),
    closeLabel: 'company.custom_fields.cancel',
    saveLabel: 'company.custom_fields.save',
  });

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(
        ['custom_field'],
        () => this.facade.load(companyId, this.entity()),
        this.destroyRef,
      );
      await this.facade.load(companyId, this.entity());
    }
  }

  protected async show(entity: CustomFieldEntity): Promise<void> {
    const companyId = this.company()?.id;
    if (!(await this.sync.leaving(() => undefined))) return;
    // One address says both, before the editor closes: closing it writes the address too, and the later of two
    // navigations made at once is worked out without the other's part.
    await this.router.navigate([], {
      queryParams: { entity: entity === CUSTOM_FIELD_ENTITIES[0] ? null : entity, open: null },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
    this.editing.set(null);
    this.facade.clearError();
    this.entity.set(entity);
    if (companyId) await this.facade.load(companyId, entity);
  }

  protected add(): void {
    void this.open('new');
  }

  protected edit(row: CustomFieldDefinition): Promise<boolean> {
    return this.open(row);
  }

  protected cancel(): void {
    this.editing.set(null);
    this.facade.clearError();
  }

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const editing = this.editing();
    if (!companyId || editing === null || this.busy()) return;
    const sent = this.sync.sending();
    const declared = editing === 'new' ? null : editing;
    const input = definitionInput(values, declared, this.entity());
    const accepted =
      declared === null
        ? await this.facade.create(companyId, input)
        : await this.facade.revise(companyId, declared.id, input, this.sync.version());
    if (accepted) {
      this.sync.closeSaved(this.form(), sent, () => this.editing.set(null));
      this.feedback.success('company.custom_fields.saved');
    } else if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine') {
        this.sync.closeSaved(this.form(), null, () => this.editing.set(null));
        this.feedback.success('company.custom_fields.saved');
      }
    } else {
      // Each field the API refused said on that field; the line above the form stays for what it says as a whole.
      const refused = this.facade.refusals();
      if (refused.length > 0) this.editor()?.showRefused(refused);
    }
  }

  private open(target: CustomFieldDefinition | 'new'): Promise<boolean> {
    return this.sync.leaving(() => {
      this.facade.clearError();
      this.editing.set(target);
    });
  }
}
