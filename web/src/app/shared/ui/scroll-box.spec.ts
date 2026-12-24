// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component, signal, viewChild } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslateService } from '@ngx-translate/core';
import { DrawnWidths } from '../testing/drawn-widths';
import { rowsWhenNarrow, ScrollBox } from './scroll-box';
import { WINDOW_CLASS, type WindowClass } from './window-class';

@Component({
  imports: [ScrollBox],
  template: `<div appScrollBox="Lignes" data-testid="box"><table></table></div>`,
})
class Boxed {}

@Component({
  imports: [ScrollBox],
  template: `
    @if (rows()) {
      <ol></ol>
    } @else {
      <div appScrollBox="Lignes"><table></table></div>
    }
  `,
})
class Lines {
  readonly lines = signal(['a']);
  private readonly box = viewChild(ScrollBox);
  protected readonly rows = rowsWhenNarrow(this.box, this.lines);
}

describe('ScrollBox', () => {
  let widths: DrawnWidths;
  beforeEach(() => (widths = new DrawnWidths()));
  afterEach(() => widths.remove());

  it('takes the keyboard’s focus and a name while what it holds is wider than it, and only then', async () => {
    widths.set({ box: 800, content: 900 });
    const fixture = TestBed.createComponent(Boxed);
    await fixture.whenStable();
    const box = (fixture.nativeElement as HTMLElement).querySelector('[data-testid="box"]')!;

    expect(box.getAttribute('tabindex')).toBe('0');
    expect(box.getAttribute('role')).toBe('region');
    expect(box.getAttribute('aria-label')).toBe('Lignes');

    widths.set({ box: 900, content: 900 });
    await fixture.whenStable();
    expect(box.hasAttribute('tabindex')).toBe(false);
    expect(box.hasAttribute('role')).toBe(false);
    expect(box.hasAttribute('aria-label')).toBe(false);
  });
});

describe('rowsWhenNarrow', () => {
  let widths: DrawnWidths;
  beforeEach(() => (widths = new DrawnWidths()));
  afterEach(() => widths.remove());
  const windowClass = signal<WindowClass>('expanded');

  async function lines() {
    windowClass.set('expanded');
    TestBed.configureTestingModule({
      providers: [provideTranslateService(), { provide: WINDOW_CLASS, useValue: windowClass }],
    });
    const fixture = TestBed.createComponent(Lines);
    await fixture.whenStable();
    return {
      fixture,
      drawn: () =>
        (fixture.nativeElement as HTMLElement).querySelector('table, ol')?.tagName.toLowerCase(),
    };
  }

  it('keeps the table where all of it shows', async () => {
    widths.set({ box: 900, content: 900 });
    const { drawn } = await lines();
    expect(drawn()).toBe('table');
  });

  it('draws rows on a phone, whatever the table would take', async () => {
    widths.set({ box: 900, content: 900 });
    const { fixture, drawn } = await lines();
    windowClass.set('compact');
    await fixture.whenStable();
    expect(drawn()).toBe('ol');
  });

  it('draws rows on any window whose table would be cut, and the table again once there is room', async () => {
    widths.set({ box: 640, content: 780 });
    const { fixture, drawn } = await lines();
    expect(drawn()).toBe('ol');

    widths.set({ box: 779, content: 780 });
    await fixture.whenStable();
    expect(drawn()).toBe('ol');

    widths.set({ box: 780, content: 780 });
    await fixture.whenStable();
    expect(drawn()).toBe('table');
  });

  it('measures again when the lines change, as shorter ones may fit', async () => {
    widths.set({ box: 640, content: 780 });
    const { fixture, drawn } = await lines();
    expect(drawn()).toBe('ol');

    widths.set({ box: 640, content: 600 });
    fixture.componentInstance.lines.set(['b']);
    await fixture.whenStable();
    expect(drawn()).toBe('table');
  });
});
