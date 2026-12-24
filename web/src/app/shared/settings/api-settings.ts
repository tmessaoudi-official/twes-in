// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  computed,
  DestroyRef,
  effect,
  inject,
  Injectable,
  linkedSignal,
  type Signal,
  signal,
  untracked,
} from '@angular/core';
import { saidAlready } from '../errors/said-already';
import { Feedback } from '../feedback/feedback';
import { LiveChanges } from '../realtime/live-changes';
import { Session } from '../session/session';
import { BrowserStorageSettings } from './browser-storage-settings';
import { type SettingDefinition, SettingsFacade, UnregisteredSetting } from './settings-facade';
import { SettingsApi } from './settings-api';
import { isRegisteredSetting } from './settings-registry';
import type { SettingLevel, SettingRow } from './settings-types';
import { LatestRequest } from '../feedback/request-state';

const FORGOTTEN = Symbol('forgotten');
/** The chain has not answered for a setting, so nothing says yet what was chosen. */
const UNREAD = Symbol('unread');

interface Scope {
  readonly userId: string;
  readonly companyId: string;
}

/** One setting as the web knows it: its default and what each level holds, most general first. */
interface Known {
  readonly defaultValue: unknown;
  readonly levels: ReadonlyMap<SettingLevel, unknown>;
}

interface State {
  readonly scope: Scope | null;
  readonly known: ReadonlyMap<string, Known>;
  /** The chain answered: a key it does not hold was never chosen, and takes its declared default. */
  readonly read: boolean;
}

/** A choice made on this page: its value or that it was forgotten, and whether the API has kept it since. */
interface Choice {
  readonly value: unknown;
  kept: boolean;
}

/** What a setting is answered from: the person, and their choice, or that nothing was read of it yet. */
interface Answer<T> {
  readonly person: string | null;
  readonly value: T | typeof UNREAD;
}

const sameScope = (a: Scope | null, b: Scope | null): boolean =>
  a?.userId === b?.userId && a?.companyId === b?.companyId;

/**
 * Presentation settings through the API's presentation chain, platform → company → role → user (docs/SPEC.md
 * § 3 Settings). The chain is read once per person and working company; a choice is stored at the user level and
 * shown at once, and a reset falls back to what the levels above hold. A refused or unreachable write keeps the
 * choice for the page, as the browser adapter does, and says it was not kept, since it is gone at the next load. The
 * pages shown before anyone signs in, and a session with no working company, keep the browser adapter.
 *
 * While a chain is being read, after a sign-in or a company switch, and when it cannot be read, a setting on screen
 * keeps what it showed: a declared default drawn for that moment turned an Arabic screen French and left to right, and a
 * dark one light. Another person's choice is never kept so, and what was not on screen yet takes its default.
 */
@Injectable()
export class ApiSettings extends SettingsFacade {
  private readonly session = inject(Session);
  private readonly api = inject(SettingsApi);
  private readonly browser = inject(BrowserStorageSettings);
  private readonly feedback = inject(Feedback);
  private readonly scope = computed<Scope | null>(
    () => {
      const me = this.session.me();
      return me?.company ? { userId: me.user.id, companyId: me.company.id } : null;
    },
    { equal: sameScope },
  );
  private readonly person = computed(() => this.session.me()?.user.id ?? null);
  private readonly state = signal<State>({ scope: null, known: new Map(), read: false });
  /** The choices a chain read cannot be trusted to hold: not kept yet, refused, or kept after it was asked. */
  private choices = new Map<string, Choice>();
  private readonly chains = new LatestRequest();

  constructor() {
    super();
    effect(() => {
      const scope = this.scope();
      untracked(() => void this.load(scope));
    });
    // A setting changed in another tab, for the whole company, or by an operator for the platform (said to everyone as
    // `platform_setting`): read the chain again, showing what is known meanwhile.
    const live = inject(LiveChanges);
    const destroyRef = inject(DestroyRef);
    live.on(['setting', 'platform_setting'], () => void this.load(this.scope(), false), destroyRef);
    // A setting changed while the connection was away is never said again.
    live.onReconnected(() => void this.load(this.scope(), false), destroyRef);
  }

  value<T>(setting: SettingDefinition<T>): Signal<T> {
    this.assertRegistered(setting);
    const inBrowser = this.browser.value(setting);
    return linkedSignal<Answer<T>, T>({
      source: () => {
        const person = this.person();
        const scope = this.scope();
        if (scope === null) return { person, value: inBrowser() };
        const state = this.state();
        if (!sameScope(state.scope, scope)) return { person, value: UNREAD };
        const known = state.known.get(setting.key);
        if (known === undefined) return { person, value: state.read ? setting.fallback : UNREAD };
        const raw = inForce(known);
        const value = raw === undefined ? undefined : setting.parse(raw);
        return { person, value: value ?? setting.fallback };
      },
      computation: ({ person, value }, shown) => {
        if (value !== UNREAD) return value;
        const theirs = shown?.source.person === null || shown?.source.person === person;
        return shown !== undefined && theirs ? shown.value : setting.fallback;
      },
    }).asReadonly();
  }

  set<T>(setting: SettingDefinition<T>, value: T): void {
    this.assertRegistered(setting);
    const scope = this.scope();
    if (scope === null) {
      this.browser.set(setting, value);
      return;
    }
    const choice = this.choose(scope, setting.key, value);
    this.api.change(scope.companyId, setting.key, 'user', value, undefined, undefined, true).then(
      () => (choice.kept = true),
      (error: unknown) => this.notKept(error),
    );
  }

  reset<T>(setting: SettingDefinition<T>): void {
    this.assertRegistered(setting);
    const scope = this.scope();
    if (scope === null) {
      this.browser.reset(setting);
      return;
    }
    const choice = this.choose(scope, setting.key, FORGOTTEN);
    this.api.reset(scope.companyId, setting.key, 'user', undefined, undefined, true).then(
      () => (choice.kept = true),
      (error: unknown) => this.notKept(error),
    );
  }

  /**
   * Refused or unreachable: the page keeps the choice until it is reloaded, and says so, since the next load reads the
   * chain without it. A failure already said, or an answer for a session that moved, is not said again.
   */
  private notKept(error: unknown): void {
    if (!saidAlready(error)) this.feedback.failure('feedback.choice_not_kept');
  }

  /** Reads the chain again, keeping what is known on screen meanwhile: a re-read must not blank the page. */
  refresh(): void {
    void this.load(this.scope(), false);
  }

  private async load(scope: Scope | null, fresh = true): Promise<void> {
    if (fresh) {
      this.choices = new Map();
      this.state.set({ scope, known: new Map(), read: false });
    }
    if (scope === null) return;
    // A choice kept before the chain is asked is in its answer, or was changed since: the answer has the last word.
    for (const [key, choice] of this.choices) if (choice.kept) this.choices.delete(key);

    const latest = this.chains.next();
    let rows: SettingRow[] | null = null;
    try {
      rows = await this.api.chain(scope.companyId, 'presentation');
    } catch {
      // failure-kept: an unreadable chain leaves what is on screen in force; choices made meanwhile are still kept.
    }
    // A chain asked before the last change was said would show the setting as it was before it.
    const state = this.state();
    if (!latest() || !sameScope(state.scope, scope)) return;

    let known: ReadonlyMap<string, Known> =
      rows === null ? state.known : new Map(rows.map((row) => [row.key, toKnown(row)]));
    for (const [key, { value }] of this.choices) known = withUserValue(known, key, value);
    this.state.set({ scope, known, read: state.read || rows !== null });
  }

  private choose(scope: Scope, key: string, value: unknown): Choice {
    const choice: Choice = { value, kept: false };
    this.choices.set(key, choice);
    this.state.update((state) =>
      sameScope(state.scope, scope)
        ? { ...state, known: withUserValue(state.known, key, value) }
        : state,
    );
    return choice;
  }

  private assertRegistered(setting: SettingDefinition<unknown>): void {
    if (!isRegisteredSetting(setting.key)) throw new UnregisteredSetting(setting.key);
  }
}

function toKnown(row: SettingRow): Known {
  return {
    defaultValue: row.defaultValue,
    levels: new Map(row.levels.map((level) => [level.level, level.value])),
  };
}

/** The most specific level holding a value, else the default; `undefined` when the web knows neither. */
function inForce(known: Known): unknown {
  let value = known.defaultValue;
  for (const held of known.levels.values()) value = held;
  return value === null ? undefined : value;
}

function withUserValue(
  known: ReadonlyMap<string, Known>,
  key: string,
  value: unknown,
): ReadonlyMap<string, Known> {
  const entry = known.get(key);
  const levels = new Map(entry?.levels ?? []);
  levels.delete('user');
  if (value !== FORGOTTEN) levels.set('user', value);
  return new Map(known).set(key, { defaultValue: entry?.defaultValue, levels });
}
