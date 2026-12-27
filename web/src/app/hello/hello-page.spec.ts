// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { CompanyFacade } from '../company/company-facade';
import { InventoryApi } from '../inventory/inventory-api';
import { InvoicesFacade } from '../invoices/invoices-facade';
import { TextsParts } from '../shared/i18n/texts-part';
import { INVOICES_HOME } from '../invoices/invoices-nav';
import { todayIn } from '../shared/i18n/format';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { Session } from '../shared/session/session';
import { provideQuietFeedback } from '../shared/testing/feedback';
import type { SignedInState } from '../auth/auth-types';
import type { CompanyOption } from '../company/company-types';
import { HelloPage } from './hello-page';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      app: { name: 'twes-in' },
      auth: { logout: 'Se déconnecter' },
      hello: {
        greeting: 'Bonjour, {{name}}',
        company: 'Vous travaillez dans {{company}} en tant que {{role}}.',
        no_company: 'Aucune entreprise.',
        choose_company: "Choisissez l'entreprise dans laquelle travailler.",
        operator: 'Opérateur de la plateforme.',
        platform: 'Gérer la plateforme',
      },
      roles: { owner: 'propriétaire' },
      nav: { invoices: 'Factures', stock: 'Stock' },
      feedback: {
        retry: 'Réessayer',
        panel_failed: 'Le panneau {{panel}} n’a pas pu être lu.',
        retry_panel: 'Réessayer : {{panel}}',
      },
    });
  }
}

const owner: SignedInState = {
  user: {
    id: '1',
    email: 'owner@example.test',
    displayName: 'Amel',
    locale: 'fr',
    isPlatformOperator: false,
    demo: false,
  },
  company: {
    id: 'c1',
    name: 'Demo',
    countryCode: 'TN',
    currency: 'TND',
    locale: 'fr',
    timezone: 'Africa/Tunis',
    status: 'active',
    role: 'owner',
    access: 'full' as const,
    subscription: null,
  },
  permissions: ['*'],
  modules: ['customers'],
  mfa: {
    enrolled: false,
    required: false,
    totp: false,
    passkeys: 0,
    recoveryCodes: 0,
    passkeySignIn: false,
    passkeySignInAllowed: false,
    passkeysHere: 0,
    passkeysGone: 0,
  },
};

describe('HelloPage', () => {
  const me = signal<SignedInState | null>(owner);
  const logout = vi.fn(async () => {
    me.set(null);
  });
  const companies = signal<readonly CompanyOption[]>([]);
  const hasPermission = vi.fn().mockReturnValue(false);
  const hasModule = vi.fn().mockReturnValue(false);
  const invoices = {
    summary: signal(null).asReadonly(),
    error: signal(null).asReadonly(),
    loadSummary: vi.fn().mockResolvedValue(undefined),
  };
  const inventory = {
    levels: vi.fn().mockResolvedValue({ rows: [], total: 0 }),
    valuation: vi.fn().mockResolvedValue({ total: '0.000', estimated: false, lines: [] }),
  };

  beforeEach(async () => {
    me.set(owner);
    companies.set([]);
    logout.mockClear();
    hasPermission.mockReset().mockReturnValue(false);
    hasModule.mockReset().mockReturnValue(false);
    await TestBed.configureTestingModule({
      imports: [HelloPage],
      providers: [
        provideRouter([]),
        // The install card says through it whether the application was installed.
        ...provideQuietFeedback(),
        {
          provide: AuthFacade,
          useValue: { me: me.asReadonly(), logout, hasPermission, hasModule },
        },
        { provide: Session, useExisting: AuthFacade },
        { provide: CompanyFacade, useValue: { companies: companies.asReadonly() } },
        { provide: InvoicesFacade, useValue: invoices },
        { provide: InventoryApi, useValue: inventory },
        { provide: TextsParts, useValue: { open: vi.fn().mockResolvedValue(undefined) } },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    }).compileComponents();
  });

  async function render() {
    const fixture = TestBed.createComponent(HelloPage);
    await fixture.whenStable();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    return {
      fixture,
      el,
      text: (id: string) => el.querySelector(`[data-testid="${id}"]`)?.textContent?.trim(),
    };
  }

  it('greets the user by name and names the company and role', async () => {
    const { text } = await render();
    expect(text('greeting')).toBe('Bonjour, Amel');
    expect(text('company-line')).toBe('Vous travaillez dans Demo en tant que propriétaire.');
    // The company's day, written out in its locale: the year is enough to tell it is today's, whatever the clock.
    expect(text('home-today')).toContain(todayIn('Africa/Tunis').slice(0, 4));
  });

  it('shows the invoices panel to a reader of the business figures in a company that has them on, and to nobody else', async () => {
    const without = await render();
    // Give a panel that should not be there every chance to arrive: the same import, then a turn beyond it.
    await INVOICES_HOME[0]?.load();
    await new Promise((resolve) => setTimeout(resolve));
    without.fixture.detectChanges();
    expect(without.el.querySelector('app-invoices-home')).toBeNull();
    without.fixture.destroy();

    hasPermission.mockImplementation((permission: string) => permission === 'invoice.summary.read');
    hasModule.mockImplementation((module: string) => module === 'invoices');
    const reader = await render();
    // The panel's component arrives through a dynamic import, several turns after the first render.
    await vi.waitFor(() => {
      reader.fixture.detectChanges();
      expect(reader.el.querySelector('app-invoices-home')).not.toBeNull();
    });
    expect(invoices.loadSummary).toHaveBeenCalledWith('c1');
  });

  /**
   * A hardware shop keeping its stock saw no stock figure on its home (design review D4, « a module contributes no home
   * panel »): the stock module brings its own panel, under the stock's own gates.
   */
  it('shows the stock panel to a reader of the stock in a company that keeps it, and to nobody else', async () => {
    const without = await render();
    await new Promise((resolve) => setTimeout(resolve));
    without.fixture.detectChanges();
    expect(without.el.querySelector('app-stock-home')).toBeNull();
    without.fixture.destroy();

    hasPermission.mockImplementation((permission: string) => permission === 'stock.read');
    hasModule.mockImplementation((module: string) => module === 'inventory');
    const reader = await render();
    await vi.waitFor(() => {
      reader.fixture.detectChanges();
      expect(reader.el.querySelector('app-stock-home')).not.toBeNull();
    });
    expect(reader.el.querySelector('app-invoices-home')).toBeNull();
  });

  // One chunk lost on a dropped connection kept every other panel off the home, with nothing said.
  it('shows the panels that loaded, and says the one that could not be, which « Réessayer » loads', async () => {
    hasPermission.mockImplementation((permission: string) =>
      ['stock.read', 'invoice.summary.read'].includes(permission),
    );
    hasModule.mockImplementation((module: string) => ['inventory', 'invoices'].includes(module));
    const load = vi.spyOn(INVOICES_HOME[0]!, 'load').mockRejectedValue(new Error('offline'));
    try {
      const { fixture, el, text } = await render();
      await vi.waitFor(() => {
        fixture.detectChanges();
        expect(el.querySelector('app-stock-home')).not.toBeNull();
      });
      expect(el.querySelector('app-invoices-home')).toBeNull();
      expect(text('home-panel-failed-invoices')).toContain(
        'Le panneau Factures n’a pas pu être lu.',
      );
      expect(el.querySelector('[data-testid="home-panel-failed-stock"]')).toBeNull();

      load.mockRestore();
      const retry = el.querySelector<HTMLElement>('[data-testid="home-panel-retry-invoices"]')!;
      expect(retry.getAttribute('aria-label')).toBe('Réessayer : Factures');
      retry.click();
      await vi.waitFor(() => {
        fixture.detectChanges();
        expect(el.querySelector('app-invoices-home')).not.toBeNull();
      });
      expect(el.querySelector('[data-testid="home-panel-failed-invoices"]')).toBeNull();
      expect(el.querySelector('app-stock-home')).not.toBeNull();
    } finally {
      load.mockRestore();
    }
  });

  it('lays its panels on twelve columns, a half-width panel taking half of them from a laptop up', async () => {
    hasPermission.mockImplementation((permission: string) =>
      ['stock.read', 'invoice.summary.read'].includes(permission),
    );
    hasModule.mockImplementation((module: string) => ['inventory', 'invoices'].includes(module));
    const { fixture, el } = await render();
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(el.querySelector('app-stock-home')).not.toBeNull();
    });

    const grid = el.querySelector('[data-testid="home-panels"]')!;
    expect(grid.classList).toContain('grid-cols-12');
    const slotOf = (selector: string) => el.querySelector(selector)!.closest('[data-panel]')!;
    expect(slotOf('app-invoices-home').classList).toContain('col-span-12');
    expect(slotOf('app-invoices-home').className).not.toMatch(/lg:col-span-6/);
    expect(slotOf('app-stock-home').classList).toContain('col-span-12');
    expect(slotOf('app-stock-home').classList).toContain('lg:col-span-6');
  });

  it('says so when the user has no company, and shows the operator line', async () => {
    me.set({
      ...owner,
      user: { ...owner.user, isPlatformOperator: true },
      company: null,
      permissions: [],
    });
    const { text } = await render();
    expect(text('company-line')).toBe('Aucune entreprise.');
    expect(text('operator-line')).toBe('Opérateur de la plateforme.');
    expect(text('home-today')).toBeUndefined();
  });

  /**
   * Belonging to no company and belonging to several without having chosen one are different states, and the home
   * page used to tell an owner of three companies that they were a member of none (design review, 2026-09-19).
   */
  it('tells a member of companies to choose one, rather than that they have none', async () => {
    companies.set([
      {
        id: 'c1',
        name: 'Demo',
        status: 'active',
        role: 'owner',
        pinned: false,
        logoVersion: null,
        supportAccessUntil: null,
        supportAccessReason: null,
        access: 'full',
      },
      {
        id: 'c2',
        name: 'Atelier',
        status: 'active',
        role: 'owner',
        pinned: false,
        logoVersion: null,
        supportAccessUntil: null,
        supportAccessReason: null,
        access: 'full',
      },
    ]);
    me.set({ ...owner, company: null, permissions: [] });

    const { text } = await render();

    expect(text('company-line')).toBe("Choisissez l'entreprise dans laquelle travailler.");
  });

  it('offers the platform page to an operator, and to nobody else', async () => {
    const asOwner = await render();
    expect(asOwner.el.querySelector('[data-testid="hello-platform-link"]')).toBeNull();
    asOwner.fixture.destroy();

    me.set({ ...owner, user: { ...owner.user, isPlatformOperator: true } });
    const asOperator = await render();
    const link = asOperator.el.querySelector('[data-testid="hello-platform-link"]');
    expect(link?.getAttribute('href')).toBe('/platform');
    expect(link?.textContent?.trim()).toBe('Gérer la plateforme');
    expect(link?.classList).toContain('mat-mdc-outlined-button');
  });
});
