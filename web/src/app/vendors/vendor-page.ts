// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  input,
  untracked,
  viewChild,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatTabsModule } from '@angular/material/tabs';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { FirstSave } from '../shared/form/kept/first-save';
import { liveRecord } from '../shared/form/live-record';
import { RecordChanged } from '../shared/form/record-changed';
import { keptForm } from '../shared/form/kept/kept-form';
import type { FormValues } from '../shared/form/form-types';
import { vendorForm, vendorInput, vendorValues } from './vendor-forms';
import { VendorsFacade } from './vendors-facade';
import type { VendorRow } from './vendors-types';
import { Feedback } from '../shared/feedback/feedback';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { revertToSaved, unsavedChanges } from '../shared/form/dirty-count';
import { ScreenActions } from '../shared/actions/screen-actions';
import type { ScreenAction } from '../shared/actions/screen-action';
import { RecordBar } from '../shared/form/record-bar';
import { PURCHASES_MODULE } from '../purchases/purchases-nav';
import { RecordDeletes } from '../shared/records/record-deletes';
import { CheckPanel, type CheckItem } from '../shared/check/check-panel';
import { VendorPurchasesSection } from './vendor-purchases';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { tabOnAddress } from '../shared/ui/tab-address';
import { ReadFailed } from '../shared/feedback/read-failed';
import { RefusalPipe } from '../shared/errors/refusal-pipe';

/** One vendor: a new one to fill in, or an existing one to revise or deactivate. */

@Component({
  selector: 'app-vendor-page',
  imports: [
    RefusalPipe,
    ReadFailed,
    StickyHeaderSize,
    MatButtonModule,
    MatCardModule,
    MatTabsModule,
    RouterLink,
    TranslatePipe,
    DescriptorForm,
    RecordBar,
    RecordChanged,
    CheckPanel,
    VendorPurchasesSection,
  ],
  templateUrl: './vendor-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class VendorPage {
  private readonly facade = inject(VendorsFacade);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly feedback = inject(Feedback);
  private readonly auth = inject(AuthFacade);
  private readonly router = inject(Router);
  private readonly deletes = inject(RecordDeletes);

  /** Bound from the route parameter by withComponentInputBinding(); absent on `vendors/new`. */
  readonly vendorId = input<string | undefined>(undefined);

  protected readonly id = computed(() => this.vendorId() ?? null);
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly readFailed = this.facade.readFailed;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly mayWrite = computed(() => this.auth.hasPermission('vendor.write'));
  protected readonly mayRemove = computed(() => this.auth.hasPermission('vendor.remove'));
  /** « Achats » shows what each line cost: it takes the right to read costs, as the API does. */
  protected readonly mayReadCost = computed(() => this.auth.hasPermission('product.cost.read'));

  /** Null while a new vendor is filled in; undefined until the vendor asked for has been read. */
  protected readonly current = computed(() => {
    const id = this.id();
    if (id === null) return null;
    const vendor = this.facade.vendor();
    return vendor?.id === id ? vendor : undefined;
  });
  /** The vendor kept when this one was merged into it: this one stays only for what already names it. */
  protected readonly mergedAway = computed(() => this.current()?.mergedInto ?? null);
  /** The tabs drawn, in the page's order. */
  protected readonly tabs = tabOnAddress(
    computed(() => [
      'record',
      ...(this.mayReadCost() &&
      this.mergedAway() === null &&
      this.current() != null &&
      this.company() !== null
        ? ['purchases']
        : []),
    ]),
  );
  /** A vendor merged away is kept as it was, whoever looks at it. */
  protected readonly editable = computed(() => this.mayWrite() && this.mergedAway() === null);
  protected readonly descriptor = computed(() => {
    const options = this.facade.options();
    return options === null
      ? null
      : vendorForm(
          options,
          this.current()?.defaultExpenseCategoryId ?? null,
          this.current()?.nameDoubtful === true,
        );
  });
  /** What « À vérifier » says the vendor lacks, each as the panel above the form names it. */
  protected readonly checkItems = computed<readonly CheckItem[]>(
    () => this.current()?.checkReasons.map((id) => ({ id, key: `check.reasons.${id}` })) ?? [],
  );
  /** One form per vendor: what it offers, and each save here or elsewhere, comes into it. */
  protected readonly form = keptForm({
    id: () => {
      const current = this.current();
      return current === undefined ? null : (current?.id ?? 'new');
    },
    descriptor: this.descriptor,
    values: () => {
      const options = this.facade.options();
      const current = this.current();
      return options === null || current === undefined ? null : vendorValues(current, options);
    },
  });

  /** The saved version the form stands on, and what another person's save changed in it. */
  protected readonly sync = liveRecord({
    kind: 'vendor',
    id: this.id,
    // It offers the expense categories, on a new vendor too.
    readsAgainOn: ['expense_category'],
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      const id = this.id();
      if (companyId) await this.facade.loadVendor(companyId, id);
    },
    saved: () => {
      const current = this.current();
      const options = this.facade.options();
      return current && options ? vendorValues(current, options) : null;
    },
    version: () => this.current()?.version ?? null,
  });

  /** What the form holds that the API has not been told yet; the bar beside the title shows it. */
  protected readonly savedValues = computed(() => {
    const current = this.current();
    const options = this.facade.options();
    return current && options ? vendorValues(current, options) : null;
  });
  protected readonly changes = unsavedChanges(this.form, this.savedValues);

  constructor() {
    // The same list the bar draws also answers the keyboard, the palette and the "?" sheet (row 45).
    inject(ScreenActions).declare(this.recordActions);
    effect(() => {
      const companyId = this.company()?.id;
      const id = this.id();
      untracked(() => {
        if (companyId) {
          void this.facade.loadVendor(companyId, id);
        }
      });
    });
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
        id: 'new-purchase',
        label: 'nav.new_purchase',
        icon: 'shopping_cart',
        run: () => void this.orderFrom(),
        // An order names an active vendor only, for whoever may write orders while the company buys through them.
        shown:
          this.current()?.isActive === true &&
          this.auth.hasModule(PURCHASES_MODULE) &&
          this.auth.hasPermission('purchase.write'),
      },
      {
        id: 'delete',
        label: 'records.delete',
        icon: 'delete',
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps it a day. A vendor something
        // still names is refused whole, the toast saying what names it.
        destructive: true,
        undoable: true,
        disabled: busy,
        run: () => void this.remove(),
        shown: may && this.current() != null && this.mayRemove(),
      },
    ];
  });

  private async remove(): Promise<void> {
    const companyId = this.company()?.id;
    const vendor = this.current();
    if (!companyId || !vendor) return;
    const gone = await this.deletes.remove(companyId, 'vendor', [
      { id: vendor.id, label: `${vendor.number} ${vendor.name}` },
    ]);
    if (!gone) return;
    // What was typed went with it: leaving is not abandoning unsaved work.
    this.unsaved.savedAndLeaving();
    await this.router.navigate(['/vendors']);
  }

  /** A new order to this vendor, the vendor already named in its header. */
  private async orderFrom(): Promise<void> {
    const id = this.current()?.id;
    if (id) await this.router.navigate(['/purchases/new'], { queryParams: { vendorId: id } });
  }

  /** The record's own form, which shows what a save from the bar refused and puts the person on it. */
  private readonly mainForm = viewChild<DescriptorForm>('mainForm');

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
  private readonly firstSave = new FirstSave<VendorRow>(this.form, this.sync);

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const options = this.facade.options();
    if (!companyId || options === null || this.busy()) return;
    const sent = this.sync.sending();
    const input = vendorInput(values, options, this.current()?.defaultExpenseCategoryId ?? null);
    const id = this.id();
    if (id === null) {
      const created = await this.firstSave.keep(
        () => this.facade.createVendor(companyId, input),
        (made) => this.facade.reviseVendor(companyId, made.id, input, made.version),
      );
      if (created !== null) {
        this.feedback.success('vendors.saved');
        if (this.firstSave.typedMeanwhile(sent)) {
          this.saveFromBar();
          return;
        }
        // It exists now: going to it is not leaving unsaved work, though the form still holds what was
        // typed and the record holds what the API answered (row 45's leave guard, 2026-09-20).
        this.unsaved.savedAndLeaving();
        await this.router.navigate(['/vendors', created.id], { replaceUrl: true });
      } else {
        this.showRefused();
      }
    } else if (
      (await this.facade.reviseVendor(companyId, id, input, this.sync.version())) !== null
    ) {
      const form = this.form();
      if (form !== null) this.sync.savedHere(form, sent);
      this.feedback.success('vendors.saved');
    } else if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine') this.feedback.success('vendors.saved');
    } else {
      this.showRefused();
    }
  }

  /** Each field the API refused said on that field; the line above the form stays for what it says as a whole. */
  private showRefused(): void {
    const refused = this.facade.refusals();
    if (refused.length > 0) this.tabs.onRecord(() => this.mainForm()?.showRefused(refused));
  }

  /** « Réessayer », offered only after a read failed: read again as on opening, an open record merged into its form. */
  protected readAgain(): void {
    if (this.current() !== null) {
      void this.sync.readAgain();
      return;
    }
    const companyId = this.company()?.id;
    if (companyId) void this.facade.loadVendor(companyId, this.id());
  }
}
