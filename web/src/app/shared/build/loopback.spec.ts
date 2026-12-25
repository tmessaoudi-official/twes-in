// SPDX-License-Identifier: AGPL-3.0-or-later

import { isLoopback } from './loopback';

describe('isLoopback', () => {
  it.each(['localhost', 'LOCALHOST', 'app.localhost', '127.0.0.1', '127.8.9.10', '[::1]'])(
    'knows %s as the computer itself',
    (hostname) => expect(isLoopback(hostname)).toBe(true),
  );

  it.each(['192.168.1.20', 'shop-pc.tail1234.ts.net', 'localhost.example.com', '1127.0.0.1'])(
    'takes %s for an address others reach',
    (hostname) => expect(isLoopback(hostname)).toBe(false),
  );
});
