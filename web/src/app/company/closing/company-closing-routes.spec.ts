// SPDX-License-Identifier: AGPL-3.0-or-later

import { routes } from '../../app.routes';
import { textsOpenedBy } from '../../shared/testing/texts-opened-by';
import { COMPANY_CLOSING_TEXTS } from './company-closing-texts';

/**
 * The closing's words are a part of their own, opened into the root: every page drawing them opens them on its route,
 * or it shows keys. The awaiting page offers « Fermer l'entreprise », the profile draws the closing's section, and
 * /company/closing is the closed periods' page.
 */
describe('the routes drawing the closing’s words', () => {
  it.each(['awaiting-approval', 'company/profile', 'company/closing'])(
    '%s opens them',
    async (path) => {
      expect(await textsOpenedBy(path, routes)).toContain(COMPANY_CLOSING_TEXTS);
    },
  );
});
