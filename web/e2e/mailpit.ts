// SPDX-License-Identifier: AGPL-3.0-or-later
import type { APIRequestContext } from '@playwright/test';

export const MAILPIT = process.env['MAILPIT_URL'] ?? 'http://127.0.0.1:8092';

interface Listed {
  ID: string;
  Created: string;
  Subject: string;
  To: { Address: string }[];
}

/**
 * Polls Mailpit until a mail to that address whose subject passes the check has arrived, and returns its HTML. An address
 * the scenarios share holds the mails of others and of earlier runs, whose subjects read the same: a scenario waiting
 * for its own passes `naming`, words of the run the mail must hold.
 */
export async function mailTo(
  request: APIRequestContext,
  to: string,
  subject: (subject: string) => boolean = () => true,
  { naming = '' }: { naming?: string } = {},
): Promise<string> {
  for (let attempt = 0; attempt < 20; attempt += 1) {
    const listed = await request.get(`${MAILPIT}/api/v1/messages`);
    const { messages } = (await listed.json()) as { messages: Listed[] };
    for (const mine of messages.filter(
      (message) => message.To.some((address) => address.Address === to) && subject(message.Subject),
    )) {
      const body = (await (await request.get(`${MAILPIT}/api/v1/message/${mine.ID}`)).json()) as {
        HTML?: string;
      };
      const html = String(body.HTML ?? '');
      if (html.includes(naming)) return html;
    }
    await new Promise((resolve) => setTimeout(resolve, 500));
  }
  throw new Error(`no matching mail for ${to} arrived at Mailpit`);
}

/**
 * The raw token of the newest link of that kind mailed to that address. A token already used is passed as `unlike`
 * when a second mail is awaited: the worker sends mail asynchronously, so until the second one arrives the newest
 * mail is still the first. An address the scenarios share across runs (the seeded operator's) passes `since`, a moment
 * taken before the mail was asked for: the link of an earlier run, already used, is otherwise the newest until the
 * worker has sent this one. Mails of other kinds are passed over: a member is also mailed what their companies are
 * told, and one of those can arrive after the link.
 */
async function tokenFor(
  request: APIRequestContext,
  to: string,
  path: 'invitations' | 'signup',
  { unlike, since }: { unlike?: string; since?: number } = {},
): Promise<string> {
  const pattern = new RegExp(`/${path}/([0-9a-f]{64})`);
  for (let attempt = 0; attempt < 20; attempt += 1) {
    const listed = await request.get(`${MAILPIT}/api/v1/messages`);
    const { messages } = (await listed.json()) as { messages: Listed[] };
    // Mailpit lists the newest first.
    for (const message of messages.filter(
      (one) =>
        one.To.some((address) => address.Address === to) &&
        (since === undefined || Date.parse(one.Created) >= since),
    )) {
      const body = (await (
        await request.get(`${MAILPIT}/api/v1/message/${message.ID}`)
      ).json()) as {
        HTML?: string;
      };
      const found = pattern.exec(String(body.HTML ?? ''));
      if (found) {
        if (found[1] !== unlike) return found[1];
        break;
      }
    }
    await new Promise((resolve) => setTimeout(resolve, 500));
  }
  throw new Error(`no new /${path}/ link to ${to} arrived at Mailpit`);
}

export function invitationTokenFor(
  request: APIRequestContext,
  to: string,
  sent: { unlike?: string; since?: number } = {},
): Promise<string> {
  return tokenFor(request, to, 'invitations', sent);
}

export function signupTokenFor(request: APIRequestContext, to: string): Promise<string> {
  return tokenFor(request, to, 'signup');
}
