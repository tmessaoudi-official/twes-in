// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter, Router, RouterLink } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
  TranslatePipe,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { SignedOutLayout } from '../auth/signed-out-layout';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { provideStillAppearance } from '../shared/testing/appearance';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { ClosedAccountPage } from './closed-account-page';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({ legal: { back: 'Retour' } });
  }
}

/** The account page itself has its own spec; here it stands in, so this one reads the frame around it. */
@Component({ selector: 'app-account-page', template: '<p data-testid="account-page"></p>' })
class AccountPageStub {}

@Component({ selector: 'app-shell-account-page', template: '' })
class ShellAccountPage {}

@Component({ selector: 'app-members-page', template: '' })
class MembersPage {}

describe('ClosedAccountPage', () => {
  const closed = signal(true);
  const me = signal<object | null>({ company: { id: 'c1' } });
  const auth = {
    me,
    companyClosed: () => closed(),
    checkSession: vi.fn(async () => undefined),
  };

  beforeEach(async () => {
    closed.set(true);
    await TestBed.configureTestingModule({
      imports: [ClosedAccountPage],
      providers: [
        provideRouter([]),
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        provideStillAppearance(),
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    })
      .overrideComponent(ClosedAccountPage, {
        set: { imports: [SignedOutLayout, AccountPageStub, RouterLink, TranslatePipe] },
      })
      .compileComponents();
  });

  it('draws « Mon compte » outside the shell, with the way back to the waiting page', async () => {
    const fixture = TestBed.createComponent(ClosedAccountPage);
    await fixture.whenStable();
    const el = fixture.nativeElement as HTMLElement;

    expect(el.querySelector('[data-testid="account-page"]')).not.toBeNull();
    const back = el.querySelector<HTMLAnchorElement>('[data-testid="closed-account-back"]');
    expect(back?.getAttribute('href')).toBe('/awaiting-approval');
    expect(back?.textContent).toContain('Retour');
  });

  /** The page where the router draws it, at the address the shell's own « Mon compte » has too. */
  async function open(): Promise<RouterTestingHarness> {
    TestBed.inject(Router).resetConfig([
      { path: 'account', canMatch: [() => closed()], component: ClosedAccountPage },
      { path: 'account', component: ShellAccountPage },
      {
        path: 'members',
        loadComponent: () =>
          new Promise<typeof MembersPage>((resolve) => setTimeout(() => resolve(MembersPage), 20)),
      },
    ]);
    const harness = await RouterTestingHarness.create('/account');
    expect(harness.routeNativeElement?.tagName).toBe('APP-CLOSED-ACCOUNT-PAGE');
    return harness;
  }

  // Both pages stand at one address, and the router ignores a navigation to the address already open.
  it('goes into the shell’s own « Mon compte » once the company opens', async () => {
    const harness = await open();

    closed.set(false);
    me.set({ company: { id: 'c1' } });

    await vi.waitFor(() =>
      expect(harness.routeNativeElement?.tagName).toBe('APP-SHELL-ACCOUNT-PAGE'),
    );
  });

  // « Transmettre » and « Fermer » switch to another company, which opens the session this page waits for: the page
  // left for the shell's « Mon compte » over the page just asked for.
  it('lets the page its own content asked for win once the switch opens a company', async () => {
    const harness = await open();
    const router = TestBed.inject(Router);

    // As `CompanyFacade.switchTo` does: the session is held, then the page asks for the next one.
    closed.set(false);
    me.set({ company: { id: 'c2' } });
    const arrived = Promise.resolve().then(() => router.navigateByUrl('/members'));

    expect(await arrived).toBe(true);
    await harness.fixture.whenStable();
    expect(router.url).toBe('/members');
    expect(harness.routeNativeElement?.tagName).toBe('APP-MEMBERS-PAGE');
  });

  it('opens the application after all when the page its content asked for is refused', async () => {
    const harness = await open();
    const router = TestBed.inject(Router);
    router.config.push({
      path: 'refused',
      canActivate: [() => new Promise<boolean>((resolve) => setTimeout(() => resolve(false), 20))],
      component: MembersPage,
    });

    closed.set(false);
    me.set({ company: { id: 'c2' } });
    void Promise.resolve().then(() => router.navigateByUrl('/refused'));

    await vi.waitFor(() =>
      expect(harness.routeNativeElement?.tagName).toBe('APP-SHELL-ACCOUNT-PAGE'),
    );
  });
});
