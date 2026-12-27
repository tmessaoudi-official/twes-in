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
import { MatIconModule } from '@angular/material/icon';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { editorActions } from '../shared/form/editor-actions';
import { RecordBar } from '../shared/form/record-bar';
import { editedId, listRecord } from '../shared/form/list-record';
import { RecordChanged } from '../shared/form/record-changed';
import type { FormValues } from '../shared/form/form-types';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { EstablishmentRow } from './company-types';
import { CheckPanel, type CheckItem } from '../shared/check/check-panel';
import {
  companyAddress,
  ESTABLISHMENT_ADDRESS_FIELDS,
  ESTABLISHMENT_ADDRESS_SECTION,
  ESTABLISHMENT_LIST,
  establishmentForm,
  establishmentFormValues,
  establishmentInput,
} from './establishment-forms';
import { EstablishmentsFacade } from './establishments-facade';
import { CompanyProfileFacade } from './company-profile-facade';
import { fillAddress, holdsAddress } from '../shared/form/address-fill';
import { keptForm } from '../shared/form/kept/kept-form';
import { Feedback } from '../shared/feedback/feedback';
import { ArticleDefaults } from '../products/articles/article-defaults';
import type { ArticleSubject } from '../shared/settings/settings-types';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { editorOnAddress } from '../shared/list/editor-address';
import { RecordDeletes } from '../shared/records/record-deletes';

/** The places the company issues documents from, one of them its default. */
@Component({
  selector: 'app-establishments-page',
  imports: [
    RefusalPipe,
    ArticleDefaults,
    CheckPanel,
    MatButtonModule,
    MatCardModule,
    MatIconModule,
    TranslatePipe,
    DataList,
    DataListCell,
    DescriptorForm,
    RecordBar,
    RecordChanged,
  ],
  templateUrl: './establishments-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EstablishmentsPage implements OnInit {
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly facade = inject(EstablishmentsFacade);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);
  private readonly profile = inject(CompanyProfileFacade);
  private readonly deletes = inject(RecordDeletes);

  protected readonly addressSection = ESTABLISHMENT_ADDRESS_SECTION;
  /**
   * The company's own address, offered to an establishment's form so a shop's first place is not typed twice; nothing
   * is offered while the company's profile holds no address, or while what is held of it could not be read again.
   */
  protected readonly companyAddress = computed(() => {
    if (this.profile.readFailed()) return null;
    const address = companyAddress(this.profile.profile());
    return holdsAddress(address, ESTABLISHMENT_ADDRESS_FIELDS) ? address : null;
  });

  /** Editing, where one no longer used is switched off; deleting one nothing names sits behind « ⋮ ». */
  protected readonly list = computed<ListDescriptor<EstablishmentRow>>(() => ({
    // Only where « Modifier » is offered: a reader opens no editor.
    ...(this.mayManage() ? this.address : {}),
    ...ESTABLISHMENT_LIST,
    actions: [
      {
        id: 'edit',
        label: 'company.establishments.edit',
        icon: 'edit',
        run: (row) => this.edit(row),
        disabled: () => this.busy(),
        shown: () => this.mayManage(),
      },
      {
        id: 'delete',
        label: 'company.establishments.delete_named',
        labelParams: (row) => ({ name: row.name }),
        icon: 'delete',
        destructive: true,
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps it a day; one still named is refused by name.
        undoable: true,
        run: (row) => void this.remove(row),
        disabled: () => this.busy(),
        shown: (row) => this.mayRemove() && !row.isDefault,
      },
    ],
  }));
  protected readonly establishments = this.facade.establishments;
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer » on the list that could not be read: read as on opening, the activity bar showing it. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadEstablishments(companyId);
  }
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'store',
    title: 'company.establishments.none',
    action: {
      id: 'create',
      label: 'company.establishments.add',
      icon: 'add',
      run: () => this.add(),
      shown: this.mayManage() && this.editing() === null && this.company() !== null,
    },
  }));
  protected readonly mayManage = computed(() => this.auth.hasPermission('company.settings'));
  /** Only who manages them can take a delete back, so nobody else is offered one its toast could not undo. */
  protected readonly mayRemove = computed(
    () => this.mayManage() && this.auth.hasPermission('company.remove'),
  );
  /** Each establishment keeping a contact today's rules refuse, named above the list so it is opened and corrected. */
  protected readonly contactChecks = computed<readonly CheckItem[]>(() =>
    this.establishments().flatMap((row) =>
      row.contactsToCheck.map((field) => ({
        id: `${row.id}-${field}`,
        key: `check.establishment_kept_${field}`,
        params: { establishment: `${row.code} ${row.name}` },
      })),
    ),
  );
  /** The open establishment's own, read from the list as last loaded, so a save that corrects it clears it at once. */
  protected readonly editingChecks = computed<readonly CheckItem[]>(() => {
    const editing = this.editing();
    if (editing === null || editing === 'new') return [];
    const row = this.establishments().find((candidate) => candidate.id === editing.id);
    return (row?.contactsToCheck ?? []).map((field) => ({
      id: field,
      key: `check.reasons.kept_${field}`,
    }));
  });
  protected readonly rowTestId = (row: EstablishmentRow): string => `establishment-${row.code}`;

  protected readonly editing = signal<EstablishmentRow | 'new' | null>(null);
  /**
   * The establishment being revised, as its own settings read it: what its customer screen says of stock, set here
   * for it alone (audit 2026-10-06, B-13). A new establishment has none until it exists.
   */
  protected readonly subject = computed<ArticleSubject | null>(
    () => {
      const editing = this.editing();
      return editing === null || editing === 'new' ? null : { establishmentId: editing.id };
    },
    { equal: (a, b) => JSON.stringify(a) === JSON.stringify(b) },
  );
  // Plain values, so a reload of the list that changes neither leaves the open form, and what is typed in it, alone.
  private readonly codePattern = computed(() => this.establishments()[0]?.codePattern ?? '');
  private readonly codeLocked = computed(() => {
    const editing = this.editing();
    return editing !== null && editing !== 'new' && editing.codeLocked;
  });
  protected readonly descriptor = computed(() =>
    establishmentForm(this.codePattern(), this.codeLocked()),
  );
  /** The form of the row being edited: what the list read again offers comes into it, over nothing typed. */
  protected readonly form = keptForm({
    id: () => editedId(this.editing()),
    descriptor: this.descriptor,
    values: () => {
      const editing = this.editing();
      if (editing === 'new') return { isActive: true };
      return editing === null ? {} : establishmentFormValues(editing);
    },
  });

  /** The row's own defaults, a form of their own in the same editor. */
  private readonly defaults = viewChild(ArticleDefaults);
  /** The saved version the open form stands on, and what another person's save changed in it. */
  protected readonly sync = listRecord({
    kind: 'establishment',
    editing: this.editing,
    rows: this.establishments,
    beside: () => this.defaults()?.changes() ?? 0,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      if (companyId) await this.facade.loadEstablishments(companyId);
    },
    values: establishmentFormValues,
  });

  /** The row's name opens its editor, as « Modifier » does, and the address names what is open. */
  private readonly address = editorOnAddress({
    rows: this.establishments,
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
    closeLabel: 'company.establishments.cancel',
    saveLabel: 'company.establishments.save',
  });

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      // The platform's phone policy words each establishment's « À vérifier » line, which the API works out on read.
      this.live.reloadOn(
        ['establishment', 'platform_setting'],
        () => this.facade.loadEstablishments(companyId),
        this.destroyRef,
      );
      // The profile outlives this page: read on every opening, or the address copied is the one of an earlier visit.
      this.live.reloadOn(['company'], () => this.profile.load(companyId), this.destroyRef);
      await this.facade.loadEstablishments(companyId);
      await this.profile.load(companyId);
    }
  }

  /** Copies the company's address into the open form, every part, each still editable and unsaved until saved. */
  protected copyCompanyAddress(): void {
    const form = this.form();
    const address = this.companyAddress();
    if (form === null || address === null) return;
    fillAddress(form, ESTABLISHMENT_ADDRESS_FIELDS, address);
  }

  protected add(): void {
    void this.open('new');
  }

  protected edit(row: EstablishmentRow): Promise<boolean> {
    return this.open(row);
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
    const input = establishmentInput(values);
    const accepted =
      editing === 'new'
        ? await this.facade.createEstablishment(companyId, input)
        : await this.facade.reviseEstablishment(companyId, editing.id, input, this.sync.version());
    if (accepted) {
      this.sync.closeSaved(this.form(), sent, () => this.editing.set(null));
      this.feedback.success('company.establishments.saved');
    } else if (this.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine') {
        this.sync.closeSaved(this.form(), null, () => this.editing.set(null));
        this.feedback.success('company.establishments.saved');
      }
    } else {
      // Each field the API refused said on that field; the line above the form stays for what it says as a whole.
      const refused = this.facade.refusals();
      if (refused.length > 0) this.editor()?.showRefused(refused);
    }
  }

  private async remove(row: EstablishmentRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    const gone = await this.deletes.remove(companyId, 'establishment', [
      { id: row.id, label: `${row.code} ${row.name}` },
    ]);
    // Its editor goes with it: a save from there would be refused, the row being no more.
    if (gone && editedId(this.editing()) === row.id) {
      this.editing.set(null);
      this.facade.clearError();
    }
  }

  private open(target: EstablishmentRow | 'new'): Promise<boolean> {
    return this.sync.leaving(() => {
      this.facade.clearError();
      this.editing.set(target);
    });
  }
}
