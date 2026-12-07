// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * A part of the page fetched when first needed (a dialog, the code reading a refusal's texts) that could not be
 * fetched: the network, as an unanswered request is, and never a fault of the page. In a file of its own, as the first
 * page's `LazyDialog` reads it.
 */
export class LoadFailed extends Error {
  constructor(readonly failure: unknown) {
    super('A part of the page could not be fetched');
    this.name = 'LoadFailed';
  }
}

/** Fetches a part of the page on a request's way, its failure read as the network (`LoadFailed`). */
export async function loaded<T>(load: () => Promise<T>): Promise<T> {
  try {
    return await load();
  } catch (failure) {
    throw new LoadFailed(failure);
  }
}
