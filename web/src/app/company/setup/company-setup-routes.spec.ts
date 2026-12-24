// SPDX-License-Identifier: AGPL-3.0-or-later

import { routes } from '../../app.routes';
import { textsOpenedBy } from '../../shared/testing/texts-opened-by';
import { COMPANY_SETUP_TEXTS } from './company-setup-texts';

/** The words these pages say alone are a part of their own: a route that does not open it draws a page of keys. */
describe('the routes drawing the company’s setup', () => {
  it.each([
    'company/establishments',
    'company/numbering',
    'company/custom-fields',
    'company/modules',
  ])('%s opens their words', async (path) => {
    expect(await textsOpenedBy(path, routes)).toContain(COMPANY_SETUP_TEXTS);
  });
});
