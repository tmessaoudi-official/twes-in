// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import {
  effectToasts,
  failureToasts,
  noticeToasts,
  provideQuietFeedback,
} from '../shared/testing/feedback';
import { sayNothingFound } from '../shared/submissions/found-nothing-api';
import { FormatFacade } from '../shared/i18n/format-facade';
import { provideStillAppearance } from '../shared/testing/appearance';
import { type ConnectedDevice, ConnectedDevicesApi } from './connected-devices-api';
import { EndOtherSessions } from './end-other-sessions';
import { ConnectedDevices } from './connected-devices';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      account: {
        devices: {
          title: 'Appareils connectés',
          this_one: 'Cet appareil',
          unknown: 'Appareil inconnu',
          end: 'Déconnecter',
          end_others: 'Déconnecter tous les autres',
          seen: '{{address}} · {{when}}',
        },
      },
    });
  }
}

const FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:130.0) Gecko/20100101 Firefox/130.0';
const row = (id: string, current: boolean, device = FIREFOX): ConnectedDevice => ({
  id,
  device,
  address: '203.0.113.7',
  createdAt: '2026-10-03T08:00:00+00:00',
  lastSeenAt: '2026-10-03T09:00:00+00:00',
  current,
});

describe('ConnectedDevices', () => {
  const api = { list: vi.fn(), end: vi.fn(), endOthers: vi.fn() };
  const endOthers = { run: vi.fn() };

  beforeEach(async () => {
    api.list.mockReset().mockResolvedValue([row('a', true), row('b', false, 'curl/8')]);
    api.end.mockReset().mockResolvedValue(undefined);
    api.endOthers.mockReset().mockResolvedValue(1);
    endOthers.run.mockReset().mockResolvedValue(1);
    await TestBed.configureTestingModule({
      imports: [ConnectedDevices],
      providers: [
        provideStillAppearance(),
        provideQuietFeedback(),
        { provide: ConnectedDevicesApi, useValue: api },
        { provide: EndOtherSessions, useValue: endOthers },
        { provide: FormatFacade, useValue: { moment: (value: string) => value } },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    }).compileComponents();
  });

  async function render() {
    const fixture = TestBed.createComponent(ConnectedDevices);
    await fixture.whenStable();
    // whenStable() does not wait for the mocked API's answer.
    await new Promise((resolve) => setTimeout(resolve));
    const el = fixture.nativeElement as HTMLElement;
    const query = <T extends HTMLElement>(id: string) =>
      el.querySelector<T>(`[data-testid="${id}"]`);
    return { fixture, query };
  }

  it('names each browser, marks this one and gives it no button', async () => {
    const { query } = await render();

    expect(query('device-0-label')?.textContent).toContain('Firefox · Linux');
    expect(query('device-0-current')).not.toBeNull();
    expect(query('device-0-end')).toBeNull();
    expect(query('device-1-label')?.textContent).toContain('Appareil inconnu');
    expect(query('device-1-end')).not.toBeNull();
  });

  it('ends one other session, says so as a correctable effect and reads the list again', async () => {
    const { fixture, query } = await render();

    query<HTMLButtonElement>('device-1-end')!.click();
    await fixture.whenStable();

    expect(api.end).toHaveBeenCalledWith('b');
    expect(api.list).toHaveBeenCalledTimes(2);
    expect(effectToasts()).toEqual(['account.devices.ended:corrigeable']);
  });

  it('says a device already disconnected as such, not as a failure, and reads the list again', async () => {
    api.end.mockRejectedValue(
      new HttpErrorResponse({ status: 404, error: { error: 'session_not_found' } }),
    );
    const { fixture, query } = await render();

    query<HTMLButtonElement>('device-1-end')!.click();
    await fixture.whenStable();

    expect(noticeToasts().map((toast) => toast.key)).toEqual(['account.devices.already_ended']);
    expect(failureToasts()).toEqual([]);
    expect(api.list).toHaveBeenCalledTimes(2);
  });

  it('says nothing more of a failure an interceptor already said', async () => {
    const answer = new HttpErrorResponse({ status: 404, error: { type: '/errors/404' } });
    sayNothingFound(answer);
    api.end.mockRejectedValue(answer);
    const { fixture, query } = await render();

    query<HTMLButtonElement>('device-1-end')!.click();
    await fixture.whenStable();

    expect(failureToasts()).toEqual([]);
    expect(noticeToasts()).toEqual([]);
  });

  it('ends every other session through the shared step, reads the list again, and offers it only when there is another', async () => {
    const { fixture, query } = await render();

    query<HTMLButtonElement>('devices-end-others')!.click();
    await fixture.whenStable();
    // The same step as on an operator's own row, which asks first and offers a new password.
    expect(endOthers.run).toHaveBeenCalledOnce();
    expect(api.list).toHaveBeenCalledTimes(2);

    api.list.mockResolvedValue([row('a', true)]);
    const again = await render();
    expect(again.query('devices-end-others')).toBeNull();
  });

  it('says the list could not be read, instead of an empty one', async () => {
    api.list.mockRejectedValue(new HttpErrorResponse({ status: 500 }));

    const { query } = await render();

    expect(query('devices-unreachable')?.textContent).toContain('feedback.unknown_refusal');
    expect(query('device-0')).toBeNull();
  });

  it('reads the list again from the line saying it could not be read', async () => {
    api.list.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
    const { fixture, query } = await render();

    query<HTMLButtonElement>('devices-retry')!.click();
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();

    expect(query('devices-unreachable')).toBeNull();
    expect(query('device-0')).not.toBeNull();
  });
});
