// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  afterNextRender,
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  type ElementRef,
  inject,
  Injector,
  type OnInit,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { Feedback } from '../shared/feedback/feedback';
import { emailTaken } from '../shared/form/email-rule';
import type { FieldError } from '../shared/form/form-builder';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { PhoneField } from '../shared/form/phone-field';
import { phoneRefusal } from '../shared/form/phone-numbers';
import { Session } from '../shared/session/session';
import { refusedError } from '../shared/form/refusal-words';
import { Select, type SelectOption } from '../shared/form/select';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { DayPipe, MomentPipe } from '../shared/i18n/format-pipes';
import { languageChoices } from '../shared/i18n/language-options';
import { directionOf } from '../shared/i18n/languages';
import {
  LEGAL_LANGUAGE_NAMES,
  LEGAL_LANGUAGES,
  type LegalLanguage,
} from '../shared/legal/legal-api';
import { LegalMarkdown } from '../shared/legal/legal-markdown';
import { LEGAL_PAGES, type LegalPage } from '../shared/legal/legal-pages';
import { LiveChanges } from '../shared/realtime/live-changes';
import { PlatformLegalFacade } from './platform-legal-facade';
import type { LegalStatusRow, LegalVersionRow } from './platform-legal-types';
import { typedOver } from '../shared/form/kept/typed-over';
import { typedText } from '../shared/form/typed-text';
import { ReadFailed } from '../shared/feedback/read-failed';
import { ScrollBox } from '../shared/ui/scroll-box';
import { SaidOf } from '../shared/form/refused/said-of';

interface Opened {
  readonly page: LegalPage;
  readonly language: LegalLanguage;
}

/** A text in the editor, and the version it started from: none for a page never written. */
interface Draft {
  readonly text: string;
  readonly from: { readonly id: string; readonly body: string } | null;
}

/** A piece of « English et العربية »: a language's name, in its own `lang`, or the screen's words between two. */
type ListPart =
  | { readonly kind: 'language'; readonly language: LegalLanguage; readonly name: string }
  | { readonly kind: 'literal'; readonly text: string };

/**
 * The platform's legal pages as an operator writes them: one row per page, where it stands in the language chosen
 * above the table and what is left to validate in the others, so the table keeps its width however many languages
 * ship; the dropdown counts what waits in each. Then the page opened, in Markdown, with a preview rendered exactly as
 * the public page renders it. Publishing adds a new version at once, marked a draft; validating marks the latest one
 * checked. What was typed for a page and not published stays with that page while another is opened, for as long as
 * this screen is.
 */
@Component({
  selector: 'app-platform-legal-page',
  imports: [
    ReadFailed,
    DayPipe,
    FormsModule,
    LegalMarkdown,
    MatButtonModule,
    MatIconModule,
    MomentPipe,
    PhoneField,
    RouterLink,
    Select,
    TranslatePipe,
    ScrollBox,
    SaidOf,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './platform-legal-page.html',
})
export class PlatformLegalPage implements OnInit {
  protected readonly facade = inject(PlatformLegalFacade);
  private readonly feedback = inject(Feedback);
  private readonly translate = inject(TranslateService);
  private readonly injector = inject(Injector);
  private readonly session = inject(Session, { optional: true });
  /** The platform's policy for a phone outside its country's ranges, read as the API reads it; « refuse » unless said. */
  private readonly phonesOutsideRanges = computed(
    () => this.session?.me()?.phonesOutsideRanges ?? 'refuse',
  );
  /**
   * The country a phone of the publisher or the host is read by: the platform's own, which its operators set, whatever
   * company is open; none until it is read.
   */
  protected readonly phoneCountry = computed(() => this.facade.country() ?? '');
  protected readonly pages = LEGAL_PAGES;
  protected readonly names = LEGAL_LANGUAGE_NAMES;
  protected readonly directionOf = directionOf;

  /** The language the table shows: the screen's, when the legal pages are written in it. */
  protected readonly language = signal<LegalLanguage>(
    LEGAL_LANGUAGES.find((tag) => tag === this.translate.getCurrentLang()) ?? LEGAL_LANGUAGES[0],
  );
  /** The screen's language, which joins the names of the other languages: « English et العربية ». */
  private readonly screen = toSignal(this.translate.onLangChange, { initialValue: null });

  protected readonly opened = signal<Opened | null>(null);
  protected readonly text = signal('');
  /** Until the open page's history arrives, which then fills the editor: anything typed sooner would be replaced. */
  protected readonly loading = signal(false);
  protected readonly previewing = signal(false);
  private readonly bodyInput = viewChild<ElementRef<HTMLTextAreaElement>>('bodyInput');
  /** The texts typed and not published, by page and language. */
  private readonly drafts = signal<ReadonlyMap<string, Draft>>(new Map());
  /** The version the text in the editor started from, which tells a text left as it was from one being written. */
  private readonly from = signal<Draft['from']>(null);

  /** Whether where the pages stand was read: the API lists every page in every language, one never written included. */
  protected readonly read = computed(() => this.facade.overview().length > 0);
  protected readonly statuses = computed(
    () => new Map(this.facade.overview().map((row) => [key(row.page, row.language), row])),
  );
  /** Every page each language has not validated yet, a page never written in it among them. */
  private readonly waiting = computed(
    () =>
      new Map(
        LEGAL_LANGUAGES.map((language) => [
          language,
          LEGAL_PAGES.filter(
            (page) => this.statuses().get(key(page, language))?.validated !== true,
          ),
        ]),
      ),
  );
  protected readonly waitingTotal = computed(() =>
    [...this.waiting().values()].reduce((total, pages) => total + pages.length, 0),
  );
  protected readonly languageOptions = computed<SelectOption[]>(() =>
    languageChoices(LEGAL_LANGUAGES, 'legal-overview-language').map((option) => ({
      ...option,
      count: this.read() ? (this.waiting().get(option.value)?.length ?? 0) : null,
      countKind: 'waiting',
      countLabel: 'platform.legal.to_validate',
    })),
  );

  /**
   * For each page, the languages other than the chosen one it waits in: how many, and their names joined as the
   * screen's language joins them, each name in its own `lang`.
   */
  protected readonly others = computed(() => {
    this.screen();
    const chosen = this.language();
    const screen = this.translate.getCurrentLang();
    const join = new Intl.ListFormat(screen === null ? [] : [screen], { type: 'conjunction' });
    return new Map(
      LEGAL_PAGES.map((page) => {
        const languages = LEGAL_LANGUAGES.filter(
          (language) =>
            language !== chosen && this.waiting().get(language)?.includes(page) === true,
        );
        let next = 0;
        const parts = join
          .formatToParts(languages.map((language) => this.names[language]))
          .map<ListPart>((part) => {
            if (part.type === 'literal') return { kind: 'literal', text: part.value };
            const language = languages[next++];
            return { kind: 'language', language, name: this.names[language] };
          });
        return [page, { count: languages.length, parts }] as const;
      }),
    );
  });

  /** The open page's latest version, null when it was never written in that language. */
  protected readonly latest = computed<LegalVersionRow | null>(
    () => this.facade.versions()[0] ?? null,
  );
  protected readonly changed = computed(
    () => typedText(this.text()) !== '' && this.text() !== (this.latest()?.body ?? ''),
  );

  /** Whether the editor shows the latest version as published: only a text read there is validated. */
  protected readonly showsLatest = computed(() => this.text() === this.latest()?.body);

  /** Whether a version came after the one the text being written started from: said beside it, never put over it. */
  protected readonly publishedSince = computed(() => {
    const latest = this.latest();
    return latest !== null && !this.loading() && latest.id !== this.from()?.id && this.changed();
  });

  /** The identity as saved, and over it what is typed and not saved. */
  private readonly identityTyped = typedOver<string>(
    () => this.facade.identity(),
    'platform.typed_replaced',
  );
  protected readonly identityDraft = computed<Readonly<Record<string, string>>>(() => ({
    ...this.facade.identity(),
    ...this.identityTyped.typed(),
  }));
  protected readonly identityFields = computed(() => Object.keys(this.facade.identity()));
  private readonly identityChanges = computed(() => {
    const saved = this.facade.identity();
    const draft = this.identityDraft();
    return Object.fromEntries(Object.entries(draft).filter(([key, value]) => value !== saved[key]));
  });
  protected readonly identityChanged = computed(
    () => Object.keys(this.identityChanges()).length > 0,
  );
  /** Whether a save of the identity was asked: what it would refuse is said from then on, as it is typed. */
  private readonly identityTried = signal(false);
  /** The fields typed again since the API refused them, whose refusal no longer says what they hold. */
  private readonly retyped = signal<ReadonlySet<string>>(new Set());
  /**
   * Each identity field refused, by placeholder: an address the one e-mail rule refuses, said before the save asks who
   * is at the screen, since the API asks that before it reads what was sent; and what the API refused in the last save,
   * until that field is typed again.
   */
  private readonly identityRefused = computed(() => {
    const refused = new Map<string, FieldRefusal>();
    for (const refusal of this.facade.identityRefusals()) {
      if (!this.retyped().has(refusal.field)) refused.set(refusal.field, refusal);
    }
    if (this.identityTried()) {
      for (const [placeholder, value] of Object.entries(this.identityDraft())) {
        if (this.addressField(placeholder) && typedText(value) !== '' && !emailTaken(value)) {
          refused.set(placeholder, { field: placeholder, reason: 'invalid_email', params: {} });
        }
        // A phone kept from before the rule is left as it is until it is typed again, as every form leaves it.
        const phone = this.phoneField(placeholder)
          ? phoneRefusal(value, this.phonesOutsideRanges())
          : null;
        if (phone !== null && value !== this.facade.identity()[placeholder]) {
          refused.set(placeholder, {
            field: placeholder,
            reason: phone.key.replace(/^import\.rejections\./, ''),
            params: phone.params ?? {},
          });
        }
      }
    }
    return refused;
  });
  /**
   * What is typed and not saved: the identity's fields changed, the open text, and the texts kept for pages opened
   * before. Leaving the screen or reloading it loses them all, so the page is held while any is there.
   */
  private readonly unsaved = computed(() => {
    const opened = this.opened();
    const open = opened === null ? null : key(opened.page, opened.language);
    const others = [...this.drafts().keys()].filter((each) => each !== open).length;
    return Object.keys(this.identityChanges()).length + (this.changed() ? 1 : 0) + others;
  });

  /** What the preview fills the placeholders with: the saved identity, as the public page will. */
  protected readonly filled = computed(() =>
    Object.fromEntries(
      Object.entries(this.facade.identity()).filter(([, value]) => typedText(value) !== ''),
    ),
  );

  constructor() {
    inject(UnsavedChanges).declare(this.unsaved);
    // The phones start on the platform's country, which another operator may move while this page is open: only the
    // country is read again, never the identity being typed. A legal text another operator writes or validates is said
    // to every screen: the statuses and the open page's versions are read again, never the text being typed.
    const destroyRef = inject(DestroyRef);
    inject(LiveChanges).reloadOn(
      ['platform_setting'],
      () => this.facade.rereadCountry(),
      destroyRef,
    );
    inject(LiveChanges).reloadOn(['legal_text'], () => this.facade.rereadTexts(), destroyRef);
    // A version read since comes into an editor nobody wrote in, one whose history had not been read among them.
    effect(() => {
      const latest = this.latest();
      if (latest === null || this.loading()) return;
      untracked(() => {
        const text = this.text();
        if (text === (this.from()?.body ?? '') || text === latest.body) this.startFrom(latest);
      });
    });
  }

  ngOnInit(): void {
    void this.facade.load();
  }

  /** « Réessayer », offered only after a read failed: the pages read as on opening, and the open page's versions. */
  protected readAgain(): void {
    void this.facade.load();
    if (this.opened() !== null) void this.facade.rereadTexts();
  }

  protected statusOf(page: LegalPage, language: LegalLanguage): LegalStatusRow | undefined {
    return this.statuses().get(key(page, language));
  }

  protected choose(language: string | null): void {
    const chosen = LEGAL_LANGUAGES.find((tag) => tag === language);
    if (chosen !== undefined) this.language.set(chosen);
  }

  protected isOpen(page: LegalPage, language: LegalLanguage): boolean {
    const opened = this.opened();
    return opened !== null && opened.page === page && opened.language === language;
  }

  /** The page last pressed: an earlier press still reading fills nothing, though it named the same page. */
  private openings = 0;

  protected async open(page: LegalPage, language: LegalLanguage): Promise<void> {
    const leaving = this.opened();
    const turn = ++this.openings;
    // Still loading, the editor is empty and what was typed for its page is among the drafts already.
    if (leaving !== null && !this.loading()) {
      const left = this.changed() ? this.draft() : null;
      this.drafts.update((drafts) => kept(drafts, key(leaving.page, leaving.language), left));
    }
    this.opened.set({ page, language });
    this.previewing.set(false);
    this.startFrom(null);
    this.loading.set(true);
    await this.facade.open(page, language);
    if (turn !== this.openings) return;
    const draft = this.drafts().get(key(page, language));
    if (draft === undefined) this.startFrom(this.latest());
    else this.show(draft);
    this.loading.set(false);
  }

  /** How a text writes this fact, for the operator to copy. */
  protected written(placeholder: string): string {
    return `{{${placeholder}}}`;
  }

  protected typedIdentity(placeholder: string, event: Event): void {
    const value = (event.target as HTMLInputElement).value;
    this.identityTyped.type(placeholder, value);
    this.retyped.update((retyped) => new Set([...retyped, placeholder]));
  }

  /** A phone field hands its number in international form, as it is typed or its country picked. */
  protected typedPhone(placeholder: string, value: string): void {
    this.identityTyped.type(placeholder, value);
    this.retyped.update((retyped) => new Set([...retyped, placeholder]));
  }

  /** Whether an identity field holds a phone: the one phone field, its country picked beside the local number. */
  protected phoneField(placeholder: string): boolean {
    return placeholder.endsWith('.phone');
  }

  /** What is said under a phone field, in the screen's words, or nothing. */
  protected phoneError(placeholder: string): string {
    const error = this.identityError(placeholder);
    return error === null ? '' : (this.translate.instant(error.key, error.params) as string);
  }

  /** Whether an identity field holds an e-mail address: it shows an example and is held to the one e-mail rule. */
  protected addressField(placeholder: string): boolean {
    return placeholder.endsWith('.email');
  }

  /** What is said under an identity field the screen or the API refuses, in the words every form uses. */
  protected identityError(placeholder: string): FieldError | null {
    const refusal = this.identityRefused().get(placeholder);
    return refusal === undefined ? null : refusedError(this.translate, refusal);
  }

  protected async saveIdentity(): Promise<void> {
    this.identityTried.set(true);
    if (this.identityRefused().size > 0) {
      this.focusIdentityRefused();
      return;
    }
    this.retyped.set(new Set());
    const changes = this.identityChanges();
    const outcome = await this.identityTyped.saving(changes, () =>
      this.facade.saveIdentity(changes),
    );
    if (outcome === 'saved') this.feedback.success('platform.legal.identity.saved');
    else if (outcome === 'saved_since') this.feedback.failure('live.saved_since');
    // Once drawn: the button pressed lost the cursor while it waited for the answer.
    else afterNextRender(() => this.focusIdentityRefused(), { injector: this.injector });
  }

  /** Puts the cursor in the first field of the identity refused, by the screen or by the API; none, it stays. */
  private focusIdentityRefused(): void {
    const first = this.identityFields().find((placeholder) =>
      this.identityRefused().has(placeholder),
    );
    if (first === undefined) return;
    document.querySelector<HTMLElement>(`[data-testid="legal-identity-${first}"]`)?.focus();
  }

  protected typed(event: Event): void {
    this.text.set((event.target as HTMLTextAreaElement).value);
    this.facade.forgetBodyRefusal();
  }

  /** Why the API refused the text last written, in the words every form says it with. */
  protected readonly bodyError = computed(() => {
    const refusal = this.facade.bodyRefusal();
    return refusal === null ? null : refusedError(this.translate, refusal);
  });

  protected reuse(version: LegalVersionRow): void {
    this.replaceText(version.body);
  }

  /** « Reprendre la dernière version », beside a text started from an older one. */
  protected takeLatest(): void {
    const latest = this.latest();
    if (latest !== null) this.replaceText(latest.body);
  }

  /** Puts a text in place of what is typed, which the toast puts back; nothing typed is nothing to say. */
  private replaceText(body: string): void {
    const opened = this.opened();
    const typed = this.changed() ? this.draft() : null;
    const latest = this.latest();
    this.show({ text: body, from: latest });
    this.previewing.set(false);
    this.facade.forgetBodyRefusal();
    if (typed === null || opened === null || typed.text === body) return;
    this.feedback.success(
      'platform.legal.replaced',
      {},
      {
        key: 'platform.legal.put_back',
        run: () => {
          if (this.isOpen(opened.page, opened.language)) this.show(typed);
          else
            this.drafts.update((drafts) => kept(drafts, key(opened.page, opened.language), typed));
        },
      },
    );
  }

  private draft(): Draft {
    return { text: this.text(), from: this.from() };
  }

  private show(draft: Draft): void {
    this.text.set(draft.text);
    this.from.set(draft.from);
  }

  private startFrom(version: LegalVersionRow | null): void {
    this.show({ text: version?.body ?? '', from: version });
  }

  /**
   * The draft the platform now ships, taken into the editor as typed text: nothing is published until « Publier », and
   * publishing any version, this one or the operator's own, says the draft was read.
   */
  protected async takeShipped(): Promise<void> {
    const opened = this.opened();
    const body = await this.facade.shippedDraft();
    if (body === null || opened === null || !this.isOpen(opened.page, opened.language)) return;
    this.replaceText(body);
  }

  protected async publish(): Promise<void> {
    const opened = this.opened();
    const sent = this.text();
    if (opened === null) return;
    if (!(await this.facade.write(sent))) {
      if (this.facade.bodyRefusal() !== null && this.isOpen(opened.page, opened.language))
        this.showBodyRefused();
      return;
    }
    const page = key(opened.page, opened.language);
    if (this.isOpen(opened.page, opened.language)) {
      this.drafts.update((drafts) => kept(drafts, page, null));
      const latest = this.latest();
      if (this.text() === sent) this.show({ text: latest?.body ?? sent, from: latest });
      // Written on while it was being published: that text now starts from the version just published.
      else this.from.set(latest);
    } else if (this.drafts().get(page)?.text === sent) {
      this.drafts.update((drafts) => kept(drafts, page, null));
    }
    this.feedback.success('platform.legal.published');
  }

  /** Why a text was refused is said under it, so a preview gives way to the editor, the cursor in it. */
  private showBodyRefused(): void {
    this.previewing.set(false);
    afterNextRender(() => this.bodyInput()?.nativeElement.focus(), { injector: this.injector });
  }

  /** Validates the version the editor shows, never one another operator published while it was read. */
  protected async validate(version: LegalVersionRow): Promise<void> {
    const outcome = await this.facade.validate(version.id);
    if (outcome === 'validated') this.feedback.success('platform.legal.validated_toast');
    else if (outcome === 'published_since') this.feedback.failure('platform.legal.validated_since');
  }
}

/** The drafts with this page's text kept, or let go when null. */
function kept(
  drafts: ReadonlyMap<string, Draft>,
  page: string,
  text: Draft | null,
): ReadonlyMap<string, Draft> {
  const next = new Map(drafts);
  if (text === null) next.delete(page);
  else next.set(page, text);
  return next;
}

function key(page: LegalPage, language: LegalLanguage): string {
  return `${page}.${language}`;
}
