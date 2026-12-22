// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest } from './request-state';

/**
 * The one record, or other subject, a facade holds things of at a time: the invoice open on its page, the customer
 * whose statement is read, the group whose settings are typed. The facades outlive their pages and a page is reused
 * from one record to the next, so an answer lands on whatever is open by then: opened twice in a row on a slow line, a
 * record's page was left blank by the first one's answer; one customer's terms were shown, and saved, under another;
 * an « Annuler » pressed after leaving wrote the former record over the one being typed.
 *
 * Every answer is handed to a function that shows it, which runs only while its subject is open and nothing later was
 * asked or written of it. `left` empties what is held as soon as another subject is opened, for a screen that draws
 * what it holds without asking whose it is; a page that compares the record's id with its own address needs none.
 */
export class OpenSubject {
  private readonly requests = new LatestRequest();
  /** Null until something is opened: a write made before then is of the only subject there is. */
  private held: { readonly subject: string | null } | null = null;

  constructor(private readonly left: () => void = () => undefined) {}

  /** Whether what is asked or written of `subject` is still the screen's to show. */
  isOpen(subject: string | null): boolean {
    return this.held === null || this.held.subject === subject;
  }

  /** Opens `subject`, null for a new record, and reads it; opened already, it stays shown until the answer replaces it. */
  open<T>(
    subject: string | null,
    ask: () => Promise<T>,
    show: (answer: T) => void,
  ): Promise<boolean> {
    const moved = !this.isOpen(subject);
    this.held = { subject };
    if (moved) this.left();
    return this.requests.take(ask, show);
  }

  /** Reads `subject` again after something was done to it, or nothing when another one was opened since: false then. */
  async again<T>(
    subject: string | null,
    ask: () => Promise<T>,
    show: (answer: T) => void,
  ): Promise<boolean> {
    return this.isOpen(subject) && (await this.requests.take(ask, show));
  }

  /** No record is open any more: what was held is emptied, and an answer still on its way is dropped. */
  close(): void {
    this.requests.next();
    this.held = { subject: null };
    this.left();
  }

  /**
   * Reads one part of `subject` that is also read on its own, a customer's contacts: in order among its own reads, and
   * without dropping the read of the whole, which another panel of the page may have asked at the same moment.
   */
  async beside<T>(
    part: LatestRequest,
    subject: string | null,
    ask: () => Promise<T>,
    show: (answer: T) => void,
  ): Promise<boolean> {
    if (!this.isOpen(subject)) return false;
    try {
      const latest = await part.take(ask, (answer) => {
        if (this.isOpen(subject)) show(answer);
      });
      return latest && this.isOpen(subject);
    } catch (error) {
      if (this.isOpen(subject)) throw error;
      return false;
    }
  }

  /**
   * Runs a write on `subject` and answers what it answered, shown only while that subject is open. It is newer than any
   * read on its way, which is then dropped. `becomes` names the record the answer is, when it opens another: the one
   * just created, or a copy.
   */
  async act<T>(
    subject: string | null,
    call: () => Promise<T>,
    show: (answer: T) => void,
    becomes?: (answer: T) => string,
  ): Promise<T> {
    const answer = await call();
    if (this.isOpen(subject)) {
      this.requests.next();
      if (becomes !== undefined) this.held = { subject: becomes(answer) };
      show(answer);
    }
    return answer;
  }
}
