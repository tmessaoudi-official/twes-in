// SPDX-License-Identifier: AGPL-3.0-or-later

/** How wide a page's boxes are drawn, and what the table inside one takes. */
export interface Widths {
  readonly box: number;
  readonly content: number;
}

/**
 * Widths for a spec, as jsdom draws nothing: every element is `box` wide and holds `content`, and whatever watches a
 * size is told when they change. Made before each case and taken away after it (`remove`).
 */
export class DrawnWidths {
  private now: Widths = { box: 0, content: 0 };
  private readonly watching = new Map<ResizeObserver, ResizeObserverCallback>();
  private readonly before = globalThis.ResizeObserver;

  constructor() {
    const watching = this.watching;
    const tell = (observer: ResizeObserver, told: ResizeObserverCallback): void =>
      this.tell(observer, told);
    globalThis.ResizeObserver = class implements ResizeObserver {
      constructor(private readonly told: ResizeObserverCallback) {}
      observe(): void {
        watching.set(this, this.told);
        tell(this, this.told);
      }
      unobserve(): void {
        watching.delete(this);
      }
      disconnect(): void {
        watching.delete(this);
      }
    };
    // The element's own widths stand on Element: these stand in front of them, until deleted.
    Object.defineProperties(HTMLElement.prototype, {
      clientWidth: { configurable: true, get: () => this.now.box },
      scrollWidth: { configurable: true, get: () => Math.max(this.now.box, this.now.content) },
    });
  }

  set(widths: Widths): void {
    this.now = widths;
    for (const [observer, told] of [...this.watching]) this.tell(observer, told);
  }

  remove(): void {
    this.watching.clear();
    globalThis.ResizeObserver = this.before;
    Reflect.deleteProperty(HTMLElement.prototype, 'clientWidth');
    Reflect.deleteProperty(HTMLElement.prototype, 'scrollWidth');
  }

  private tell(observer: ResizeObserver, told: ResizeObserverCallback): void {
    told([{ contentRect: { width: this.now.box } } as ResizeObserverEntry], observer);
  }
}
