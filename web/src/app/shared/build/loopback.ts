// SPDX-License-Identifier: AGPL-3.0-or-later

/** Whether this name is the computer's own, which a phone or another computer reading it would look for on itself. */
export function isLoopback(hostname: string): boolean {
  return /^(localhost|.+\.localhost|127(\.\d{1,3}){3}|\[::1\])$/i.test(hostname);
}
