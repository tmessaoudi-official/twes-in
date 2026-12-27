// SPDX-License-Identifier: AGPL-3.0-or-later

import { offeredEstablishments } from './establishment-choices';

describe('offeredEstablishments', () => {
  const open = { id: 'a', isActive: true };
  const closed = { id: 'b', isActive: false };

  it('leaves out those switched off, but the one its record already names', () => {
    expect(offeredEstablishments([open, closed])).toEqual([open]);
    expect(offeredEstablishments([open, closed], 'b')).toEqual([open, closed]);
    expect(offeredEstablishments([open, closed], 'a')).toEqual([open]);
  });
});
