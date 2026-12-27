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
  REGIME_LIST,
  TAX_LIST,
  taxCreateForm,
  taxFormValues,
  taxInput,
  taxChangeReaching,
  taxReviseForm,
} from './fiscal-forms';
import type { CustomerTaxRegimeRow, TaxComponentRow } from './fiscal-types';
import { Feedback } from '../shared/feedback/feedback';
import { NameLanguageAdd } from './name-language-add';
import { NameLanguages } from './name-languages';
import { currencyScale } from '../shared/i18n/format';
import { AmountPipe, RatePipe } from '../shared/i18n/format-pipes';
import { editorOnAddress } from '../shared/list/editor-address';
import { ChangeReach } from '../shared/change-reach/change-reach';
import { ChangeReachApi } from '../shared/change-reach/change-reach-api';

/** A company's taxes, which it copied from its fiscal preset and now edits, and the regimes its customers may be under. */
@Component({
  selector: 'app-fiscal-taxes-page',
  imports: [
    MatButtonModule,
    MatCardModule,
    TranslatePipe,
    AmountPipe,
    DataList,
    DataListCell,
    DescriptorForm,
    RecordBar,
    NameLanguageAdd,
    RecordChanged,
    RatePipe,
  ],
  templateUrl: './fiscal-taxes-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class FiscalTaxesPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly fiscal = inject(FiscalFacade);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);
  private readonly reach = inject(ChangeReach);
  private readonly reachApi = inject(ChangeReachApi);

  /** A tax component is retired through its form rather than deleted, so editing is its one action. */
  protected readonly list = computed<ListDescriptor<TaxComponentRow>>(() => ({
    // Only where « Modifier » is offered: a reader opens no editor.
    ...(this.mayManage() ? this.address : {}),
    ...TAX_LIST,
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
  protected readonly regimeList = REGIME_LIST;
  protected readonly taxes = this.fiscal.taxes;
  protected readonly regimes = this.fiscal.regimes;
  /** Held while the reach of a change is asked too, so a save pressed twice is sent once. */
  protected readonly busy = computed(() => this.fiscal.busy() || this.reach.asking());
  protected readonly error = this.fiscal.error;
  /** The line above the form: what no field took, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.fiscal.refusals,
    'fiscal.errors.',
    inject(TranslateService),
    inject(RefusalFigures),
  );
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer » on either list that could not be read: the taxes and the regimes are read together. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.fiscal.loadTaxes(companyId);
  }
  /** What the list says before it holds anything. */
  protected readonly regimeEmpty: EmptyState = { icon: 'gavel', title: 'fiscal.regimes.none' };
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'percent',
    title: 'fiscal.taxes.none',
    action: {
      id: 'create',
      label: 'fiscal.taxes.add',
      icon: 'add',
      run: () => this.add(),
      shown: this.mayManage() && this.editing() === null && this.company() !== null,
    },
  }));
  protected readonly mayManage = computed(() => this.auth.hasPermission('fiscal.write'));
  protected readonly rowTestId = (row: TaxComponentRow): string => `tax-${row.code}`;
  protected readonly regimeTestId = (row: CustomerTaxRegimeRow): string => `regime-${row.code}`;

  /** Which languages the names section shows: the company's own, its customers', and those a record names. */
  protected readonly nameLanguages = new NameLanguages();
  /** The tax being revised, "new" while one is being added, null when no form is open. */
  protected readonly editing = signal<TaxComponentRow | 'new' | null>(null);
  protected readonly descriptor = computed(() => {
    const editing = this.editing();
    if (editing === null) return null;
    return editing === 'new'
      ? taxCreateForm(this.taxes().some((tax) => tax.exemptionMentionPrinted))
      : taxReviseForm(editing);
  });
  protected readonly form = keptForm({
    id: () => editedId(this.editing()),
    descriptor: this.descriptor,
    values: () => {
      const editing = this.editing();
      return editing === null || editing === 'new' ? {} : this.valuesOf(editing);
    },
  });

  /** The saved version the open form stands on, and what another person's save changed in it. */
  protected readonly sync = listRecord({
    kind: 'tax_component',
    editing: this.editing,
    rows: this.fiscal.taxes,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      if (companyId) await this.fiscal.loadTaxes(companyId);
    },
    values: (row) => this.valuesOf(row),
  });

  private valuesOf(row: TaxComponentRow): FormValues {
    return taxFormValues(row, currencyScale(this.company()?.currency) ?? 0);
  }

  /** The row's name opens its editor, as « Modifier » does, and the address names what is open. */
  private readonly address = editorOnAddress({
    rows: this.fiscal.taxes,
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
      this.live.reloadOn(
        ['tax_component'],
        () => this.fiscal.loadTaxes(companyId),
        this.destroyRef,
      );
      await Promise.all([this.fiscal.loadTaxes(companyId), this.nameLanguages.load(companyId)]);
    }
  }

  protected add(): void {
    void this.open('new');
  }

  protected edit(row: TaxComponentRow): Promise<boolean> {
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
    const input = editing === 'new' ? taxInput(values) : taxInput(values, editing);
    // Read before the question: a save made by another person while it is open is refused, never written over.
    const version = this.sync.version();
    // What the drafts carrying this tax take when issued, a new value or the tax switched off, which they keep and are
    // charged: they are counted, and the person decides. A save doing both asks once, as the switch. It is compared
    // with the tax as the list holds it now: the row kept at opening never changes, and the form has taken what
    // another person saved since.
    const saved =
      editing === 'new' ? null : (this.taxes().find((row) => row.id === editing.id) ?? editing);
    const reaching = saved === null ? null : taxChangeReaching(saved, input);
    if (
      editing !== 'new' &&
      reaching !== null &&
      !(await this.reach.confirmed(
        reaching,
        () => this.reachApi.ofTax(companyId, editing.id),
        () => this.editing() === editing && !this.destroyRef.destroyed,
      ))
    )
      return;
    const accepted =
      editing === 'new'
        ? await this.fiscal.createTax(companyId, input)
        : await this.fiscal.reviseTax(companyId, editing.id, input, version);
    if (accepted) {
      this.sync.closeSaved(this.form(), sent, () => this.editing.set(null));
      this.feedback.success('fiscal.taxes.saved');
    } else if (this.fiscal.error() === 'record_changed') {
      this.fiscal.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine') {
        this.sync.closeSaved(this.form(), null, () => this.editing.set(null));
        this.feedback.success('fiscal.taxes.saved');
      }
    } else {
      // Each field the API refused said on that field; the line above the form says what none of them took.
      const refused = this.fiscal.refusals();
      this.refusalLine.placed(refused, this.editor()?.showRefused(refused) ?? refused);
    }
  }

  private open(target: TaxComponentRow | 'new'): Promise<boolean> {
    return this.sync.leaving(() => {
      this.fiscal.clearError();
      this.nameLanguages.open(target === 'new' ? {} : target.names);
      this.editing.set(target);
    });
  }
}
