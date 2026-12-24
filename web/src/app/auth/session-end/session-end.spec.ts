// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideRouter, Router } from '@angular/router';
import { firstValueFrom, type Observable, of, Subject } from 'rxjs';
import { Feedback } from '../../shared/feedback/feedback';
import { RequestActivity } from '../../shared/feedback/request-activity';
import { UnsavedChanges } from '../../shared/form/unsaved-changes';
import { TextsParts } from '../../shared/i18n/texts-part';
import { LiveChanges } from '../../shared/realtime/live-changes';
import { RecordedFeedback } from '../../shared/testing/feedback';
import { AuthFacade } from '../auth-facade';
import type { SessionEnd as WhatEndedIt } from '../../shared/session/session-end';
import { SessionEnd } from './session-end';
import { SessionEndSaid } from './session-end-said';
import { SignInAgainDialog } from '../sign-in-again-dialog';

describe('SessionEnd', () => {
  const me = signal<{ user: { demo: boolean } } | null>(null);
  const auth = { me, sessionEnded: vi.fn() };
  const sessionExpired = signal(false);
  const sessionEnd = signal<WhatEndedIt | null>(null);
  const activity = {
    sessionExpired,
    sessionEnd,
    acknowledgeExpiry: () => {
      sessionExpired.set(false);
      sessionEnd.set(null);
    },
  };
  const said = { say: vi.fn(async () => undefined) };
  const texts = { open: vi.fn(async () => undefined) };
  const live = { readAgain: vi.fn() };
  const opened: unknown[] = [];
  let answer: Observable<string | undefined>;
  const dialog = {
    open: (component: unknown) => {
      opened.push(component);
      return { afterClosed: () => answer };
    },
  };

  beforeEach(() => {
    me.set({ user: { demo: false } });
    sessionExpired.set(false);
    sessionEnd.set(null);
    said.say.mockClear();
    auth.sessionEnded.mockReset();
    texts.open.mockClear();
    live.readAgain.mockClear();
    opened.length = 0;
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        { provide: AuthFacade, useValue: auth },
        { provide: RequestActivity, useValue: activity },
        { provide: TextsParts, useValue: texts },
        { provide: LiveChanges, useValue: live },
        { provide: MatDialog, useValue: dialog },
        { provide: SessionEndSaid, useValue: said },
        { provide: Feedback, useClass: RecordedFeedback },
      ],
    });
  });

  /** The session is refused once, by what ended it when the person's own act did; what the root holds has heard it. */
  function lapse(end: WhatEndedIt | null = null) {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    TestBed.inject(SessionEnd);
    sessionEnd.set(end);
    sessionExpired.set(true);
    TestBed.tick();
    return navigate;
  }

  const holdUnsaved = () =>
    TestBed.runInInjectionContext(() => TestBed.inject(UnsavedChanges).declare(signal(1)));
  const toastKeys = () =>
    (TestBed.inject(Feedback) as RecordedFeedback).said.map((toast) => toast.key);

  it('sends the person back to sign in, saying why', () => {
    const ended = vi.spyOn(TestBed.inject(UnsavedChanges), 'sessionEnded');

    const navigate = lapse();

    expect(auth.sessionEnded).toHaveBeenCalledOnce();
    expect(navigate).toHaveBeenCalledWith('/login?expired=1');
    expect(sessionExpired()).toBe(false);
    // The question that navigation may ask about unsaved work names the session that ended (U8).
    expect(ended).toHaveBeenCalledOnce();
  });

  it('says on the sign-in page what ended the session, rather than that it ended', async () => {
    const navigate = lapse({ done: 'password_changed', finalAt: null });

    expect(auth.sessionEnded).toHaveBeenCalledOnce();
    expect(navigate).toHaveBeenCalledWith('/login');
    await vi.waitFor(() =>
      expect(said.say).toHaveBeenCalledExactlyOnceWith({ done: 'password_changed', finalAt: null }),
    );
  });

  it('keeps the page the session ended on, so signing in again returns to it', () => {
    vi.spyOn(TestBed.inject(Router), 'url', 'get').mockReturnValue('/invoices/i1');

    expect(lapse()).toHaveBeenCalledWith('/login?expired=1&returnTo=%2Finvoices%2Fi1');
  });

  it('forgets a session end heard once nobody is signed in, so a fresh sign-in is not sent straight back', () => {
    me.set(null);

    const navigate = lapse();

    expect(navigate).not.toHaveBeenCalled();
    expect(auth.sessionEnded).not.toHaveBeenCalled();
    expect(sessionExpired()).toBe(false);
  });

  describe('over unsaved work', () => {
    /** The page holds one unsaved field, and the dialog asking about it answers as given. */
    async function lapseOverUnsaved(answered: string | undefined, end: WhatEndedIt | null = null) {
      holdUnsaved();
      answer = of(answered);
      const navigate = lapse(end);
      await vi.waitFor(() => expect(opened).toHaveLength(1));
      await new Promise((resolve) => setTimeout(resolve, 0));
      return navigate;
    }

    it('asks to sign in again over the page before forgetting anything', async () => {
      await lapseOverUnsaved('resumed');

      expect(opened).toEqual([SignInAgainDialog]);
      expect(texts.open).toHaveBeenCalledWith('session-again');
      expect(sessionExpired()).toBe(false);
    });

    it('keeps the page and what is typed once signed in again, and reads the page again', async () => {
      const navigate = await lapseOverUnsaved('resumed');

      expect(auth.sessionEnded).not.toHaveBeenCalled();
      expect(navigate).not.toHaveBeenCalled();
      expect(live.readAgain).toHaveBeenCalledOnce();
      expect(toastKeys()).toContain('session_again.resumed');
    });

    it('says the password was changed before asking to sign in again, which takes the new one', async () => {
      await lapseOverUnsaved('resumed', { done: 'password_changed', finalAt: null });

      expect(opened).toEqual([SignInAgainDialog]);
      expect(said.say).toHaveBeenCalledExactlyOnceWith({ done: 'password_changed', finalAt: null });
    });

    it('never asks a closed account to sign in again, which would take its deletion back', async () => {
      holdUnsaved();

      const navigate = lapse({ done: 'account_deletion', finalAt: '2026-10-20T15:00:00+00:00' });

      expect(navigate).toHaveBeenCalledWith('/login');
      await vi.waitFor(() => expect(said.say).toHaveBeenCalledOnce());
      expect(opened).toEqual([]);
    });

    it('keeps the page as it is when the person stays, or closes the question', async () => {
      const navigate = await lapseOverUnsaved(undefined);

      expect(auth.sessionEnded).not.toHaveBeenCalled();
      expect(navigate).not.toHaveBeenCalled();
    });

    it('sends the person to sign in, asking nothing more, when they leave without saving', async () => {
      const navigate = await lapseOverUnsaved('leave');

      expect(auth.sessionEnded).toHaveBeenCalledOnce();
      expect(navigate).toHaveBeenCalledWith('/login?expired=1');
      await expect(firstValueFrom(TestBed.inject(UnsavedChanges).confirmLeave())).resolves.toBe(
        true,
      );
    });

    it('goes home, saying why, once signed in as another person or company', async () => {
      const navigate = await lapseOverUnsaved('moved');

      expect(auth.sessionEnded).not.toHaveBeenCalled();
      expect(navigate).toHaveBeenCalledWith('/');
      expect(toastKeys()).toContain('session_again.moved');
    });

    it('falls back to the sign-in page, its leave question naming the session, when the account cannot sign in here', async () => {
      const ended = vi.spyOn(TestBed.inject(UnsavedChanges), 'sessionEnded');
      const navigate = await lapseOverUnsaved('elsewhere');

      expect(auth.sessionEnded).toHaveBeenCalledOnce();
      expect(ended).toHaveBeenCalledOnce();
      expect(navigate).toHaveBeenCalledWith('/login?expired=1');
    });

    it('asks once while the question is open, however many requests the session refuses', async () => {
      holdUnsaved();
      answer = new Subject<string>();
      lapse();
      await vi.waitFor(() => expect(opened).toHaveLength(1));

      sessionExpired.set(true);
      TestBed.tick();
      await new Promise((resolve) => setTimeout(resolve, 0));

      // A second question would open the texts at once, before anything it waits for.
      expect(texts.open).toHaveBeenCalledOnce();
      expect(opened).toHaveLength(1);
      expect(sessionExpired()).toBe(false);
    });

    it('asks nothing of a demo visitor, whose sandbox went with the session', () => {
      me.set({ user: { demo: true } });
      holdUnsaved();

      lapse();

      expect(texts.open).not.toHaveBeenCalled();
      expect(auth.sessionEnded).toHaveBeenCalledOnce();
    });
  });
});
