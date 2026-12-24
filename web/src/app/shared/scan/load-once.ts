// SPDX-License-Identifier: AGPL-3.0-or-later

import { loaded } from '../errors/load-failed';

/**
 * Loads a part once, whoever asks, and again after a failure: a failure kept would be answered for as long as the page
 * is open, the network back or not. The failure is a `LoadFailed`, which tells it from what the part does once loaded.
 */
export function loadOnce<T>(load: () => Promise<T>): () => Promise<T> {
  let part: Promise<T> | null = null;
  return () =>
    (part ??= loaded(load).catch((failure: unknown) => {
      part = null;
      throw failure;
    }));
}
