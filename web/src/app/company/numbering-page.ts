// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  OnInit,
  signal,
  viewChild,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { keptForm } from '../shared/form/kept/kept-form';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { editorActions } from '../shared/form/editor-actions';
import { RecordBar } from '../shared/form/record-bar';
import { editedId, listRecord } from '../shared/form/list-record';
import { RecordChanged } from '../shared/form/record-changed';
import type { FormValues } from '../shared/form/form-types';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { NumberingSeriesRow } from './company-types';
import { seriesChanges, seriesForm, seriesFormValues, seriesList } from './establishment-forms';
import { EstablishmentsFacade } from './establishments-facade';
import { renderNumber } from './number-format';
import { Feedback } from '../shared/feedback/feedback';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { editorOnAddress } from '../shared/list/editor-address';

/** How each establishment numbers each kind of document, with the next number shown while a format is typed. */
@Component({
  selector: 'app-numbering-page',
  imports: [
    RefusalPipe,
    MatButtonModule,
    MatCardModule,
    TranslatePipe,
    DataList,
    DataListCell,
    DescriptorForm,
    RecordBar,
    RecordChanged,
  ],
  templateUrl: './numbering-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class NumberingPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly facade = inject(EstablishmentsFacade);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);

  /** A series is never removed — it is the history of what was numbered — so editing is its one action. */
  protected readonly list = computed<ListDescriptor<NumberingSeriesRow>>(() => ({
    // Only where « Modifier » is offered: a reader opens no editor.
    ...(this.mayManage() ? this.address : {}),
    ...seriesList(this.series()),
    actions: [
      {
        id: 'edit',
        label: 'company.numbering.edit',
        icon: 'edit',
        run: (row) => this.edit(row),
        disabled: () => this.busy(),
        shown: () => this.mayManage(),
      },
    ],
  }));
  protected readonly editing = signal<NumberingSeriesRow | null>(null);
  protected readonly descriptor = computed(() => seriesForm(this.editing()?.numbered ?? false));
  protected readonly series = this.facade.series;
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer » on the list that could not be read: read as on opening, the activity bar showing it. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadSeries(companyId);
  }
  /** What the list says before it holds anything. */
  protected readonly emptyState: EmptyState = {
    icon: 'format_list_numbered',
    title: 'company.numbering.none',
  };
  protected readonly mayManage = computed(() => this.auth.hasPermission('company.settings'));
  protected readonly rowTestId = (row: NumberingSeriesRow): string =>
    `series-${row.establishmentCode}-${row.documentType}`;

  protected readonly form = keptForm({
    id: () => editedId(this.editing()),
    descriptor: this.descriptor,
    values: () => {
      const editing = this.editing();
      return editing === null ? {} : seriesFormValues(editing);
    },
  });

  /**
   * The saved version the open form stands on, and what another person's save changed in it. A number given since
   * moves the series on without a change of its own being announced: the save then refused merges it.
   */
  protected readonly sync = listRecord({
    kind: 'numbering_series',
    editing: this.editing,
    rows: this.series,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      if (companyId) await this.facade.loadSeries(companyId);
    },
    values: seriesFormValues,
  });

  /** The row's name opens its editor, as « Modifier » does, and the address names what is open. */
  private readonly address = editorOnAddress({
    rows: this.series,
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
    closeLabel: 'company.numbering.cancel',
    saveLabel: 'company.numbering.save',
  });
  private readonly draft = signal<FormValues | null>(null);
  protected readonly preview = computed(() => {
    const editing = this.editing();
    const draft = this.draft();
    if (editing === null || draft === null) return null;
    const changes = seriesChanges(draft);
    // Once numbered, where the sequence resumes is the API's to say, for the reset chosen here, a new period included.
    const next = editing.numbered
      ? editing.nextByResetPeriod[changes.resetPeriod]
      : changes.nextNumber;
    return renderNumber(changes.format, next, new Date(), editing.establishmentCode);
  });

  constructor() {
    effect((onCleanup) => {
      const form = this.form();
      if (form === null) {
        this.draft.set(null);
        return;
      }
      this.draft.set(form.getRawValue() as FormValues);
      const subscription = form.valueChanges.subscribe(() =>
        this.draft.set(form.getRawValue() as FormValues),
      );
      onCleanup(() => subscription.unsubscribe());
    });
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      // Every document that takes a number from a series moves it; an establishment renamed changes the code shown.
      this.live.reloadOn(
        [
          'numbering_series',
          'invoice',
          'delivery_note',
          'quote',
          'purchase_order',
          'establishment',
        ],
        () => this.facade.loadSeries(companyId),
        this.destroyRef,
      );
      await this.facade.loadSeries(companyId);
    }
  }

  protected edit(row: NumberingSeriesRow): Promise<boolean> {
    return this.sync.leaving(() => {
      this.facade.clearError();
      this.editing.set(row);
    });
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
    if (
      await this.facade.reviseSeries(
        companyId,
        editing.id,
        seriesChanges(values),
        this.sync.version(),
      )
    ) {
      this.sync.closeSaved(this.form(), sent, () => this.editing.set(null));
      this.feedback.success('company.numbering.saved');
    } else if (this.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine') {
        this.sync.closeSaved(this.form(), null, () => this.editing.set(null));
        this.feedback.success('company.numbering.saved');
      }
    } else {
      // Each field the API refused said on that field; the line above the form stays for what it says as a whole.
      const refused = this.facade.refusals();
      if (refused.length > 0) this.editor()?.showRefused(refused);
    }
  }
}
