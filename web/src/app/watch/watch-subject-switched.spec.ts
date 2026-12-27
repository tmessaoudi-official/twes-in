// SPDX-License-Identifier: AGPL-3.0-or-later

import { type ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { provideTranslateService } from '@ngx-translate/core';
import { BehaviorSubject, map, of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { LiveChanges } from '../shared/realtime/live-changes';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { WatchApi } from './watch-api';
import { WatchFacade } from './watch-facade';
import { WatchSubjectPage } from './watch-subject-page';
import { WatchSubjectGone } from './watch-types';

/** The page over the real facade, which outlives it: the switcher takes the same page from one subject to the next. */
describe('WatchSubjectPage, taken from one subject to another', () => {
  const api = { summary: vi.fn(), rows: vi.fn() };
  let kind: BehaviorSubject<string>;
  let fixture: ComponentFixture<WatchSubjectPage>;
  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    // whenStable() does not wait for the mocked API's answer.
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  async function open(at: string): Promise<void> {
    kind = new BehaviorSubject(at);
    const params = kind.pipe(map((value) => convertToParamMap({ kind: value })));
    TestBed.configureTestingModule({
      imports: [WatchSubjectPage],
      providers: [
        provideRouter([]),
        provideTranslateService({ lang: 'fr', fallbackLang: 'fr' }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        {
          provide: ActivatedRoute,
          useValue: {
            paramMap: params,
            queryParamMap: of(convertToParamMap({})),
            snapshot: {
              paramMap: convertToParamMap({ kind: at }),
              queryParamMap: convertToParamMap({}),
            },
          },
        },
        { provide: WatchApi, useValue: api },
        {
          provide: AuthFacade,
          useValue: {
            me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }),
            hasPermission: () => true,
            hasModule: () => true,
          },
        },
        { provide: Session, useExisting: AuthFacade },
        { provide: LiveChanges, useValue: { reloadOn: vi.fn(), onReconnected: vi.fn() } },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(WatchSubjectPage);
    await settle();
  }

  beforeEach(() => {
    api.summary.mockReset().mockResolvedValue({ count: 1, subjects: [], readAgainIn: 86400 });
    api.rows.mockReset().mockResolvedValue({ rows: [], total: 0 });
  });

  it('draws and reads the table of the next subject after one no longer there', async () => {
    api.rows.mockRejectedValueOnce(new WatchSubjectGone());
    await open('invoices.late_customer');
    expect(q('watch-gone')?.textContent).toContain('watch.unknown');
    expect(q('watch-table')).toBeNull();

    api.rows.mockClear();
    kind.next('delivery_note.to_validate');
    await settle();
    expect(q('watch-gone')).toBeNull();
    expect(api.rows).toHaveBeenCalledWith('c1', 'delivery_note.to_validate', 0, expect.any(Number));
  });

  it('reads its rows again when time alone moved the summary', async () => {
    await open('delivery_note.to_validate');
    api.rows.mockClear();
    vi.useFakeTimers();
    onTestFinished(() => void vi.useRealTimers());
    api.summary.mockResolvedValue({ count: 2, subjects: [], readAgainIn: 60 });
    await TestBed.inject(WatchFacade).load('c1');
    expect(api.rows).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(61_000);
    fixture.detectChanges();
    expect(api.rows).toHaveBeenCalledWith('c1', 'delivery_note.to_validate', 0, expect.any(Number));
  });
});
