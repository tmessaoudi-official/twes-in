// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * An act that waits before anything shows it began (its texts fetched, then its dialog or its write): pressed again
 * meanwhile, it would open the dialog twice or write twice, no request having marked the screen busy yet. The second
 * press is the first one's, and does nothing.
 */
export class OneAtATime {
  private running = false;

  async run(act: () => Promise<void>): Promise<void> {
    if (this.running) return;
    this.running = true;
    try {
      await act();
    } finally {
      this.running = false;
    }
  }
}
