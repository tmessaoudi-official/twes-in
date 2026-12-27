// SPDX-License-Identifier: AGPL-3.0-or-later

import { NgComponentOutlet } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  isDevMode,
  signal,
  type Type,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { RoleKeyPipe } from '../shared/i18n/role-key';
import { AuthFacade } from '../auth/auth-facade';
import { CompanyFacade } from '../company/company-facade';
import { formatLongDay, todayIn } from '../shared/i18n/format';
import { FormatFacade } from '../shared/i18n/format-facade';
import { PanelFailed } from '../shared/feedback/panel-failed';
import { HOME_PANELS, type HomePanel } from '../shell/home-manifest';
import { visibleEntries } from '../shell/nav-manifest';

/** A panel on the home, its component null when its code could not be fetched. */
interface ShownPanel {
  readonly key: string;
  readonly titleKey: string;
  readonly half: boolean;
  readonly component: Type<unknown> | null;
}

/**
 * The signed-in home page: the company's day, a greeting, and the panels each switched-on module declares for it
 * (shell/home-manifest.ts), under the same gates as its navigation. The shell carries the chrome around it.
 */
@Component({
  selector: 'app-hello-page',
  imports: [
    MatButtonModule,
    PanelFailed,
    TranslatePipe,
    RoleKeyPipe,
    RouterLink,
    NgComponentOutlet,
  ],
  templateUrl: './hello-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class HelloPage {
  private readonly auth = inject(AuthFacade);
  private readonly format = inject(FormatFacade);
  private readonly companies = inject(CompanyFacade);

  protected readonly me = this.auth.me;
  /**
   * Whether this person belongs to companies but is working in none of them, which is not the same as belonging to
   * none: a login only picks a company when there is exactly one to pick (ChooseWorkingCompany).
   */
  protected readonly mustChooseCompany = computed(
    () => this.me()?.company == null && this.companies.companies().length > 0,
  );
  protected readonly today = computed(() => {
    const company = this.me()?.company;
    return company ? formatLongDay(todayIn(company.timezone), this.format.locale()) : null;
  });
  private readonly panels = computed(() =>
    this.me() === null
      ? []
      : visibleEntries(
          HOME_PANELS,
          (permission) => this.auth.hasPermission(permission),
          isDevMode(),
          (module) => this.auth.hasModule(module),
        ),
  );
  /**
   * The shown panels, once each loaded or failed to, each with its place on the home's twelve columns: the whole row on a
   * phone and a tablet, half of it from a laptop up for a half-width panel.
   */
  protected readonly shown = signal<readonly ShownPanel[]>([]);

  constructor() {
    let asked = 0;
    effect(async () => {
      const panels = this.panels();
      const ask = ++asked;
      const shown = await Promise.all(
        panels.map(async (panel) => ({
          key: panel.key,
          titleKey: panel.titleKey,
          half: panel.span === 'half',
          component: await componentOf(panel),
        })),
      );
      // A later change of company or permissions may have asked again while these loaded; its answer wins.
      if (ask === asked) this.shown.set(shown);
    });
  }

  /** « Réessayer » on a panel whose code could not be fetched: that one alone, the others staying as they are. */
  protected async retry(key: string): Promise<void> {
    const panel = this.panels().find((each) => each.key === key);
    if (panel === undefined) return;
    const component = await componentOf(panel);
    this.shown.update((shown) =>
      shown.map((each) => (each.key === key ? { ...each, component } : each)),
    );
  }
}

/** Each panel settles on its own, so one whose code could not be fetched keeps none of the others off the home. */
async function componentOf(panel: HomePanel): Promise<Type<unknown> | null> {
  try {
    return await panel.load();
  } catch {
    // failure-kept: said in the panel's place, with « Réessayer ».
    return null;
  }
}
