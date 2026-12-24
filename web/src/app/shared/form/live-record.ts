// SPDX-License-Identifier: AGPL-3.0-or-later

import { DestroyRef, effect, inject, untracked } from '@angular/core';
import { Feedback } from '../feedback/feedback';
import { RequestActivity } from '../feedback/request-activity';
import { type LiveChange, LiveChanges } from '../realtime/live-changes';
import { type DescriptorFormGroup, type FieldError, valuesAsTyped } from './form-builder';
import type { FormValues } from './form-types';
import { type FieldConflict, keptAs, partKeptAs, sameText } from './form-merge';
import { writeSaved } from './kept/saved-writes';
import { type ChangedBy, RecordSync } from './record-sync';

export interface LiveRecordOptions<V = number | null> {
  /**
   * The API's audit entity type the record is saved under (`customer`, `invoice`…), or each of them when what the page
   * shows beside the record is audited under its own (a product's homes).
   */
  readonly kind: string | readonly string[];
  /** The open record's id; null while a new one is being written. */
  readonly id: () => string | null;
  readonly form: () => DescriptorFormGroup | null;
  /** Reads the record again into the page's state. */
  readonly reload: () => Promise<unknown>;
  /** The record as it is now saved, as the form's values; null when it cannot be shown. */
  readonly saved: () => FormValues | null;
  /**
   * Which announced changes are this record's; by default, those naming its id. A settings panel names its chain
   * instead, since a setting is saved under its own row's id.
   */
  readonly matches?: (change: LiveChange) => boolean;
  /** What the page edits outside the form and merges as one field each, such as a document's lines. */
  readonly parts?: readonly LivePart[];
  /**
   * The version of the record as it is now saved, which a save sends back; null for a record that has none yet. A
   * settings page answers one version per key, each row having its own.
   */
  readonly version?: () => V;
  /**
   * Kinds saved apart from the record that its answer is worked out from, such as a `setting` deciding whether a
   * document asks « Reçu par »: on their change the record is read again quietly, nothing typed lost and nobody told.
   * A shared default moved (`SETTINGS_MOVED`) is heard so by every editor but one of settings, which names none here.
   */
  readonly readsAgainOn?: readonly string[];
  /**
   * What a delete elsewhere is said as, by whom and by nobody known, where the page shows another record around this
   * one: « cette fiche » would then read as the one around it (a customer's contact, on the customer's page).
   */
  readonly deletedSays?: { readonly by: string; readonly someone: string };
  /**
   * What is saved under the form when it opens, where it may open on something already changed and not saved (a shape
   * dragged on the plan before its form was opened); by default, what the form opens with.
   */
  readonly opensOver?: () => FormValues | null;
  /** Told when the form moves from one version to a later one, by a page keeping what is typed outside it too. */
  readonly stoodOn?: (from: V | null, to: V | null) => void;
}

/**
 * Something edited outside the form that merges as one field (docs/SPEC.md § 7: a document's lines are one field).
 * Each side is a comparable text: equal texts are the same content.
 */
export interface LivePart {
  readonly field: string;
  /** What is saved now; null when it cannot be read. */
  readonly saved: () => string | null;
  /** What the page shows, typed or not. */
  readonly shown: () => string;
  /** Shows what is saved in place of what is shown. */
  readonly take: () => void;
}

/** What an editor showed when its save left, which the answer is held against: anything typed since is not in it. */
export interface Shown {
  readonly values: FormValues;
  /** The same as the controls held it, before what a save takes off a text's ends. */
  readonly asTyped: FormValues;
  readonly parts: ReadonlyMap<string, string>;
}

/** A RecordSync that also knows this tab saved: the form is the saved version, and nothing in it is typed any more. */
export class LiveRecord<V = number | null> extends RecordSync {
  /** What each part showed when the form last stood on the saved version. */
  private readonly partBases = new Map<string, string>();
  private baseVersion: V | null = null;

  /**
   * Reads the record again after a save was refused as made over a version saved since; liveRecord gives it what it
   * needs to read and to say so. `mine` when the version saved since is exactly what this form shows, something in it
   * typed here: this tab's own save, sent again after its answer was lost; the form then stands on it, nothing is said,
   * and the page goes on as after a save, saying it. `theirs` otherwise: what changed is merged and nothing was saved.
   * `sent` is what the refused save sent (`sending`).
   */
  savedElsewhere: (sent: Shown) => Promise<'mine' | 'theirs'> = async () => 'theirs';

  /** What the open editor shows as its save leaves, for `savedHere` and `savedElsewhere` once it is answered. */
  sending: () => Shown = () => ({ values: {}, asTyped: {}, parts: new Map() });

  /**
   * Reads the record again and merges it after something other than the form's save (a step, a tab beside it) was
   * refused as made over a version saved since: what was sent is not what the form shows, so it is never taken as this
   * tab's own, and nothing was saved.
   */
  changedMeanwhile: () => Promise<void> = async () => undefined;

  /**
   * Reads the record again and merges it after this tab saved something the page shows beside the form (a product's
   * codes, its homes), which moved the record's version: the form stands on that version, what is typed is kept and
   * nothing is said, the tab having said it.
   */
  savedBeside: () => Promise<void> = async () => undefined;

  /**
   * « Réessayer », after a read that failed: reads the record again, shown at work as on opening, and merges it into the
   * open form. Read without being merged, what someone else saved since would count as typed here and unsaved.
   */
  readAgain: () => Promise<void> = async () => undefined;

  /**
   * Reads the record again and merges it after a step was refused for the state it has moved to (issued, sent,
   * recorded), often by this person's own step whose answer was lost: the screen stood on a state that is gone, so it
   * takes the record as it is and says the refusal in its own words, never a save made since or a step done.
   */
  movedOn: (said: FieldError) => Promise<void> = async () => undefined;

  /** The record whose deletion elsewhere was last said here, so a page closing its editor for it says it once. */
  deletionSaid: string | null = null;

  constructor(
    private readonly parts: readonly LivePart[] = [],
    private readonly saved: () => FormValues | null = () => null,
    private readonly savedVersion: () => V | null = () => null,
    private readonly stoodOn: (from: V | null, to: V | null) => void = () => undefined,
  ) {
    super();
  }

  /**
   * The version of the record the form stands on, which a save sends back: the API refuses it once someone else saved
   * a later one. Not the version last read: a record read again without being merged is not what the form shows.
   */
  version(): V | null {
    return this.baseVersion;
  }

  override track(saved: FormValues): void {
    super.track(saved);
    this.baseVersion = this.savedVersion();
    // What is saved, not what is shown: a page may still be filling a part from the record (its document taxes) when
    // the form it built is tracked.
    for (const part of this.parts) this.partBases.set(part.field, part.saved() ?? part.shown());
  }

  /** Merges the saved version of the form and of every part. */
  merge(
    form: DescriptorFormGroup,
    incoming: FormValues,
    actor: ChangedBy | null,
  ): 'updated' | 'editing' | 'unchanged' {
    const updated: string[] = [];
    const conflicts: FieldConflict[] = [];
    const settled: string[] = [];
    let typing = false;
    for (const part of this.parts) {
      const base = this.partBases.get(part.field);
      const theirs = part.saved();
      if (base === undefined || theirs === null) continue;
      const mine = part.shown();
      typing ||= mine !== base;
      if (mine === theirs) settled.push(part.field);
      if (theirs === base) continue;
      if (mine === base) {
        part.take();
        updated.push(part.field);
      } else if (mine !== theirs) {
        conflicts.push({ field: part.field, mine: '', theirs: '' });
      }
      this.partBases.set(part.field, theirs);
    }
    const outcome = this.receive(form, incoming, actor, {
      updated,
      conflicts,
      settled,
      typing,
    });
    // The form now stands on what it merged, whatever it took of it.
    const from = this.baseVersion;
    this.baseVersion = this.savedVersion();
    this.stoodOn(from, this.baseVersion);
    return outcome;
  }

  /** Merges the record as this person's own change left it: what is typed stays, the rest and the version move. */
  takeOwn(form: DescriptorFormGroup, incoming: FormValues): void {
    this.merge(form, incoming, null);
    this.ownChange();
  }

  /**
   * This tab saved one field apart from the form (a setting given up from the list beside it, or taken back): the form
   * shows that field as it now is, whatever was typed in it, and everything else typed stays.
   */
  savedField(form: DescriptorFormGroup, field: string): void {
    const kept = this.saved();
    if (kept === null) return;
    if (field in kept) writeSaved(() => form.controls[field]?.setValue(kept[field]));
    this.takeOwn(form, kept);
  }

  /** What the form and each part show, read before the record is read again. */
  shown(form: DescriptorFormGroup): Shown {
    return {
      values: form.getRawValue(),
      asTyped: valuesAsTyped(form),
      parts: new Map(this.parts.map((part) => [part.field, part.shown()])),
    };
  }

  /**
   * Whether the record as now saved is exactly what was shown, with something in it other than the version the form
   * stood on: what was typed here is what is saved. Another person saving the very same values reads the same, and
   * it is then saved as typed all the same.
   */
  holdsAsSaved(shown: Shown, incoming: FormValues): boolean {
    const base = this.base;
    if (base === null) return false;
    let typed = false;
    for (const [field, value] of Object.entries(shown.values)) {
      if (!(field in incoming)) continue;
      if (!keptAs(value, incoming[field])) return false;
      if (field in base && !keptAs(value, base[field])) typed = true;
    }
    for (const part of this.parts) {
      const theirs = part.saved();
      const mine = shown.parts.get(part.field);
      if (theirs === null || mine === undefined || !partKeptAs(mine, theirs)) return false;
      const base = this.partBases.get(part.field);
      if (base === undefined || !partKeptAs(mine, base)) typed = true;
    }
    return typed;
  }

  /** Whether a field or a part holds something typed here, other than the saved version the form stands on. */
  override typedIn(form: DescriptorFormGroup): boolean {
    return (
      super.typedIn(form) ||
      this.parts.some((part) => {
        const base = this.partBases.get(part.field);
        return base !== undefined && part.shown() !== base;
      })
    );
  }

  override takeTheirs(form: DescriptorFormGroup, field: string): void {
    const part = this.parts.find((candidate) => candidate.field === field);
    if (part === undefined) {
      super.takeTheirs(form, field);
      return;
    }
    part.take();
    this.forget(field);
  }

  override reloadSaved(form: DescriptorFormGroup): void {
    for (const part of this.parts) part.take();
    super.reloadSaved(form);
  }

  /** Whether a field or a part no longer shows what was sent: something was typed while the save was on its way. */
  typedSince(form: DescriptorFormGroup, sent: Shown): boolean {
    return (
      Object.entries(form.controls).some(
        ([field, control]) =>
          field in sent.asTyped && !sameText(control.value, sent.asTyped[field]),
      ) || this.parts.some((part) => part.shown() !== sent.parts.get(part.field))
    );
  }

  /**
   * This tab saved what it `sent`: the form shows what the API kept, in the shape it answered (a price at the
   * currency's scale), so a later save elsewhere is compared with that and never mistaken for a change of what was
   * typed here. What was typed while the save was on its way stays and counts as unsaved over the version just saved.
   * The form keeps its controls, so nothing loses focus.
   */
  savedHere(form: DescriptorFormGroup, sent: Shown): void {
    const kept = this.saved() ?? sent.values;
    let since = false;
    for (const [field, control] of Object.entries(form.controls)) {
      if (!(field in kept) || sameText(control.value, kept[field])) continue;
      if (field in sent.asTyped && !sameText(control.value, sent.asTyped[field])) since = true;
      else control.setValue(kept[field], { emitEvent: false });
    }
    for (const part of this.parts) {
      const shown = part.shown();
      const theirs = part.saved();
      if (theirs === null || theirs === shown) continue;
      if (shown === sent.parts.get(part.field)) part.take();
      else since = true;
    }
    this.track(kept);
    for (const part of this.parts) {
      const mine = sent.parts.get(part.field);
      if (part.saved() === null && mine !== undefined) this.partBases.set(part.field, mine);
    }
    if (!since) form.markAsPristine();
  }

  /**
   * Closes an editor whose record was saved from what it `sent`, unless something was typed while the save was on its
   * way: it then stays open on the version just saved, that typing unsaved in it. A record just added closes. `sent` is
   * null once `savedElsewhere` found the save was this tab's own, the form standing on it already.
   */
  closeSaved(form: DescriptorFormGroup | null, sent: Shown | null, close: () => void): void {
    if (form !== null && this.saved() !== null) {
      if (sent !== null) this.savedHere(form, sent);
      if (this.typedIn(form)) return;
    }
    close();
  }

  /** The choice made on one field both sides changed: the saved value, or what is typed here. */
  resolve(
    form: DescriptorFormGroup,
    { field, choice }: { field: string; choice: 'theirs' | 'mine' },
  ): void {
    if (choice === 'theirs') this.takeTheirs(form, field);
    else this.keepMine(field);
  }
}

/**
 * Keeps an open editor on the saved version while other tabs and people save the same record (docs/SPEC.md § 7,
 * 2026-09-17): the page's form is tracked each time it is built, and each change announced for this record is read
 * again quietly and merged into it. A quiet form takes it with a toast naming who saved it; a form being typed in
 * keeps what is typed and shows the banner. Call it in the page's injection context.
 */
export function liveRecord<V = number | null>(options: LiveRecordOptions<V>): LiveRecord<V> {
  const sync = new LiveRecord<V>(options.parts, options.saved, options.version, options.stoodOn);
  const activity = inject(RequestActivity);
  const feedback = inject(Feedback);

  // The announcement of that other save never reached this tab: what it changed is merged now, as it would have been,
  // and nothing was saved here, which stays said until it is closed.
  sync.savedElsewhere = async (sent) => {
    await activity.quietly(options.reload);
    const form = options.form();
    const incoming = options.saved();
    if (form !== null && incoming !== null && sync.holdsAsSaved(sent, incoming)) {
      sync.savedHere(form, sent);
      return 'mine';
    }
    if (form !== null && incoming !== null) sync.merge(form, incoming, null);
    feedback.failure('live.saved_since');
    return 'theirs';
  };

  const unsent = sync.sending();
  sync.sending = () => {
    const form = options.form();
    return form === null ? unsent : sync.shown(form);
  };

  sync.changedMeanwhile = async () => {
    await activity.quietly(options.reload);
    const form = options.form();
    const incoming = options.saved();
    if (form !== null && incoming !== null) sync.merge(form, incoming, null);
    feedback.failure('live.saved_since');
  };

  sync.movedOn = async (said) => {
    await activity.quietly(options.reload);
    const form = options.form();
    const incoming = options.saved();
    if (form !== null && incoming !== null) sync.merge(form, incoming, null);
    feedback.failure(said.key, said.params);
  };

  sync.readAgain = async () => {
    await options.reload();
    const form = options.form();
    const incoming = options.saved();
    if (form !== null && incoming !== null) sync.merge(form, incoming, null);
  };

  sync.savedBeside = async () => {
    await activity.quietly(options.reload);
    const form = options.form();
    const incoming = options.saved();
    if (form !== null && incoming !== null) sync.merge(form, incoming, null);
  };

  effect((onCleanup) => {
    const form = options.form();
    if (form === null) return;
    // A field typed to the saved value has nothing left to choose.
    const typing = form.valueChanges.subscribe(() => untracked(() => sync.settle(form)));
    onCleanup(() => typing.unsubscribe());
    untracked(() => sync.track(options.opensOver?.() ?? form.getRawValue()));
  });

  const receive = async (changes: readonly LiveChange[]): Promise<void> => {
    const id = options.id();
    const own = options.matches ?? ((candidate: LiveChange) => candidate.id === id);
    // A change of many records names none of them, and this one may be among them.
    const change = changes.filter((candidate) => candidate.bulk === true || own(candidate)).at(-1);
    if (change === undefined || (options.matches === undefined && id === null)) return;
    const name = change.actor?.name;
    const said = name ? { name } : {};
    // This tab's own change is taken in as another's is, but nobody is told that someone changed it: the action that
    // made it says its outcome where it was done.
    const fromHere = change.own === true;
    if (change.action.endsWith('.deleted')) {
      const says = options.deletedSays ?? { by: 'live.deleted', someone: 'live.deleted_someone' };
      if (!fromHere) {
        feedback.notice(name ? says.by : says.someone, said);
        sync.deletionSaid = change.id;
      }
      return;
    }
    await activity.quietly(options.reload);
    const form = options.form();
    const incoming = options.saved();
    if (form === null || incoming === null) return;
    if (sync.merge(form, incoming, change.actor) === 'updated' && !fromHere) {
      feedback.notice(name ? 'live.notice' : 'live.notice_someone', said);
    }
  };
  const kinds = typeof options.kind === 'string' ? [options.kind] : options.kind;
  const live = inject(LiveChanges);
  const destroyRef = inject(DestroyRef);
  // reconnect-read: the `reloadOn` below reads the record again when the connection comes back (`readAgain`).
  live.on(kinds, (changes) => void receive(changes), destroyRef);
  // What the record's answer reads beside it (`readsAgainOn`), and a shared default moved, which `reloadOn` adds and
  // which most answers read: the record is read again and merged without a word, keeping what is typed. An editor of
  // settings hears them as its own record instead, saying who moved them.
  if (!kinds.includes('setting')) {
    live.reloadOn(options.readsAgainOn ?? [], () => sync.savedBeside(), destroyRef, {
      readsAgainOnItsOwn: true,
    });
  }
  // What this tab did is already so, its answer lost (a delete that found nothing there): the page shows the record as
  // it now stands and the form takes it without a word, as the person did it, keeping what is typed. It stands on the
  // version that change moved to, so the next save is not refused as another person's, and no banner names anyone.
  live.onReadAgain(() => {
    void activity.quietly(options.reload).then(() => {
      const shown = options.form();
      const incoming = options.saved();
      if (shown !== null && incoming !== null) sync.takeOwn(shown, incoming);
    });
  }, destroyRef);

  return sync;
}
