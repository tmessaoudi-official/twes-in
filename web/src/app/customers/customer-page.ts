// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  input,
  linkedSignal,
  untracked,
  viewChild,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { AuthFacade } from '../auth/auth-facade';
import { CheckPanel, type CheckItem } from '../shared/check/check-panel';
import { keptForm } from '../shared/form/kept/kept-form';
import { withdrawnChoices } from '../shared/custom-fields/custom-fields';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { RecordChanged } from '../shared/form/record-changed';
import { FirstSave } from '../shared/form/kept/first-save';
import { liveRecord } from '../shared/form/live-record';
import { editedId, listRecord } from '../shared/form/list-record';
import { editorOnAddress } from '../shared/list/editor-address';
import { tabOnAddress } from '../shared/ui/tab-address';
import type { FormValues } from '../shared/form/form-types';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { DataList, DataListCell } from '../shared/list/data-list';
import {
  CONTACT_FORM,
  CONTACTS_LIST,
  contactInput,
  contactValues,
  customerForm,
  customerInput,
  customerValues,
  linkShippingToBilling,
} from './customer-forms';
import { CustomersFacade } from './customers-facade';
import { CustomerStatementView } from './customer-statement';
import { CustomerAccountView } from './customer-account';
import { RecordHistory } from '../activity/record-history';
import { PartyDefaults } from './party-defaults';
import type { ContactRow, CustomerRow } from './customers-types';
import { Feedback } from '../shared/feedback/feedback';
import { RecordDeletes } from '../shared/records/record-deletes';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { revertToSaved, unsavedChanges } from '../shared/form/dirty-count';
import { ScreenActions } from '../shared/actions/screen-actions';
import { LiveChanges } from '../shared/realtime/live-changes';
import type { ScreenAction } from '../shared/actions/screen-action';
import { RecordBar } from '../shared/form/record-bar';
import { MatTabsModule } from '@angular/material/tabs';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { ReadFailed } from '../shared/feedback/read-failed';
import { ChangeReach } from '../shared/change-reach/change-reach';
import { ChangeReachApi } from '../shared/change-reach/change-reach-api';

/** One customer: a new one to fill in, or an existing one with the people to write to there. */
@Component({
  selector: 'app-customer-page',
  imports: [
    ReadFailed,
    StickyHeaderSize,
    MatButtonModule,
    MatCardModule,
    RouterLink,
    TranslatePipe,
    RefusalPipe,
    DataList,
    DataListCell,
    DescriptorForm,
    MatTabsModule,
    RecordBar,
    PartyDefaults,
    CustomerStatementView,
    CustomerAccountView,
    RecordChanged,
    RecordHistory,
    CheckPanel,
  ],
  templateUrl: './customer-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CustomerPage {
  private readonly facade = inject(CustomersFacade);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);
  private readonly router = inject(Router);
  private readonly deletes = inject(RecordDeletes);
  private readonly destroyRef = inject(DestroyRef);
  private readonly reach = inject(ChangeReach);
  private readonly reachApi = inject(ChangeReachApi);

  /** Bound from the route parameter by withComponentInputBinding(); absent on `customers/new`. */
  readonly customerId = input<string | undefined>(undefined);

  protected readonly id = computed(() => this.customerId() ?? null);
  /** Held while the reach of a new regime is asked too, so a save pressed twice is sent once. */
  protected readonly busy = computed(() => this.facade.busy() || this.reach.asking());
  protected readonly error = this.facade.error;
  protected readonly readFailed = this.facade.readFailed;
  protected readonly contacts = this.facade.contacts;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** « Réessayer » on the contacts that could not be read. */
  protected readContactsAgain(): void {
    const companyId = this.company()?.id;
    const id = this.id();
    if (companyId && id !== null) void this.facade.loadContacts(companyId, id);
  }
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly contactEmpty = computed<EmptyState>(() => ({
    icon: 'contacts',
    title: 'customers.contacts.none',
    action: {
      id: 'create',
      label: 'customers.contacts.add',
      icon: 'add',
      run: () => void this.openContact('new'),
      shown: this.mayWrite() && this.contactEditing() === null,
    },
  }));
  protected readonly mayWrite = computed(() => this.auth.hasPermission('customer.write'));
  /** The statement is a customer's money: it takes the right to read invoices as well as customers. */
  protected readonly mayStatement = computed(() => this.auth.hasPermission('invoice.read'));
  /** The customer's « Historique », for a reader of the activity journal. */
  protected readonly mayHistory = computed(() => this.auth.hasPermission('audit.read'));

  /** Null while a new customer is filled in; undefined until the customer asked for has been read. */
  protected readonly current = computed(() => {
    const id = this.id();
    if (id === null) return null;
    const customer = this.facade.customer();
    return customer?.id === id ? customer : undefined;
  });
  /**
   * What « À vérifier » says the customer lacks: each number its preset requires, by the name the preset gives it, or
   * the reason alone when the options naming it are not read yet.
   */
  protected readonly checkItems = computed<readonly CheckItem[]>(() => {
    const customer = this.current();
    if (!customer) return [];
    const labels = new Map(
      (this.facade.options()?.identifiers ?? []).map((identifier) => [
        identifier.key,
        identifier.label,
      ]),
    );
    const named = customer.missingIdentifiers.map((key) => ({
      id: key,
      key: 'check.identifier_named',
      params: { identifier: labels.get(key) ?? key },
    }));
    return named.length > 0
      ? named
      : customer.checkReasons.map((reason) => ({ id: reason, key: `check.reasons.${reason}` }));
  });
  /** The customer kept when this one was merged into it: this one stays only for what was sent or issued to it. */
  protected readonly mergedAway = computed(() => this.current()?.mergedInto ?? null);
  /** A customer merged away is kept as it was, whoever looks at it. */
  protected readonly editable = computed(() => this.mayWrite() && this.mergedAway() === null);
  /**
   * A customer read and not merged away: its defaults, contacts and account are its own. Merged away, they went to
   * the customer kept, and its own address answers with that one's, so its page leaves them to that one's page.
   */
  protected readonly standing = computed(
    () => this.current() != null && this.mergedAway() === null,
  );
  /** What the customer keeps of what is offered no more, by itself: one read again with the same must not draw its form again. */
  private readonly heldChoices = computed(
    () => {
      const current = this.current();
      return current
        ? {
            defaultTaxComponentIds: current.defaultTaxComponentIds,
            withdrawnChoices: withdrawnChoices(this.facade.customFields(), current.customFields),
          }
        : null;
    },
    {
      equal: (a, b) =>
        a?.defaultTaxComponentIds.join() === b?.defaultTaxComponentIds.join() &&
        JSON.stringify(a?.withdrawnChoices) === JSON.stringify(b?.withdrawnChoices),
    },
  );
  protected readonly descriptor = computed(() => {
    const options = this.facade.options();
    return options === null
      ? null
      : customerForm(
          options,
          this.facade.groups(),
          this.facade.customFields(),
          this.facade.unreadParts(),
          this.heldChoices(),
        );
  });
  /** One form per customer: what it offers, and each save here or elsewhere, comes into it. */
  protected readonly form = keptForm({
    id: () => {
      const current = this.current();
      return current === undefined ? null : (current?.id ?? 'new');
    },
    descriptor: this.descriptor,
    values: () => {
      const options = this.facade.options();
      const current = this.current();
      return options === null || current === undefined
        ? null
        : customerValues(current, options, this.facade.customFields());
    },
  });

  /** The saved version the form stands on, and what another person's save changed in it. */
  protected readonly sync = liveRecord({
    kind: 'customer',
    // What its form offers, a new customer's too: the taxes named by the options, the groups and the company's own fields.
    readsAgainOn: ['tax_component', 'customer_group', 'custom_field'],
    id: this.id,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      const id = this.id();
      if (companyId) await this.facade.loadCustomer(companyId, id);
    },
    saved: () => {
      const current = this.current();
      const options = this.facade.options();
      return current && options
        ? customerValues(current, options, this.facade.customFields())
        : null;
    },
    version: () => this.current()?.version ?? null,
  });

  /** What the form holds that the API has not been told yet; the bar beside the title shows it. */
  protected readonly savedValues = computed(() => {
    const current = this.current();
    const options = this.facade.options();
    return current && options ? customerValues(current, options, this.facade.customFields()) : null;
  });
  protected readonly changes = unsavedChanges(this.form, this.savedValues);

  /** The subject of the defaults panel: the customer once it exists. */
  protected readonly defaultsSubject = computed(
    () => {
      const current = this.current();
      return current && this.standing() ? { customerId: current.id } : null;
    },
    { equal: (a, b) => a?.customerId === b?.customerId },
  );

  /** A contact's own actions: editing under the pointer, removing behind "⋮" as everything destructive is. */
  protected readonly contactList = computed<ListDescriptor<ContactRow>>(() => ({
    ...CONTACTS_LIST,
    // A contact opens to be changed: a reader has nothing to open.
    ...(this.mayWrite() ? this.contactAddress : {}),
    actions: [
      {
        id: 'edit',
        label: 'customers.edit',
        icon: 'edit',
        run: (row) => void this.openContact(row),
        disabled: () => this.busy(),
        shown: () => this.mayWrite(),
      },
      {
        id: 'remove',
        label: 'customers.contacts.delete_named',
        labelParams: (row) => ({ name: contactName(row) }),
        icon: 'delete',
        destructive: true,
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps it a day.
        undoable: true,
        run: (row) => void this.removeContact(row),
        disabled: () => this.busy(),
        // Only a writer can take it back, so nobody else is offered a delete its toast could not undo.
        shown: () => this.mayWrite() && this.auth.hasPermission('customer.remove'),
      },
    ],
  }));
  protected readonly contactDescriptor = CONTACT_FORM;
  /** A contact's phone is read by its customer's billing country, as the API reads it; by the company's when none. */
  protected readonly contactPhoneCountry = computed(() => {
    const code = this.current()?.billingAddress.countryCode ?? '';
    return code === '' ? null : code;
  });
  protected readonly contactTestId = (row: ContactRow): string => `contact-${row.email ?? row.id}`;
  /** None open on another customer: followed rather than emptied once drawn, which closed the one the address opens. */
  protected readonly contactEditing = linkedSignal<string, ContactRow | 'new' | null>({
    source: () => `${this.company()?.id ?? ''}/${this.id() ?? ''}`,
    computation: () => null,
  });
  protected readonly contactForm = keptForm({
    id: () => editedId(this.contactEditing()),
    descriptor: () => CONTACT_FORM,
    values: () => {
      const editing = this.contactEditing();
      return contactValues(editing === 'new' ? null : editing);
    },
  });

  /** The saved version the open contact stands on, and what another person's save changed in it. */
  protected readonly contactSync = listRecord({
    kind: 'contact',
    editing: this.contactEditing,
    rows: this.contacts,
    form: this.contactForm,
    reload: async () => {
      const companyId = this.company()?.id;
      const id = this.id();
      if (companyId && id !== null) await this.facade.loadContacts(companyId, id);
    },
    values: contactValues,
    deletedSays: { by: 'customers.contacts.deleted_by', someone: 'customers.errors.contact_gone' },
  });

  /** The tabs drawn, in the page's order; all but the record's wait for the customer. */
  protected readonly tabs = tabOnAddress(
    computed(() => {
      const read = this.current() != null;
      return [
        'record',
        ...(this.standing() ? ['defaults', 'contacts'] : []),
        ...(this.mayStatement() && this.standing() && this.company() !== null ? ['statement'] : []),
        ...(this.mayHistory() && read ? ['history'] : []),
      ];
    }),
  );
  /** The open contact in the page's address, beside the tab it is on. */
  private readonly contactAddress = editorOnAddress({
    // The contacts are this customer's once it is read, and those of the one left until then.
    rows: () => (this.standing() ? this.contacts() : null),
    editing: this.contactEditing,
    open: (row) => (this.mayWrite() ? this.openContact(row) : Promise.resolve(true)),
  });

  constructor() {
    // The same list the bar draws also answers the keyboard, the palette and the "?" sheet (row 45).
    inject(ScreenActions).declare(this.recordActions);
    // The delivery address follows its switch on whichever form is open: a copy of the billing one, or none.
    effect((onCleanup) => {
      const form = this.form();
      const link = form === null ? null : linkShippingToBilling(form);
      onCleanup(() => link?.unsubscribe());
    });
    effect(() => {
      const companyId = this.company()?.id;
      const id = this.id();
      untracked(() => {
        if (companyId) void this.facade.loadCustomer(companyId, id);
      });
    });
    // The open contact follows its own saves (`contactSync`); the list follows every contact added or removed, by a
    // colleague here or by a clerk naming one in a document's « Reçu par », or « Aucun contact » would invite a double.
    inject(LiveChanges).reloadOn(
      ['contact'],
      async () => {
        const companyId = this.company()?.id;
        const id = this.id();
        if (companyId && id !== null) await this.facade.loadContacts(companyId, id);
      },
      this.destroyRef,
    );
  }

  /**
   * What this page offers, declared once (row 45): the bar beside the title draws it, and the keyboard, the Ctrl K
   * palette and the "?" sheet read the same list — so "s" saves here as it does on a document.
   */
  protected readonly recordActions = computed<ScreenAction[]>(() => {
    const busy = this.busy();
    const changes = this.changes();
    const may = this.editable();
    return [
      {
        id: 'save',
        label: 'form.save',
        icon: 'save',
        primary: true,
        shortcut: 's',
        // A save that is always available teaches nothing about whether there is anything to save.
        disabled: busy || changes === 0,
        run: () => this.saveFromBar(),
        shown: may,
      },
      {
        id: 'revert',
        label: 'form.revert',
        disabled: busy,
        run: () => this.revert(),
        shown: may && changes > 0,
      },
      {
        id: 'new-quote',
        label: 'customers.actions.new_quote',
        icon: 'request_quote',
        run: () => void this.newQuote(),
        // A customer switched off is refused on a new quote.
        shown:
          this.standing() &&
          this.current()?.isActive === true &&
          this.auth.hasPermission('quote.write') &&
          this.auth.hasModule('quotes'),
      },
      {
        id: 'delete',
        label: 'records.delete',
        icon: 'delete',
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps it a day. A customer still
        // named by a document is refused, the toast saying by what.
        destructive: true,
        undoable: true,
        disabled: busy,
        run: () => void this.remove(),
        // Deleting is its own permission: a clerk adds and revises customers but leaves removing them to a manager.
        shown: may && this.current() != null && this.auth.hasPermission('customer.remove'),
      },
    ];
  });

  /** Deletes the customer, then leaves its page for the list once it is gone. */
  private async remove(): Promise<void> {
    const companyId = this.company()?.id;
    const customer = this.current();
    if (!companyId || !customer) return;
    const gone = await this.deletes.remove(companyId, 'customer', [
      { id: customer.id, label: `${customer.number} ${customer.name}` },
    ]);
    if (!gone) return;
    this.unsaved.savedAndLeaving();
    await this.router.navigate(['/customers']);
  }

  /** A new quote for this customer, chosen on it as if picked. */
  private async newQuote(): Promise<void> {
    const id = this.id();
    if (id !== null)
      await this.router.navigate(['/quotes/new'], { queryParams: { customerId: id } });
  }

  /** The record's own form, which shows what a save from the bar refused and puts the person on it. */
  private readonly mainForm = viewChild<DescriptorForm>('mainForm');
  private readonly contactEditor = viewChild<DescriptorForm>('contactEditor');

  /** From the bar beside the title, which holds no form of its own. */
  protected saveFromBar(): void {
    const form = this.form();
    if (form === null) return;
    if (form.invalid) {
      const shown = this.mainForm();
      if (shown) this.tabs.onRecord(() => shown.showErrors());
      else form.markAllAsTouched();
      return;
    }
    void this.save(form.getRawValue());
  }

  protected revert(): void {
    const form = this.form();
    if (form !== null) revertToSaved(form, this.savedValues());
  }

  /** What the first save made, which what is typed meanwhile is saved into. */
  private readonly firstSave = new FirstSave<CustomerRow>(this.form, this.sync);

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const options = this.facade.options();
    if (!companyId || options === null || this.busy()) return;
    // A new customer's custom fields are unknown while unread, a required one among them: nothing is created blind.
    if (this.id() === null && this.facade.customFieldsUnread()) {
      this.feedback.failure('unread.create_held');
      return;
    }
    const sent = this.sync.sending();
    const typed = customerInput(values, options, this.facade.customFields());
    // With its fields unread the form drew none: what the customer holds goes back as read, as a field left out is emptied.
    const kept = this.facade.customFieldsUnread()
      ? this.facade.customer()?.customFields
      : undefined;
    const input = kept === undefined ? typed : { ...typed, customFields: { ...kept } };
    const id = this.id();
    // Read before the question: a save made by another person while it is open is refused, never written over.
    const version = this.sync.version();
    if (id === null) {
      const created = await this.firstSave.keep(
        () => this.facade.createCustomer(companyId, input),
        (made) => this.facade.reviseCustomer(companyId, made.id, input, made.version),
      );
      if (created !== null) {
        // Its next step, to whoever may take it; one created switched off is refused on an invoice.
        const next =
          created.isActive &&
          this.auth.hasModule('invoices') &&
          this.auth.hasPermission('invoice.write')
            ? {
                key: 'customers.suggest.invoice',
                run: () =>
                  void this.router.navigate(['/invoices/new'], {
                    queryParams: { billTo: created.id },
                  }),
              }
            : undefined;
        this.feedback.success('customers.saved', {}, next);
        if (this.firstSave.typedMeanwhile(sent)) {
          this.saveFromBar();
          return;
        }
        // It exists now: going to it is not leaving unsaved work, though the form still holds what was
        // typed and the record holds what the API answered (row 45's leave guard, 2026-09-20).
        this.unsaved.savedAndLeaving();
        await this.router.navigate(['/customers', created.id], { replaceUrl: true });
      } else {
        this.showRefused();
      }
    } else if (
      // A new tax regime reaches the customer's drafts still to be issued: they are counted, and the person decides.
      this.regimeChanges(input.taxRegime) &&
      !(await this.reach.confirmed(
        'customer_regime',
        () => this.reachApi.ofCustomerRegime(companyId, id, input.taxRegime),
        () => this.id() === id && !this.destroyRef.destroyed,
      ))
    ) {
      return;
    } else if ((await this.facade.reviseCustomer(companyId, id, input, version)) !== null) {
      const form = this.form();
      if (form !== null) this.sync.savedHere(form, sent);
      this.feedback.success('customers.saved');
    } else if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine')
        this.feedback.success('customers.saved');
    } else {
      this.showRefused();
    }
  }

  /** Whether the save moves the customer to another regime, which asks first; a save keeping it waits on nothing. */
  private regimeChanges(regime: string): boolean {
    const saved = this.facade.customer()?.taxRegime;
    return saved !== undefined && saved !== regime;
  }

  /** Each field the API refused said on that field; the line above the form stays for what it says as a whole. */
  private showRefused(): void {
    const refused = this.facade.refusals();
    if (refused.length > 0) this.tabs.onRecord(() => this.mainForm()?.showRefused(refused));
  }

  protected openContact(target: ContactRow | 'new'): Promise<boolean> {
    return this.contactSync.leaving(() => {
      this.facade.clearError();
      this.contactEditing.set(target);
    });
  }

  protected cancelContact(): void {
    this.contactEditing.set(null);
    this.facade.clearError();
  }

  protected async saveContact(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    const editing = this.contactEditing();
    if (!companyId || id === null || editing === null || this.busy()) return;
    const sent = this.contactSync.sending();
    const input = contactInput(values);
    const accepted =
      editing === 'new'
        ? await this.facade.addContact(companyId, id, input)
        : await this.facade.reviseContact(
            companyId,
            id,
            editing.id,
            input,
            this.contactSync.version(),
          );
    if (accepted) {
      this.contactSync.closeSaved(this.contactForm(), sent, () => this.contactEditing.set(null));
      this.feedback.success('customers.contacts.saved');
    } else if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.contactSync.savedElsewhere(sent)) === 'mine') {
        this.contactSync.closeSaved(this.contactForm(), null, () => this.contactEditing.set(null));
        this.feedback.success('customers.contacts.saved');
      }
    } else {
      const refused = this.facade.refusals();
      if (refused.length > 0) this.contactEditor()?.showRefused(refused);
    }
  }

  protected async removeContact(row: ContactRow): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.id();
    if (!companyId || id === null || this.busy()) return;
    // The list follows through `reloadOn(['contact'])`, which hears this tab's own delete and its « Annuler ».
    const gone = await this.deletes.remove(companyId, 'contact', [
      { id: row.id, label: contactName(row) },
    ]);
    // Its editor goes with it: a save from there would be refused, the contact being no more.
    const editing = this.contactEditing();
    if (gone && editing !== null && editing !== 'new' && editing.id === row.id) {
      this.cancelContact();
    }
  }

  /** « Réessayer », offered only after a read failed: read again as on opening, an open record merged into its form. */
  protected readAgain(): void {
    if (this.current() !== null) {
      void this.sync.readAgain();
      return;
    }
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadCustomer(companyId, this.id());
  }
}

/** A contact as its toast, its menu and « Récemment supprimés » name it. */
function contactName(row: ContactRow): string {
  return [row.firstName, row.lastName].filter((part) => part !== null).join(' ');
}
