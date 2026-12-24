// SPDX-License-Identifier: AGPL-3.0-or-later

import { DOCUMENT } from '@angular/common';
import {
  computed,
  DestroyRef,
  effect,
  inject,
  Injectable,
  type Signal,
  signal,
  untracked,
} from '@angular/core';
import type { CanDeactivateFn, Route } from '@angular/router';
import { defer, firstValueFrom, map, type Observable, of, switchMap, tap } from 'rxjs';
import type { ActionConfirm } from '../actions/screen-action';
import type { ConfirmDialog } from '../ui/confirm-dialog';
import { LazyDialog } from '../ui/lazy-dialog';

/**
 * What is typed and not saved, anywhere on the page (row 45). Every record page counts its own through
 * `unsavedChanges`, which declares it here, so no page has to remember to take part and a page added later is
 * covered by the fact that it counts at all.
 */
@Injectable({ providedIn: 'root' })
export class UnsavedChanges {
  private readonly dialogs = inject(LazyDialog);
  private readonly sources = signal<readonly Signal<number>[]>([]);
  /** The question the next navigation asks is already answered: consumed by that navigation alone. */
  private answered = false;
  /** The next question is asked because the session ended, not because the person chose to go. */
  private ended = false;

  /** How many fields on the page hold something other than what was last saved. */
  readonly count: Signal<number> = computed(() =>
    this.sources().reduce((total, source) => total + source(), 0),
  );

  constructor() {
    // Closing or reloading the tab takes the page down with no navigation to guard: the browser's own question holds
    // it, registered only while something is unsaved, so a clean page never asks. Its words are the browser's.
    const view = inject(DOCUMENT).defaultView;
    effect((onCleanup) => {
      if (view === null || this.count() === 0) return;
      const hold = (event: BeforeUnloadEvent) => event.preventDefault();
      view.addEventListener('beforeunload', hold);
      onCleanup(() => view.removeEventListener('beforeunload', hold));
    });
  }

  /** Must be called from an injection context: the count lives exactly as long as the page that counts it. */
  declare(source: Signal<number>): void {
    this.sources.update((sources) => [...sources, source]);
    inject(DestroyRef).onDestroy(() => {
      this.sources.update((sources) => sources.filter((each) => each !== source));
      // What was answered was about the page now gone. A route with no leave question consumes nothing, and left
      // standing it would answer for the next page.
      if (!this.hasSources()) this.answered = this.ended = false;
    });
  }

  /**
   * The page saved and is now going to the record it created. Its form still holds what was typed while what it
   * compares against is the API's answer, and that difference is not unsaved work — the record exists. The next
   * question is always the one that navigation asks, and it consumes this.
   */
  savedAndLeaving(): void {
    this.answered = this.hasSources();
  }

  /**
   * The session ended and the shell is sending the person to sign in: the question that navigation asks says so,
   * rather than asking as if they had chosen to go. Staying keeps the page, to copy what was typed; saving cannot.
   */
  sessionEnded(): void {
    this.ended = this.hasSources();
  }

  /** Whether a page counts something: with none, nothing is asked and an answer kept would be the next page's. */
  private hasSources(): boolean {
    return untracked(this.sources).length > 0;
  }

  /**
   * Whether the person may leave. Nothing unsaved is not a question — asking on a page nobody changed is how a
   * person learns to dismiss the question without reading it, and then loses the one that mattered. `typed` is how
   * much is unsaved in what is left: the whole page, or the one panel being folded.
   */
  confirmLeave(typed: number = this.count()): Observable<boolean> {
    const ended = this.ended;
    this.ended = false;
    if (this.answered) {
      this.answered = false;
      return of(true);
    }
    if (typed === 0) return of(true);

    // The guard sits on the first page through the routes; the dialog is fetched the first time it is needed.
    // Deferred: the question is asked when the navigation subscribes, never by building the answer.
    return defer(() =>
      this.dialogs.open<ConfirmDialog, ActionConfirm, boolean>(
        async () => (await import('../ui/confirm-dialog')).ConfirmDialog,
        {
          // Typed work that was never saved cannot be got back, so leaving it is definitive.
          data: {
            kind: 'definitif',
            title: ended ? 'auth.login.session_expired' : 'form.leave.title',
            message: 'form.leave.message',
            confirmLabel: 'form.leave.leave',
            keepLabel: 'form.leave.stay',
          },
          autoFocus: 'dialog',
        },
      ),
    ).pipe(
      switchMap((ref) => ref.afterClosed()),
      map((answer) => answer === true),
    );
  }

  /**
   * Runs what drops `typed` changes, such as another row opened over the editor being written in, once the person
   * agreed to lose them; with nothing typed it runs at once. Answers whether it ran.
   */
  async leaving(typed: number, go: () => void): Promise<boolean> {
    if (typed > 0 && !(await firstValueFrom(this.confirmLeave(typed)))) return false;
    go();
    return true;
  }

  /**
   * For a way out that takes the page down before it navigates (signing out): the page still counts what was typed
   * when the navigation that follows asks, so a yes here answers that question too, and the person is asked once.
   */
  confirmLeaveBeforeNavigating(): Observable<boolean> {
    const unsaved = this.count() > 0;
    return this.confirmLeave().pipe(
      tap((leave) => {
        if (leave && unsaved) this.answered = true;
      }),
    );
  }
}

/** Angular asks this before it takes a page off screen. */
export const unsavedGuard: CanDeactivateFn<unknown> = () => inject(UnsavedChanges).confirmLeave();

/**
 * Puts the guard on every route given, rather than on each one by hand: a record page added later would otherwise
 * be unguarded, and nothing would say so — the whole class of defect this project keeps finding in checks that
 * enumerate by list. A route that already names its own `canDeactivate` keeps it and gains this one.
 */
export function guardUnsaved(routes: readonly Route[]): Route[] {
  return routes.map((route) => ({
    ...route,
    canDeactivate: [...(route.canDeactivate ?? []), unsavedGuard],
    ...(route.children === undefined ? {} : { children: guardUnsaved(route.children) }),
  }));
}
