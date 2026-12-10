// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { SessionLeft } from '../session/session-left';
import { refusedFor } from './said-already';
import { PAGE_FAULT, refusalKey, UNKNOWN_REFUSAL } from './unknown-refusal';
import {
  failureOf,
  isUnreachable,
  LoadFailed,
  loaded,
  unknownRefusal,
  unnamedRefusal,
  unreachableAnswer,
} from './unknown-refusal-api';

const answer = (status: number, body: unknown) =>
  new HttpErrorResponse({ status, statusText: String(status), error: body });

describe('an answer a reader does not know', () => {
  it('is named by its {error} code, else its first refusal, else its status', () => {
    expect(unknownRefusal(answer(422, { error: 'brand_new' }))).toEqual({ unknown: 'brand_new' });
    expect(
      unknownRefusal(
        answer(422, {
          violations: [{ propertyPath: 'x', message: 'm', payload: { reason: 'too_long' } }],
        }),
      ),
    ).toEqual({ unknown: 'too_long' });
    expect(unknownRefusal(answer(500, null))).toEqual({ unknown: '500' });
    expect(unknownRefusal(answer(403, { error: '' }))).toEqual({ unknown: '403' });
  });

  it('is a lost connection only when nothing answered, a gateway answered for a restarting API or a part of the page could not be fetched', () => {
    expect(
      isUnreachable(new LoadFailed(new TypeError('Failed to fetch dynamically imported module'))),
    ).toBe(true);
    expect(isUnreachable(new TypeError("Cannot read properties of null (reading 'map')"))).toBe(
      false,
    );
    for (const status of [0, 502, 503, 504]) expect(isUnreachable(answer(status, null))).toBe(true);
    for (const status of [400, 403, 409, 422, 500]) {
      expect(isUnreachable(answer(status, null))).toBe(false);
    }
  });

  it('is the API answering when its 503 names a reason: a part of the installation that did not do its work, said in its words', async () => {
    const renderer = {
      violations: [
        {
          propertyPath: '',
          message: 'The PDF could not be rendered.',
          payload: { reason: 'renderer_unavailable' },
        },
      ],
    };
    expect(isUnreachable(answer(503, renderer))).toBe(false);
    expect(isUnreachable(answer(503, { error: 'demo_busy' }))).toBe(false);
    expect(unknownRefusal(answer(503, renderer))).toEqual({ unknown: 'renderer_unavailable' });
    // The database out of reach names a problem type, no reason: the server out of reach, said as such.
    expect(isUnreachable(answer(503, { type: '/problems/database-unreachable' }))).toBe(true);
    // A file asked for as bytes brings its answer as a Blob, read before the rule.
    const blob = (body: unknown) => new Blob([JSON.stringify(body)], { type: 'application/json' });
    expect(await unreachableAnswer(answer(503, blob(renderer)))).toBe(false);
    expect(await unreachableAnswer(answer(503, new Blob(['<html>Bad gateway</html>'])))).toBe(true);
    expect(await unreachableAnswer(answer(502, blob(renderer)))).toBe(true);
    expect(await unreachableAnswer(answer(422, blob(renderer)))).toBe(false);
  });

  it("is said in the one sentence naming its code; a known code in the screen's own words", () => {
    expect(refusalKey('support_page.refused', { unknown: 'brand_new' })).toEqual({
      key: UNKNOWN_REFUSAL,
      params: { code: 'brand_new' },
    });
    expect(refusalKey('support_page.refused', 'owner_only')).toEqual({
      key: 'support_page.refused.owner_only',
      params: {},
    });
  });
});

describe('a status a reader does not name', () => {
  it("is the reader's own word when what was sent was refused (400, 422), whatever the answer names", () => {
    expect(unnamedRefusal(answer(400, null))).toBe('invalid');
    expect(unnamedRefusal(answer(422, { error: 'brand_new' }))).toBe('invalid');
    expect(unnamedRefusal(answer(422, null), 'refused')).toBe('refused');
  });

  it('is any other answer named by its code, else its status, never the word', () => {
    expect(unnamedRefusal(answer(403, { error: 'brand_new' }), 'refused')).toEqual({
      unknown: 'brand_new',
    });
    expect(unnamedRefusal(answer(500, null))).toEqual({ unknown: '500' });
    expect(unnamedRefusal(answer(409, null))).toEqual({ unknown: '409' });
  });
});

describe('a failure that is no answer at all', () => {
  afterEach(() => vi.restoreAllMocks());

  it('is the network when a part of the page could not be fetched, as the loader says', async () => {
    const failed = await loaded(() => Promise.reject(new TypeError('Failed to fetch'))).catch(
      (error: unknown) => error,
    );
    expect(failed).toBeInstanceOf(LoadFailed);
    expect(failureOf(failed)).toBe('network');
    expect(await loaded(() => Promise.resolve(7))).toBe(7);
  });

  it("is the page's own fault otherwise: reported, and said in its own sentence, never as the network", () => {
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const fault = new TypeError("Cannot read properties of null (reading 'map')");
    expect(failureOf(fault)).toEqual({ unknown: PAGE_FAULT });
    expect(report).toHaveBeenCalledWith(fault);
    expect(refusalKey('price_lists.errors', failureOf(fault))).toEqual({
      key: 'feedback.page_fault',
      params: {},
    });
  });

  it('is the network, unreported, for a lost connection or an answer for a session that moved', () => {
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    expect(failureOf(answer(0, null))).toBe('network');
    expect(failureOf(new SessionLeft('/api/x'))).toBe('network');
    expect(report).not.toHaveBeenCalled();
  });

  it("is the API's own answer by its code otherwise", () => {
    expect(failureOf(answer(500, { error: 'brand_new' }))).toEqual({ unknown: 'brand_new' });
  });

  it("reads another feature's refusal through the answer it was built from, never as a fault", () => {
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const offline = refusedFor(answer(0, null), new OtherRefused('network'));
    const named = refusedFor(answer(409, { error: 'brand_new' }), new OtherRefused('conflict'));
    expect(failureOf(offline)).toBe('network');
    expect(failureOf(named)).toEqual({ unknown: 'brand_new' });
    expect(report).not.toHaveBeenCalled();
  });

  it("says another feature's refusal with no answer under it by its own code, a fault it read reported once", () => {
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    expect(failureOf(new OtherRefused('network'))).toBe('network');
    expect(failureOf(new OtherRefused('conflict'))).toEqual({ unknown: 'conflict' });
    expect(failureOf(new OtherRefused({ unknown: PAGE_FAULT }))).toEqual({ unknown: PAGE_FAULT });
    expect(report).not.toHaveBeenCalled();
  });
});

/** A refusal of another feature, which the reader under test names no case for. */
class OtherRefused extends Error {
  constructor(readonly code: string | { readonly unknown: string }) {
    super(typeof code === 'string' ? code : code.unknown);
  }
}
