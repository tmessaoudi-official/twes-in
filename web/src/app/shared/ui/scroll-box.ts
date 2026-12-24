// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  afterNextRender,
  computed,
  DestroyRef,
  Directive,
  effect,
  ElementRef,
  inject,
  input,
  linkedSignal,
  type Signal,
  signal,
} from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { TranslateService } from '@ngx-translate/core';
import { WINDOW_CLASS } from './window-class';

/**
 * A box that scrolls sideways what is wider than it, a table above all. While part of it is out of sight the box takes
 * the keyboard's focus, so the arrow keys reach that part, and says what it holds; while all of it shows, it is no stop
 * on the way and no landmark. `scrollers-contain.sh` holds every sideways scroller to it.
 */
@Directive({
  selector: '[appScrollBox]',
  host: {
    '[attr.tabindex]': 'needed() === null ? null : 0',
    '[attr.role]': "needed() === null ? null : 'region'",
    '[attr.aria-label]': 'needed() === null ? null : name()',
  },
})
export class ScrollBox {
  /** What the box holds, in the reader's language. */
  readonly name = input.required<string>({ alias: 'appScrollBox' });

  private readonly wider = signal<number | null>(null);
  /** The width its content takes while the box is too narrow for it; null while all of it shows. */
  readonly needed = this.wider.asReadonly();

  constructor() {
    const box = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
    // A pixel of rounding hides nothing.
    const measure = (): void =>
      this.wider.set(box.scrollWidth > box.clientWidth + 1 ? box.scrollWidth : null);
    whileDrawn(measure, () => [box, ...box.children]);
  }
}

/**
 * Whether a document's lines are read as rows, one under another, rather than as a table: on a phone, and wherever the
 * table would be cut, which its total at the end of each line is first to be. How wide the table must be depends on the
 * words and the figures, so it is measured, and drawn again once the host is that wide, or the lines or the language
 * changed. For a component whose host is a block holding `box` and nothing beside it.
 */
export function rowsWhenNarrow(
  box: Signal<ScrollBox | undefined>,
  lines: () => unknown,
): Signal<boolean> {
  const windowClass = inject(WINDOW_CLASS);
  const host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  const language = toSignal(inject(TranslateService).onLangChange);
  const needed = linkedSignal<unknown, number | null>({
    source: () => [lines(), language()],
    computation: () => null,
  });
  const width = signal(0);
  whileDrawn(
    () => width.set(host.clientWidth),
    () => [host],
  );
  effect(() => {
    const cut = box()?.needed() ?? null;
    if (cut !== null) needed.set(cut);
  });
  return computed(() => {
    const table = needed();
    return windowClass() === 'compact' || (table !== null && width() < table);
  });
}

/** Measures once drawn, before the page is painted, then whenever one of these elements changes size. */
function whileDrawn(measure: () => void, watched: () => readonly Element[]): void {
  const destroyed = inject(DestroyRef);
  afterNextRender({
    read: () => {
      measure();
      // jsdom, where the component specs run, has no ResizeObserver; a browser always has one.
      if (typeof ResizeObserver === 'undefined') return;
      const observer = new ResizeObserver(measure);
      for (const element of watched()) observer.observe(element);
      destroyed.onDestroy(() => observer.disconnect());
    },
  });
}
