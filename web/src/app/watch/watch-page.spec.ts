// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { LiveChanges } from '../shared/realtime/live-changes';
import { SESSION_KINDS } from '../shared/session/session-kinds';
import { WatchFacade } from './watch-facade';
import { WatchPage } from './watch-page';
import type { WatchError, WatchSummary } from './watch-types';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      watch: {
        none: 'Rien à surveiller.',
        open: 'Ouvrir',
        errors: { unavailable: 'Indisponible.' },
        subjects: {
          'invoices.late_customer': { title: 'Clients en retard', hint: 'Relancez-les.' },
          'stock.lot_expired': { title: 'Lots périmés', hint: 'À sortir du stock.' },
          'stock.below_zero': {
            title: 'Sous zéro',
            hint: 'Comptez ce qui s’y trouve.',
            hint_reader: 'Un comptage le remet juste ; il revient à qui peut modifier le stock.',
          },
        },
      },
    });
  }
}

const summary: WatchSummary = {
  count: 4437,
  subjects: [
    { kind: 'invoices.late_customer', count: 212 },
    { kind: 'stock.lot_expired', count: 9 },
    { kind: 'stock.below_zero', count: 0 },
    { kind: 'future.kind', count: 4216 },
  ],
  readAgainIn: 86400,
};

// docs/SPEC.md § 7, the subject pages: « À surveiller » is one card per subject with its count; the rows are a page away.
describe('WatchPage', () => {
  const current = signal<WatchSummary | null>(null);
  const failed = signal<WatchError | null>(null);
  const facade = { summary: current.asReadonly(), error: failed.asReadonly(), load: vi.fn() };
  const live = { reloadOn: vi.fn(), onReconnected: vi.fn() };
  let may: (permission: string) => boolean = () => true;
  let fixture: ComponentFixture<WatchPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(WatchPage);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    current.set(summary);
    failed.set(null);
    facade.load.mockReset().mockResolvedValue(undefined);
    live.reloadOn.mockReset();
    may = () => true;
    TestBed.configureTestingModule({
      imports: [WatchPage],
      providers: [
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: WatchFacade, useValue: facade },
        { provide: LiveChanges, useValue: live },
        {
          provide: AuthFacade,
          useValue: {
            me: () => ({ company: { id: 'k1' } }),
            hasPermission: (permission: string) => may(permission),
          },
        },
      ],
    });
  });

  it('reads the summary for the working company and again when what it watches changes', async () => {
    await open();

    expect(facade.load).toHaveBeenCalledWith('k1');
    const [kinds, reload] = live.reloadOn.mock.calls[0]!;
    expect(kinds).toEqual(
      expect.arrayContaining(['invoice', 'payment_instrument', 'stock', 'expense', 'invitation']),
    );
    // Its subjects are filtered by the reader's role and modules: a role changed must move them at once.
    expect(kinds).toEqual(expect.arrayContaining([...SESSION_KINDS]));
    reload();
    expect(facade.load).toHaveBeenCalledTimes(2);
  });

  it('draws one card per subject it knows, with its count and a link to its table', async () => {
    await open();

    const late = q('watch-subject-invoices.late_customer')!;
    expect(late.textContent).toContain('Clients en retard');
    expect(late.querySelector('[data-testid="watch-subject-count"]')?.textContent?.trim()).toBe(
      '212',
    );
    expect(late.getAttribute('href')).toBe('/watch/invoices.late_customer');
    expect(q('watch-subject-stock.lot_expired')?.textContent).toContain('Lots périmés');
  });

  it('leaves out a subject this screen does not know yet, rather than drawing it blank', async () => {
    await open();

    expect(q('watch-subject-future.kind')).toBeNull();
    expect(fixture.nativeElement.querySelectorAll('[data-testid="watch-subjects"] li').length).toBe(
      3,
    );
  });

  // The hint asks to count only a reader who may; another is told who does it.
  it('tells a reader who may count to count', async () => {
    await open();

    expect(q('watch-subject-stock.below_zero')?.textContent).toContain(
      'Comptez ce qui s’y trouve.',
    );
  });

  it('tells a reader who may not count who does, rather than to count', async () => {
    may = (permission) => permission !== 'stock.write';
    await open();

    const card = q('watch-subject-stock.below_zero')?.textContent ?? '';
    expect(card).toContain('il revient à qui peut modifier le stock');
    expect(card).not.toContain('Comptez');
  });

  it('says there is nothing to watch when nothing is', async () => {
    current.set({ count: 0, subjects: [], readAgainIn: 86400 });
    await open();

    expect(q('watch-none')?.textContent).toContain('Rien à surveiller.');
    expect(q('watch-subjects')).toBeNull();
  });

  it('says so when the summary cannot be read', async () => {
    failed.set({ unknown: 'quota_spent' });
    await open();

    expect(q('watch-error')?.textContent).toContain('Indisponible.');
    expect(q('watch-error')?.textContent).toContain('feedback.unknown_refusal');
  });

  it('offers to read the summary again when it could not be read', async () => {
    failed.set('network');
    await open();
    expect(facade.load).toHaveBeenCalledTimes(1);

    q('watch-retry')?.click();
    await fixture.whenStable();

    expect(facade.load).toHaveBeenCalledTimes(2);
    expect(facade.load).toHaveBeenLastCalledWith('k1');
  });
});
