// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  OnInit,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { companyLogoUrl } from './company-api';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { liveRecord } from '../shared/form/live-record';
import { LiveChanges } from '../shared/realtime/live-changes';
import { RecordChanged } from '../shared/form/record-changed';
import { buildFormGroup, type FieldError } from '../shared/form/form-builder';
import { FormStep } from '../shared/form/form-step';
import { RefusalFigures } from '../shared/form/refusal-figures';
import type { FormValues } from '../shared/form/form-types';
import { profileChanges, profileForm, profileValues } from './company-profile-form';
import { CompanyProfileFacade } from './company-profile-facade';
import { Feedback } from '../shared/feedback/feedback';
import { FileRemovals } from '../shared/records/file-removals';
import { revertToSaved, unsavedChanges } from '../shared/form/dirty-count';
import { ScreenActions } from '../shared/actions/screen-actions';
import type { ScreenAction } from '../shared/actions/screen-action';
import { RecordBar } from '../shared/form/record-bar';
import { CompanyClosing } from './closing/company-closing';
import { FileDrop } from '../shared/form/file-drop';
import { LOGO_MAX_BYTES } from '../shared/form/file-limits';
import { CheckPanel, type CheckItem } from '../shared/check/check-panel';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { ReadFailed } from '../shared/feedback/read-failed';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { ChangeReach } from '../shared/change-reach/change-reach';
import { ChangeReachApi } from '../shared/change-reach/change-reach-api';

/** What the company's documents say about it, revised by whoever holds the settings permission. */
@Component({
  selector: 'app-company-profile-page',
  imports: [
    RefusalPipe,
    ReadFailed,
    StickyHeaderSize,
    CheckPanel,
    FileDrop,
    MatButtonModule,
    MatCardModule,
    TranslatePipe,
    DescriptorForm,
    RecordBar,
    CompanyClosing,
    RecordChanged,
  ],
  templateUrl: './company-profile-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CompanyProfilePage implements OnInit {
  protected readonly maxBytes = LOGO_MAX_BYTES;
  private readonly facade = inject(CompanyProfileFacade);
  private readonly words = new FormStep(inject(TranslateService), inject(RefusalFigures));
  /** What the API refused of the picture last sent, in its words, said where the logo is chosen until one is kept. */
  protected readonly logoRefused = computed((): FieldError | null => {
    const refusal = this.facade.logoRefusal();
    return refusal === null ? null : this.words.wordsOf(refusal);
  });
  private readonly feedback = inject(Feedback);
  private readonly fileRemovals = inject(FileRemovals);
  private readonly auth = inject(AuthFacade);
  private readonly destroyRef = inject(DestroyRef);
  private readonly reach = inject(ChangeReach);
  private readonly reachApi = inject(ChangeReachApi);

  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly mayManage = computed(() => this.auth.hasPermission('company.settings'));
  /** What today's rules refuse of the contact the company keeps from before them, until it is changed in the form below. */
  protected readonly contactChecks = computed<readonly CheckItem[]>(() =>
    (this.facade.profile()?.contactsToCheck ?? []).map((field) => ({
      id: field,
      key: `check.reasons.kept_${field}`,
    })),
  );
  /** Held while the reach of a new regime is asked too, so a save pressed twice is sent once. */
  protected readonly busy = computed(() => this.facade.busy() || this.reach.asking());
  /** Where the logo is read, or null while the company has none. */
  protected readonly logoUrl = computed(() => {
    const companyId = this.company()?.id;
    const version = this.facade.profile()?.logoVersion;
    return companyId && version ? companyLogoUrl(companyId, version) : null;
  });
  protected readonly error = this.facade.error;
  protected readonly readFailed = this.facade.readFailed;
  protected readonly descriptor = computed(() => {
    const profile = this.facade.profile();
    return profile ? profileForm(profile) : null;
  });
  /** Bumped when this tab saved, so the form shows what the API kept, normalised. */
  private readonly revision = signal(0);
  /**
   * What the form is of: the fields shown. Reading the profile again yields new objects with the same content, and
   * must not rebuild the form over what is being typed; another person's save is merged into it instead.
   */
  private readonly formKey = computed(() => {
    const descriptor = this.descriptor();
    return descriptor === null ? null : `${this.revision()}|${JSON.stringify(descriptor)}`;
  });
  protected readonly form = computed(() => {
    if (this.formKey() === null) return null;
    return untracked(() => {
      const profile = this.facade.profile();
      const descriptor = this.descriptor();
      return profile && descriptor ? buildFormGroup(descriptor, profileValues(profile)) : null;
    });
  });
  /** The saved profile the form stands on, and what another person's save changed in it. */
  protected readonly sync = liveRecord({
    kind: 'company',
    id: computed(() => this.company()?.id ?? null),
    form: this.form,
    reload: async () => {
      const companyId = this.company()?.id;
      if (companyId) await this.facade.load(companyId);
    },
    saved: () => {
      const profile = this.facade.profile();
      return profile ? profileValues(profile) : null;
    },
    version: () => this.facade.profile()?.version ?? null,
  });

  /** What the form holds that the API has not been told yet; the bar beside the title shows it. */
  protected readonly savedValues = computed(() => {
    const profile = this.facade.profile();
    return profile ? profileValues(profile) : null;
  });
  protected readonly changes = unsavedChanges(this.form, this.savedValues);

  constructor() {
    // The same list the bar draws also answers the keyboard, the palette and the "?" sheet (row 45).
    inject(ScreenActions).declare(this.recordActions);
    // The platform's phone policy words the « À vérifier » line, which the API works out on every read: the saved
    // profile is read again, what is typed stays, as the form is keyed on the company alone.
    inject(LiveChanges).reloadOn(
      ['platform_setting'],
      async () => {
        const companyId = this.company()?.id;
        if (companyId && this.mayManage()) await this.facade.load(companyId);
      },
      this.destroyRef,
    );
  }

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId && this.mayManage()) void this.facade.load(companyId);
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId && this.mayManage()) {
      await this.facade.load(companyId);
    }
  }

  /**
   * What this page offers, declared once (row 45): the bar beside the title draws it, and the keyboard, the Ctrl K
   * palette and the "?" sheet read the same list — so "s" saves here as it does on a document.
   */
  protected readonly recordActions = computed<ScreenAction[]>(() => {
    const busy = this.busy();
    const changes = this.changes();
    const may = this.mayManage();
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
    ];
  });

  /** The record's own form, which shows what a save from the bar refused and puts the person on it. */
  private readonly mainForm = viewChild<DescriptorForm>('mainForm');

  /** From the bar beside the title, which holds no form of its own. */
  protected saveFromBar(): void {
    const form = this.form();
    if (form === null) return;
    if (form.invalid) {
      const shown = this.mainForm();
      if (shown) shown.showErrors();
      else form.markAllAsTouched();
      return;
    }
    void this.save(form.getRawValue());
  }

  protected revert(): void {
    const form = this.form();
    const saved = this.savedValues();
    if (form !== null && saved !== null) revertToSaved(form, saved);
  }

  /** From the file input: a refused picture leaves the logo as it was. */
  protected async uploadLogo(file: File): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    if (await this.facade.uploadLogo(companyId, file))
      this.feedback.success('company.profile.logo.saved');
  }

  /**
   * Undo first: nothing asks before the logo goes. It is said as every file taken off a record is, with « Annuler »,
   * and waits in « Récemment supprimés » meanwhile; one already gone elsewhere is said as gone.
   */
  protected async removeLogo(): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    const removed = await this.facade.removeLogo(companyId);
    if (removed === false) return;
    if (removed === null) {
      this.feedback.success('company.profile.logo.removed');
      return;
    }
    await this.fileRemovals.said(removed.name, () => void this.putLogoBack(companyId, removed.id));
  }

  private async putLogoBack(companyId: string, logoId: string): Promise<void> {
    if (await this.facade.restoreLogo(companyId, logoId))
      this.feedback.success('company.profile.logo.put_back');
  }

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.company()?.id;
    const profile = this.facade.profile();
    if (!companyId || !profile || this.busy()) return;
    const changes = profileChanges(profile, values);
    // Read before the question: a save made by another person while it is open is refused, never written over.
    const version = this.sync.version();
    // A new VAT regime reaches the drafts still to be issued: they are counted, and the person decides.
    if (
      changes.vatRegime !== profile.vatRegime &&
      !(await this.reach.confirmed(
        'vat_regime',
        () => this.reachApi.ofVatRegime(companyId, changes.vatRegime),
        () => !this.destroyRef.destroyed,
      ))
    )
      return;
    if (await this.facade.save(companyId, changes, version)) {
      this.revision.update((revision) => revision + 1);
      this.feedback.success('company.profile.saved');
    } else if (this.facade.error() === 'record_changed') {
      this.facade.clearError();
      if ((await this.sync.savedElsewhere()) === 'mine') {
        this.revision.update((revision) => revision + 1);
        this.feedback.success('company.profile.saved');
      }
    } else {
      // Each field the API refused said on that field; the line above the form stays for what it says as a whole.
      const refused = this.facade.refusals();
      if (refused.length > 0) this.mainForm()?.showRefused(refused);
    }
  }
}
