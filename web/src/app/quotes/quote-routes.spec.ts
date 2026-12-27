// SPDX-License-Identifier: AGPL-3.0-or-later

import { routes } from '../app.routes';
import { textsOpenedBy } from '../shared/testing/texts-opened-by';
import { QUOTE_TEXTS } from './quote-texts';

/** An open quote's words are a part of their own: a route drawing its page without opening them shows keys. */
describe('the routes drawing an open quote', () => {
  it.each(['quotes/new', 'quotes/:quoteId'])('%s opens its words', async (path) => {
    expect(await textsOpenedBy(path, routes)).toContain(QUOTE_TEXTS);
  });
});
