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
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { keptForm } from '../shared/form/kept/kept-form';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { RefusalLine } from '../shared/documents/refusal-line';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { editorActions } from '../shared/form/editor-actions';
import { RecordBar } from '../shared/form/record-bar';
import { editedId, listRecord } from '../shared/form/list-record';
import { RecordChanged } from '../shared/form/record-changed';
import type { FormValues } from '../shared/form/form-types';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { DataList, DataListCell } from '../shared/list/data-list';
import { FiscalFacade } from './fiscal-facade';
import {
  UNIT_CREATE_FORM,
  UNIT_LIST,
  UNIT_REVISE_FORM,
  unitFormValues,
  unitInput,
} from './fiscal-forms';
import type { UnitRow } from './fiscal-types';
import { Feedback } from '../shared/feedback/feedback';
import { NameLanguageAdd } from './name-language-add';
import { NameLanguages } from './name-languages';
import { editorOnAddress } from '../shared/list/editor-address';

/** The units a company sells in: UN/ECE Recommendation 20 codes, named in the company's own words. */
@Component({
  selector: 'app-fiscal-units-page',
  imports: [
    MatButtonModule,
    MatCardModule,
    TranslatePipe,
    DataList,
    DataListCell,
    DescriptorForm,
    RecordBar,
    NameLanguageAdd,
    RecordChanged,
  ],
  templateUrl: './fiscal-units-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class FiscalUnitsPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly fiscal = inject(FiscalFacade);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);

  /** A unit is retired through its form rather than deleted, so editing is its one action. */
  protected readonly list = computed<ListDescriptor<UnitRow>>(() => ({
    // Only where « Modifier » is offered: a reader opens no editor.
    ...(this.mayManage() ? this.address : {}),
    ...UNIT_LIST,
    actions: [
      {
        id: 'edit',
        label: 'fiscal.edit',
        icon: 'edit',
        run: (row) => this.edit(row),
        disabled: () => this.busy(),
        shown: () => this.mayManage(),
      },
    ],
  }));
  protected readonly units = this.fiscal.units;
  protected readonly busy = this.fiscal.busy;
  protected readonly error = this.fiscal.error;
  /** The line above the form: what no field took, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.fiscal.refusals,
    'fiscal.errors.',
    inject(TranslateService),
    inject(RefusalFigures),
  );
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer » on the list that could not be read: read as on opening, the activity bar showing it. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.fiscal.loadUnits(companyId);
  }
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'straighten',
    title: 'fiscal.units.none',
    action: {
      id: 'create',
      label: 'fiscal.units.add',
      icon: 'add',
      run: () => this.add(),
      shown: this.mayManage() && this.editing() === null && this.company() !== null,
    },
  }));
  protected readonly mayManage = computed(() => this.auth.hasPermission('fiscal.write'));
  protected readonly rowTestId = (row: UnitRow): string => `unit-${row.code}`;

  /** Which languages the names section shows: the company's own, its customers', and those a record names. */
  protected readonly nameLanguages = new NameLanguages();
  protected readonly editing = signal<UnitRow | 'new' | null>(null);
  protected readonly descriptor = computed(() => {
    const editing = this.editing();
    if (editing === null) return null;
    return editing === 'new' ? UNIT_CREATE_FORM : UNIT_REVISE_FORM;
  });
  protected readonly form = keptForm({
    id: () => editedId(this.editing()),
    descriptor: this.descriptor,
    values: () => {
      const editing = this.editing();
      return editing === null || editing === 'new' ? {} : unitFormValues(editing);
    },
  });

  /** The saved version the open form stands on, and what another person's save changed in it. */
  protected readonly sync = listRecord({
    kind: 'unit',
    editing: this.editing,
    rows: this.units,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      if (companyId) await this.fiscal.loadUnits(companyId);
    },
    values: unitFormValues,
  });

  /** The row's name opens its editor, as « Modifier » does, and the address names what is open. */
  private readonly address = editorOnAddress({
    rows: this.units,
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
    closeLabel: 'fiscal.cancel',
    saveLabel: 'fiscal.save',
  });

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(['unit'], () => this.fiscal.loadUnits(companyId), this.destroyRef);
      await Promise.all([this.fiscal.loadUnits(companyId), this.nameLanguages.load(companyId)]);
    }
  }

  protected add(): void {
    void this.open('new');
  }

  protected edit(row: UnitRow): Promise<boolean> {
    return this.open(row);
  }

  protected cancel(): void {
    this.editing.set(null);
    this.fiscal.clearError();
  }

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const editing = this.editing();
    if (!companyId || editing === null || this.busy()) return;
    const sent = this.sync.sending();
    const accepted =
      editing === 'new'
        ? await this.fiscal.createUnit(companyId, unitInput(values))
        : await this.fiscal.reviseUnit(
            companyId,
            editing.id,
            unitInput(values, editing.code),
            this.sync.version(),
          );
    if (accepted) {
      this.sync.closeSaved(this.form(), sent, () => this.editing.set(null));
      this.feedback.success('fiscal.units.saved');
    } else if (this.error() === 'record_changed') {
      this.fiscal.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine') {
        this.sync.closeSaved(this.form(), null, () => this.editing.set(null));
        this.feedback.success('fiscal.units.saved');
      }
    } else {
      // Each field the API refused said on that field; the line above the form says what none of them took.
      const refused = this.fiscal.refusals();
      this.refusalLine.placed(refused, this.editor()?.showRefused(refused) ?? refused);
    }
  }

  private open(target: UnitRow | 'new'): Promise<boolean> {
    return this.sync.leaving(() => {
      this.fiscal.clearError();
      this.nameLanguages.open(target === 'new' ? {} : target.names);
      this.editing.set(target);
    });
  }
}
