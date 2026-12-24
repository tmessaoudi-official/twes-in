// SPDX-License-Identifier: AGPL-3.0-or-later

import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import type { Route } from '@angular/router';
import { of } from 'rxjs';
import { ConfirmDialog } from '../ui/confirm-dialog';
import { guardUnsaved, UnsavedChanges, unsavedGuard } from './unsaved-changes';

@Component({ template: '' })
class Page {
  readonly changes = signal(0);
  constructor() {
    TestBed.inject(UnsavedChanges).declare(this.changes);
  }
}

describe('UnsavedChanges', () => {
  let answer: boolean | undefined;
  let asked: number;
  let opened: unknown;
  let openedWith: unknown;

  function service(): UnsavedChanges {
    return TestBed.inject(UnsavedChanges);
  }

  async function leaving(): Promise<boolean> {
    return new Promise((resolve) => service().confirmLeave().subscribe(resolve));
  }

  beforeEach(() => {
    answer = true;
    asked = 0;
    TestBed.configureTestingModule({
      imports: [Page],
      providers: [
        {
          provide: MatDialog,
          useValue: {
            open: (component: unknown, config: { data?: unknown }) => {
              opened = component;
              openedWith = config.data;
              asked += 1;
              return { afterClosed: () => of(answer) };
            },
          },
        },
      ],
    });
  });

  it('lets a page nobody changed go without asking', async () => {
    const page = TestBed.createComponent(Page);
    page.detectChanges();

    expect(await leaving()).toBe(true);
    expect(asked).toBe(0);
  });

  it('asks when something is unsaved, and keeps the person there on a no', async () => {
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(3);
    page.detectChanges();
    answer = false;

    expect(await leaving()).toBe(false);
    expect(asked).toBe(1);
    expect(opened).toBe(ConfirmDialog);
  });

  it('says leaving is definitive, as typed work that was never saved cannot be got back', async () => {
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(1);
    page.detectChanges();
    answer = false;

    await leaving();

    expect(openedWith).toMatchObject({ kind: 'definitif', title: 'form.leave.title' });
  });

  // The question after a session ended asked « Quitter sans enregistrer ? » as if the person had chosen to go (U8).
  it('names the session that ended in the question its navigation asks, then asks the usual one again', async () => {
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(1);
    page.detectChanges();
    answer = false;

    TestBed.inject(UnsavedChanges).sessionEnded();
    await leaving();
    expect(openedWith).toMatchObject({
      kind: 'definitif',
      title: 'auth.login.session_expired',
      message: 'form.leave.message',
    });

    await leaving();
    expect(openedWith).toMatchObject({ title: 'form.leave.title' });
  });

  it('treats a dismissed question as staying, never as leaving', async () => {
    // Escape answers `undefined`: reading anything but an explicit yes as "go" would throw the work away on the
    // key a person presses to get rid of a dialog they did not read.
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(1);
    page.detectChanges();
    answer = undefined;

    expect(await leaving()).toBe(false);
  });

  it('lets a page through once when it says it saved, and asks again the time after', async () => {
    // Narrow on purpose: the statement is consumed by the very navigation that follows the save, so it cannot
    // leave a later, genuine leave unguarded.
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(4);
    page.detectChanges();
    answer = false;

    service().savedAndLeaving();
    let first: boolean | undefined;
    service()
      .confirmLeave()
      .subscribe((allowed) => (first = allowed));
    expect([first, asked]).toEqual([true, 0]);

    expect([await leaving(), asked]).toEqual([false, 1]);
  });

  it('asks once before signing out takes the page down, and a yes also answers the navigation that follows', async () => {
    // Signing out ends the session before it navigates, and the page still counts what was typed when the navigation
    // asks: without this, the person who said « Quitter » is asked the same thing again.
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(2);
    page.detectChanges();
    const beforeNavigating = () =>
      new Promise<boolean>((resolve) =>
        service().confirmLeaveBeforeNavigating().subscribe(resolve),
      );

    expect([await beforeNavigating(), asked]).toEqual([true, 1]);
    expect([await leaving(), asked]).toEqual([true, 1]);

    answer = false;
    expect([await leaving(), asked]).toEqual([false, 2]);
  });

  it('answers nothing for later when the person stays', async () => {
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(2);
    page.detectChanges();
    answer = false;

    expect(
      await new Promise<boolean>((resolve) =>
        service().confirmLeaveBeforeNavigating().subscribe(resolve),
      ),
    ).toBe(false);
    answer = true;
    expect([await leaving(), asked]).toEqual([true, 2]);
  });

  it('stops asking once the page has been saved', async () => {
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(2);
    page.detectChanges();
    page.componentInstance.changes.set(0);

    expect(await leaving()).toBe(true);
    expect(asked).toBe(0);
  });

  it('forgets a page that is gone, so the next one is not asked about its changes', async () => {
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(5);
    page.detectChanges();
    expect(service().count()).toBe(5);

    page.destroy();

    expect(service().count()).toBe(0);
    expect(await leaving()).toBe(true);
  });

  // « Mon compte » of a shut company stands outside the shell, on a route no guard asks over: its answer, consumed by
  // nothing, silenced the question of the next page with work on it.
  it.each([
    ['saved and leaving', (changes: UnsavedChanges) => changes.savedAndLeaving()],
    ['session ended', (changes: UnsavedChanges) => changes.sessionEnded()],
  ])(
    'keeps no answer for the page after, when the one it was given for went without being asked: %s',
    async (_, give) => {
      // two-pages: the subject is what the second page inherits from the first.
      const page = TestBed.createComponent(Page);
      page.componentInstance.changes.set(1);
      page.detectChanges();
      give(service());
      page.destroy();

      const next = TestBed.createComponent(Page);
      next.componentInstance.changes.set(1);
      next.detectChanges();
      answer = false;

      expect([await leaving(), asked]).toEqual([false, 1]);
      expect(openedWith).toMatchObject({ title: 'form.leave.title' });
    },
  );

  it('takes no answer from a page with nothing to lose, which nothing asks', async () => {
    service().savedAndLeaving();
    service().sessionEnded();
    const page = TestBed.createComponent(Page);
    page.componentInstance.changes.set(1);
    page.detectChanges();
    answer = false;

    expect([await leaving(), asked]).toEqual([false, 1]);
    expect(openedWith).toMatchObject({ title: 'form.leave.title' });
  });

  // Closing or reloading the tab is held at the browser's own question, only while something is unsaved: a clean page
  // never asks, the same principle as the question a navigation asks.
  it('holds closing or reloading the tab only while something is unsaved', () => {
    const unloading = () => {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      return event.defaultPrevented;
    };
    const page = TestBed.createComponent(Page);
    page.detectChanges();
    TestBed.tick();
    expect(unloading()).toBe(false);

    page.componentInstance.changes.set(1);
    TestBed.tick();
    expect(unloading()).toBe(true);

    page.componentInstance.changes.set(0);
    TestBed.tick();
    expect(unloading()).toBe(false);

    page.componentInstance.changes.set(2);
    TestBed.tick();
    page.destroy();
    TestBed.tick();
    expect(unloading()).toBe(false);
  });

  it('counts every form on the page, not just the first', () => {
    const one = TestBed.createComponent(Page);
    const two = TestBed.createComponent(Page);
    one.componentInstance.changes.set(2);
    two.componentInstance.changes.set(3);
    one.detectChanges();
    two.detectChanges();

    expect(service().count()).toBe(5);
  });
});

describe('guardUnsaved', () => {
  it('guards every route given, and every child of one, so none can be forgotten', () => {
    const routes: Route[] = [
      { path: 'customers' },
      { path: '', children: [{ path: 'products' }, { path: 'invoices/:id' }] },
    ];

    const guarded = guardUnsaved(routes);

    expect(guarded[0].canDeactivate).toEqual([unsavedGuard]);
    expect(guarded[1].children?.map((child) => child.canDeactivate)).toEqual([
      [unsavedGuard],
      [unsavedGuard],
    ]);
  });

  it("keeps a route's own guard and adds this one after it", () => {
    const own = () => true;

    const [guarded] = guardUnsaved([{ path: 'x', canDeactivate: [own] }]);

    expect(guarded.canDeactivate).toEqual([own, unsavedGuard]);
  });

  it('leaves the route it was given untouched, since routes are read after this runs', () => {
    const routes: Route[] = [{ path: 'customers' }];

    guardUnsaved(routes);

    expect(routes[0].canDeactivate).toBeUndefined();
  });
});
