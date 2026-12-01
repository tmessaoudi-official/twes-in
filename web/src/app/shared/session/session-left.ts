// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * An answer that arrived for a session no longer there: the person signed out or another signed in, or the session
 * moved to another company while it was on its way. Its data would be written into what the session just forgot, so
 * one company's rows showed on the next company's screens; it is dropped instead, said by nobody.
 */
export class SessionLeft extends Error {
  constructor(readonly url: string) {
    super(`The session moved before the answer to ${url} arrived`);
    this.name = 'SessionLeft';
  }
}
