// SPDX-License-Identifier: AGPL-3.0-or-later
import { Component, inject } from '@angular/core';
import { RouterOutlet } from '@angular/router';
import { SessionEnd } from './auth/session-end/session-end';
import { NewVersionBanner } from './shared/build/new-version-banner';

/**
 * The root is the router: signed-in pages sit inside the shell (shell/app-shell), the pages before sign-in in their own
 * layout. Above both, the banner that says a new build is out, and what takes any page to sign in once its session ended.
 */
@Component({
  selector: 'app-root',
  imports: [NewVersionBanner, RouterOutlet],
  template: '<app-new-version-banner /><router-outlet />',
})
export class App {
  constructor() {
    inject(SessionEnd);
  }
}
