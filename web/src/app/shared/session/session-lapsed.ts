// SPDX-License-Identifier: AGPL-3.0-or-later

/** The answers taken for the person's session ending while the page was open. */
const lapsed = new WeakSet<object>();

/**
 * An answer refusing a request because the session it was made in had ended (it lapsed, or was ended elsewhere):
 * the activity bar's watcher takes it for that, and the shell sends the person to sign in again, where it is said
 * once. The screen that asked says nothing more, which would be « code : 401 » on a page being left.
 */
export function markLapsed(answer: object): void {
  lapsed.add(answer);
}

/** Whether this answer was taken for the session ending, and is said by the sign-in page. */
export function sessionLapsed(answer: unknown): boolean {
  return typeof answer === 'object' && answer !== null && lapsed.has(answer);
}
