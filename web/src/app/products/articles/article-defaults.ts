// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  input,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { LatestRequest } from '../../shared/feedback/request-state';
import { saidOfTheOneLeft } from '../../shared/feedback/undone-elsewhere';
import { resetTakenBack } from '../../shared/settings/reset-taken-back';
import { AuthFacade } from '../../auth/auth-facade';
import type { ScreenAction } from '../../shared/actions/screen-action';
import { DescriptorForm } from '../../shared/form/descriptor-form';
import { revertToSaved, unsavedChanges } from '../../shared/form/dirty-count';
import { RecordBar } from '../../shared/form/record-bar';
import { liveRecord } from '../../shared/form/live-record';
import { LiveChanges } from '../../shared/realtime/live-changes';
import { RecordChanged } from '../../shared/form/record-changed';
import { keptForm } from '../../shared/form/kept/kept-form';
import type { FormValues } from '../../shared/form/form-types';
import {
  changedSettingsAt,
  overridesAt,
  fieldIdOf,
  settingsForm,
  settingsValues,
  versioned,
  versionsAt,
} from '../../shared/settings/setting-forms';
import type { ArticleSubject, SettingChain } from '../../shared/settings/settings-types';
import { articleLevelOf, ArticleSettings } from './article-settings-facade';
import { Feedback } from '../../shared/feedback/feedback';
import type { FieldRefusal } from '../../shared/form/field-refusals';
import { SettingRefusalLines } from '../../shared/settings/setting-refusal-lines';
import { FiscalFacade } from '../../fiscal/fiscal-facade';
import { withUnitChoice } from '../../settings/settings-forms';
import { readFailureOf } from '../../shared/errors/unknown-refusal';
import { RefusalPipe } from '../../shared/errors/refusal-pipe';
import { ReadFailed } from '../../shared/feedback/read-failed';

const ARTICLE_CHAINS: readonly SettingChain[] = ['articles'];

/**
 * A product's, a product category's or an establishment's defaults: the articles chain at its own level, each field starting at what the
 * level above says, saved only where it was changed, with the values set here listed for a reset.
 */
@Component({
  selector: 'app-article-defaults',
  imports: [
    ReadFailed,
    RefusalPipe,
    MatButtonModule,
    TranslatePipe,
    DescriptorForm,
    RecordBar,
    RecordChanged,
    SettingRefusalLines,
  ],
  templateUrl: './article-defaults.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ArticleDefaults {
  private readonly settings = inject(ArticleSettings);
  private readonly feedback = inject(Feedback);
  private readonly translate = inject(TranslateService);
  private readonly auth = inject(AuthFacade);
  private readonly destroyRef = inject(DestroyRef);
  /** The reading of the subject shown last: an earlier subject's end neither shows the form nor builds it again. */
  private readonly readings = new LatestRequest();
  private readonly fiscal = inject(FiscalFacade);

  readonly subject = input.required<ArticleSubject>();

  protected readonly busy = this.settings.busy;
  protected readonly error = this.settings.error;
  protected readonly readFailed = this.settings.readFailed;
  protected readonly rows = this.settings.rows;
  /** The settings the last save refused that no field of the form carries, named in the card's line. */
  protected readonly unplaced = signal<readonly FieldRefusal[]>([]);
  protected readonly companyId = computed(() => this.auth.me()?.company?.id ?? null);
  protected readonly level = computed(() => articleLevelOf(this.subject()));
  protected readonly intro = computed(() =>
    'productId' in this.subject()
      ? 'products.defaults.intro_product'
      : 'establishmentId' in this.subject()
        ? 'products.defaults.intro_establishment'
        : 'roleId' in this.subject()
          ? 'company.roles.defaults_intro'
          : 'products.defaults.intro_category',
  );
  protected readonly writable = computed(() =>
    this.settings.rows().some((row) => row.writableLevels.includes(this.level())),
  );
  protected readonly descriptor = computed(() =>
    withUnitChoice(
      settingsForm(this.settings.rows(), {
        id: 'article-defaults',
        level: this.level(),
        chains: ARTICLE_CHAINS,
        readOnly: !this.writable(),
      }),
      this.fiscal.units(),
      settingsValues(this.settings.rows(), this.level()),
    ),
  );
  /** Why the units could not be read, where the form holds the default unit they are chosen for. */
  protected readonly unitsUnread = computed(() =>
    this.fiscal.readFailed() && this.ready() && this.holdsUnit()
      ? readFailureOf(this.fiscal.error())
      : null,
  );
  /** The subject by what it names: a record read again hands over a new object naming the same one. */
  private readonly subjectKey = computed(
    () => `${this.companyId()}|${JSON.stringify(this.subject())}`,
  );
  /** The subject whose chain is read. */
  private readonly loaded = signal('');
  /**
   * Whether the chain and the units are both read. The form waits for them: drawn before the units, the default unit is
   * a code field that turns into a choice under the person's hand.
   */
  protected readonly ready = computed(() => this.loaded() === this.subjectKey());
  /** One form per subject, from the moment its chain is read: each save here or elsewhere comes into it. */
  protected readonly form = keptForm({
    id: this.loaded,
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
      const companyId = this.companyId();
      if (companyId) await this.settings.load(companyId, this.subject());
    },
    saved: () => this.values(),
    version: () => versionsAt(this.settings.rows(), this.level()),
  });
  private readonly savedValues = computed(() => this.values());
  /** What is typed and not saved, which the bar shows and leaving the page asks about. */
  readonly changes = unsavedChanges(this.form, this.savedValues);
  private readonly shownForm = viewChild(DescriptorForm);
  /**
   * Saving and going back from the bar beside the tab's title. Handed to the bar alone, not declared to the page:
   * the record's own save already answers the page's shortcut, and one key cannot save two forms.
   */
  protected readonly recordActions = computed<ScreenAction[]>(() => {
    const busy = this.busy();
    const changes = this.changes();
    return [
      {
        id: 'save',
        label: 'form.save',
        icon: 'save',
        primary: true,
        disabled: busy || changes === 0,
        run: () => this.saveFromBar(),
      },
      {
        id: 'revert',
        label: 'form.revert',
        disabled: busy,
        run: () => revertToSaved(this.form(), this.savedValues()),
        shown: changes > 0,
      },
    ];
  });
  protected readonly overrides = computed(() =>
    overridesAt(this.settings.rows(), this.level(), !this.writable()),
  );

  constructor() {
    inject(LiveChanges).reloadOn(['unit'], () => this.readUnits(), inject(DestroyRef));
    effect(() => {
      const key = this.subjectKey();
      untracked(() => {
        // Another subject's rows can describe the same fields: its form starts once they are read.
        void this.read().then(() => {
          if (key === this.subjectKey()) this.loaded.set(key);
        });
      });
    });
  }

  private async read(): Promise<void> {
    const companyId = this.companyId();
    if (!companyId) return;
    await Promise.all([this.settings.load(companyId, this.subject()), this.readUnits()]);
  }

  private holdsUnit(): boolean {
    const unit = fieldIdOf('article.default_unit');
    return this.descriptor().sections.some((s) => s.fields.some((field) => field.id === unit));
  }

  /** The units name the default unit's choices; without them the field stays the code it is held as. */
  protected async readUnits(): Promise<void> {
    const companyId = this.companyId();
    if (companyId && this.auth.hasPermission('fiscal.read')) await this.fiscal.loadUnits(companyId);
  }

  /** The chain's values at this form's level, for the fields it shows. */
  private values(): FormValues {
    const descriptor = this.descriptor();
    const shown = new Set(descriptor.sections.flatMap((s) => s.fields.map((field) => field.id)));
    const values = Object.entries(settingsValues(this.settings.rows(), this.level()));
    return Object.fromEntries(values.filter(([id]) => shown.has(id)));
  }

  /** The bar's save goes through the form's own submit: an invalid field is shown where it is. */
  private saveFromBar(): void {
    this.shownForm()?.submit();
  }

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.busy()) return;
    const sent = this.sync.sending();
    const changes = versioned(
      changedSettingsAt(this.settings.rows(), values, this.level()),
      this.sync.version(),
    );
    this.unplaced.set([]);
    if (changes.length === 0 || (await this.settings.save(companyId, this.subject(), changes))) {
      this.sync.savedHere(this.form(), sent);
      this.feedback.success('products.defaults.saved');
    } else if (this.settings.error() === 'record_changed') {
      this.settings.clearError();
      if ((await this.sync.savedElsewhere(sent)) === 'mine')
        this.feedback.success('products.defaults.saved');
    } else {
      // Each refused setting under its own field; what no field here shows is named in the card's line.
      const refused = this.settings.refusals();
      this.unplaced.set(this.shownForm()?.showRefused(refused) ?? refused);
    }
  }

  protected async reset(key: string): Promise<void> {
    const companyId = this.companyId();
    if (!companyId || this.busy()) return;
    const subject = this.subject();
    const shown = () => !this.destroyRef.destroyed && sameSubject(subject, this.subject());
    await resetTakenBack(this.feedback, this.translate, {
      key,
      level: this.level(),
      rows: () => this.settings.rows(),
      rowsToUndo: () => this.settings.rowsOf(companyId, subject),
      reset: () => this.settings.reset(companyId, subject, key),
      save: (changes) => this.settings.save(companyId, subject, changes),
      // The value given up leaves the form, unless it shows another subject's by now.
      written: () => {
        if (shown()) this.sync.savedField(this.form(), fieldIdOf(key));
      },
      // A value saved since is said the same way on this screen, whose line has no words for it.
      undoRefused: () => {
        if (!shown() || this.settings.error() === 'record_changed') {
          saidOfTheOneLeft(this.feedback, 'products.defaults.errors', this.settings);
        }
      },
    });
  }

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    const key = this.subjectKey();
    void this.read().then(() => {
      if (key === this.subjectKey()) this.sync.takeOwn(this.form(), this.values());
    });
  }
}

/** Whether two subjects name the same one: the page hands a new object each time it draws. */
function sameSubject(one: ArticleSubject, other: ArticleSubject): boolean {
  return JSON.stringify(one) === JSON.stringify(other);
}
