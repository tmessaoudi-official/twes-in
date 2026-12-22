// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { editorOnAddress } from './editor-address';

interface Unit {
  readonly id: string;
  readonly name: string;
}

const UNITS: readonly Unit[] = [
  { id: 'a', name: 'Kilogram' },
  { id: 'b', name: 'Litre' },
];

/** A list page whose editor opens over the list, as the units' does. */
@Component({
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<p data-testid="editing">{{ shown() }}</p>`,
})
class UnitsPage {
  readonly rows = signal<readonly Unit[] | null>(null);
  readonly editing = signal<Unit | 'new' | null>(null);
  readonly opened: string[] = [];
  /** Whether the person chooses to stay on the row being typed in. */
  stays = false;
  readonly address = editorOnAddress<Unit>({
    rows: this.rows,
    editing: this.editing,
    open: async (row) => {
      if (this.stays) return false;
      this.opened.push(row.id);
      this.editing.set(row);
      return true;
    },
  });

  shown(): string {
    const editing = this.editing();
    return editing === null ? 'none' : editing === 'new' ? 'new' : editing.id;
  }
}

async function at(url: string) {
  TestBed.configureTestingModule({
    providers: [provideRouter([{ path: 'units', component: UnitsPage }])],
  });
  const harness = await RouterTestingHarness.create();
  const page = await harness.navigateByUrl(url, UnitsPage);
  return { harness, page, router: TestBed.inject(Router) };
}

describe('editorOnAddress, an editor a list opens named in its address', () => {
  it('makes the row’s name a link to the list with the row named', async () => {
    const { page } = await at('/units');

    expect(page.address.link?.(UNITS[1]!)).toEqual([]);
    expect(page.address.linkQuery?.(UNITS[1]!)).toEqual({ open: 'b' });
  });

  it('opens the row the address names once the list holds it, and once only', async () => {
    const { harness, page } = await at('/units?open=b');
    expect(page.opened).toEqual([]);

    page.rows.set(UNITS);
    await harness.fixture.whenStable();
    page.rows.set([...UNITS]);
    await harness.fixture.whenStable();

    expect(page.opened).toEqual(['b']);
    expect(page.shown()).toBe('b');
  });

  it('opens nothing for a row the list does not hold', async () => {
    const { harness, page } = await at('/units?open=gone');
    page.rows.set(UNITS);
    await harness.fixture.whenStable();

    expect(page.opened).toEqual([]);
  });

  it('forgets the row when its editor closes, keeping the rest of the address', async () => {
    const { harness, page, router } = await at('/units?q=litre&open=b');
    page.rows.set(UNITS);
    await harness.fixture.whenStable();
    page.editing.set(null);
    await harness.fixture.whenStable();

    expect(router.url).toBe('/units?q=litre');
  });

  it.each([
    ['another row opened by its action is named instead', UNITS[0]!, '/units?open=a'],
    ['a new record leaves no row named', 'new' as const, '/units'],
  ])('keeps the address to what is open: %s', async (_case, opened, url) => {
    const { harness, page, router } = await at('/units?open=b');
    page.rows.set(UNITS);
    await harness.fixture.whenStable();
    page.editing.set(opened);
    await harness.fixture.whenStable();

    expect(router.url).toBe(url);
    expect(page.shown()).toBe(opened === 'new' ? 'new' : opened.id);
  });

  it('names the row still open once the person stays on it, and asks again at the next press', async () => {
    const { harness, page, router } = await at('/units?open=b');
    page.rows.set(UNITS);
    await harness.fixture.whenStable();
    page.stays = true;
    await router.navigateByUrl('/units?open=a');
    await harness.fixture.whenStable();
    await vi.waitFor(() => expect(router.url).toBe('/units?open=b'));
    expect(page.shown()).toBe('b');

    page.stays = false;
    await router.navigateByUrl('/units?open=a');
    await harness.fixture.whenStable();
    expect(page.shown()).toBe('a');
  });
});
