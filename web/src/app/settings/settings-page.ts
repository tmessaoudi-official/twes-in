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
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { revertToSaved, unsavedChanges } from '../shared/form/dirty-count';
import { RecordBar } from '../shared/form/record-bar';
import { ScreenActions } from '../shared/actions/screen-actions';
import type { ScreenAction } from '../shared/actions/screen-action';
import { liveRecord } from '../shared/form/live-record';
import { LiveChanges } from '../shared/realtime/live-changes';
import { RecordChanged } from '../shared/form/record-changed';
import { keptForm } from '../shared/form/kept/kept-form';
import type { FormValues } from '../shared/form/form-types';
import { CompanySettings } from './company-settings-facade';
import {
  changedSettings,
  companyOverrides,
  companySettingsForm,
  companySettingsValues,
  withTaxChoice,
  withUnitChoice,
} from './settings-forms';
import { FiscalFacade } from '../fiscal/fiscal-facade';
import { fieldIdOf, versioned, versionsAt } from '../shared/settings/setting-forms';
import { resetTakenBack } from '../shared/settings/reset-taken-back';
import { Feedback } from '../shared/feedback/feedback';
import { saidOfTheOneLeft } from '../shared/feedback/undone-elsewhere';
import { ThemeFacade } from '../shared/theme/theme-facade';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { SettingRefusalLines } from '../shared/settings/setting-refusal-lines';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { readFailureOf } from '../shared/errors/unknown-refusal';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { ReadFailed } from '../shared/feedback/read-failed';

/** A planned module's settings, said in words: what a company will be able to set once it ships. */
export interface PlannedSetting {
  /** The planned module's key in the API's catalogue; the card shows only while the catalogue lists it. */
  readonly module: string;
  /** A translation key: one sentence naming what will be configurable. */
  readonly label: string;
}

/**
 * The planned modules that will have settings, in the menu's order (docs/SPEC.md § 7, 2026-09-26 10:08 and 18:17,
 * row 150): each is one « Bientôt » card, with no field and no default that would read as already chosen. A module
 * that ships takes its card away and brings its real section with it.
 */
export const PLANNED_SETTINGS: readonly PlannedSetting[] = [
  { module: 'mailing', label: 'coming.mailing.settings' },
  { module: 'whatsapp', label: 'coming.whatsapp.settings' },
  { module: 'portal', label: 'coming.portal.settings' },
  { module: 'register', label: 'coming.register.settings' },
  { module: 'declarations', label: 'coming.declarations.settings' },
  { module: 'einvoicing', label: 'coming.einvoicing.settings' },
  { module: 'currencies', label: 'coming.currencies.settings' },
  { module: 'zakat', label: 'coming.zakat.settings' },
];

/** The one generic settings page: the company's defaults, rendered by type from the definitions the API returns. */
@Component({
  selector: 'app-settings-page',
  imports: [
    ReadFailed,
    RefusalPipe,
    StickyHeaderSize,
    MatButtonModule,
    MatCardModule,
    RouterLink,
    TranslatePipe,
    DescriptorForm,
    RecordBar,
    RecordChanged,
    SettingRefusalLines,
  ],
  templateUrl: './settings-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SettingsPage implements OnInit {
  private readonly settings = inject(CompanySettings);
  private readonly feedback = inject(Feedback);
  private readonly destroyRef = inject(DestroyRef);
  private readonly translate = inject(TranslateService);
  private readonly auth = inject(AuthFacade);
  private readonly theme = inject(ThemeFacade);
  private readonly fiscal = inject(FiscalFacade);

  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly mayManage = computed(() => this.auth.hasPermission('company.settings'));
  protected readonly busy = this.settings.busy;
  protected readonly error = this.settings.error;
  /** Why the units or the taxes its fields choose among could not be read, once the fields are drawn. */
  protected readonly choicesUnread = computed(() =>
    this.fiscal.readFailed() && this.descriptor().sections.length > 0
      ? readFailureOf(this.fiscal.error())
      : null,
  );
  protected readonly readFailed = this.settings.readFailed;
  protected readonly rows = this.settings.rows;
  /** The settings the last save refused that no field of the form carries, named in the page's line. */
  protected readonly unplaced = signal<readonly FieldRefusal[]>([]);
  protected readonly descriptor = computed(() => {
    const form = companySettingsForm(this.settings.rows());
    const held = this.values();
    return withTaxChoice(
      withUnitChoice(form, this.fiscal.units(), held),
      this.fiscal.taxes(),
      held,
    );
  });
  /** One form from the moment the chain is read: what it offers, and each save here or elsewhere, comes into it. */
  protected readonly form = keptForm({
    id: () => (this.settings.rows().length === 0 ? 'unread' : 'read'),
    descriptor: this.descriptor,
    values: () => this.values(),
  });
  /** The saved chain the form stands on, and what another person's save changed in it. */
  protected readonly sync = liveRecord({
    kind: 'setting',
    id: () => null,
    // A setting is saved under its own row: any setting of the company may be one this form shows.
    matches: () => true,
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      if (companyId) await this.settings.load(companyId);
    },
    saved: () => this.values(),
    version: () => versionsAt(this.settings.rows(), 'company'),
  });
  /** The chain's values as last saved, which what is typed is counted against. */
  private readonly savedValues = computed(() => companySettingsValues(this.settings.rows()));
  /**
   * What is typed and not saved, counted beside the title where the eye is: the save sat below every section of a
   * long page, and a reload took what was typed with no question asked.
   */
  protected readonly changes = unsavedChanges(this.form, this.savedValues);
  private readonly shownForm = viewChild(DescriptorForm);
  /** What the bar beside the title offers, which the keyboard and the Ctrl K palette read too. */
  protected readonly recordActions = computed<ScreenAction[]>(() => {
    const busy = this.busy();
    const changes = this.changes();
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
        shown: this.mayManage(),
      },
      {
        id: 'revert',
        label: 'form.revert',
        disabled: busy,
        run: () => revertToSaved(this.form(), this.savedValues()),
        shown: this.mayManage() && changes > 0,
      },
    ];
  });
  protected readonly overrides = computed(() => companyOverrides(this.settings.rows()));
  /** The planned modules' settings the API still lists as planned, while the person shows what is coming. */
  protected readonly comingSettings = computed(() => {
    if (!this.theme.showComing()) return [];
    const planned = new Set((this.auth.me()?.plannedModules ?? []).map((each) => each.key));
    return PLANNED_SETTINGS.filter((setting) => planned.has(setting.module));
  });

  constructor() {
    inject(ScreenActions).declare(this.recordActions);
    inject(LiveChanges).reloadOn(
      ['unit', 'tax_component'],
      () => this.readFiscal(),
      this.destroyRef,
    );
  }

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (!companyId || !this.mayManage()) return;
    void Promise.all([this.settings.load(companyId), this.readFiscal()]).then(() =>
      this.sync.takeOwn(this.form(), this.values()),
    );
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId && this.mayManage()) {
      await Promise.all([this.settings.load(companyId), this.readFiscal()]);
    }
  }

  /**
   * The units name the default unit's choices, the taxes a late fee's; without them each stays the code it is held as,
   * and nothing else is offered.
   */
  protected async readFiscal(): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || !this.mayManage() || !this.auth.hasPermission('fiscal.read')) return;
    await Promise.all([this.fiscal.loadUnits(companyId), this.fiscal.loadTaxes(companyId)]);
  }

  /** The chain's values at this form's level, for the fields it shows. */
  private values(): FormValues {
    return companySettingsValues(this.settings.rows());
  }

  /** The bar's save: an invalid field is shown where it is, as the form's own submit does. */
  private saveFromBar(): void {
    this.shownForm()?.submit();
  }

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    const sent = this.sync.sending();
    const changes = versioned(changedSettings(this.settings.rows(), values), this.sync.version());
    this.unplaced.set([]);
    if (changes.length === 0 || (await this.settings.save(companyId, changes))) {
      this.sync.savedHere(this.form(), sent);
      this.feedback.success('settings.saved');
    } else if (this.settings.error() === 'record_changed') {
      this.settings.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine')
        this.feedback.success('settings.saved');
    } else {
      // Each refused setting under its own field; what no field here shows is named in the page's line.
      const refused = this.settings.refusals();
      this.unplaced.set(this.shownForm()?.showRefused(refused) ?? refused);
    }
  }

  protected async reset(key: string): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    await resetTakenBack(this.feedback, this.translate, {
      key,
      level: 'company',
      rows: () => this.settings.rows(),
      reset: () => this.settings.reset(companyId, key),
      save: (changes) => this.settings.save(companyId, changes),
      written: () => this.sync.savedField(this.form(), fieldIdOf(key)),
      // The toast outlived the page, whose line would have said it.
      undoRefused: () => {
        if (this.destroyRef.destroyed)
          saidOfTheOneLeft(this.feedback, 'settings.errors', this.settings);
      },
    });
  }
}
