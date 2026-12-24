// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import type { LiveChange } from '../realtime/live-changes';
import { LiveChanges } from '../realtime/live-changes';
import { Feedback } from '../feedback/feedback';
import { SessionLeft } from '../session/session-left';
import { provideQuietFeedback, type RecordedFeedback } from '../testing/feedback';
import { Session } from '../session/session';
import { ApiSettings } from './api-settings';
import { BrowserStorageSettings } from './browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
  UnregisteredSetting,
} from './settings-facade';
import { defineSetting, listPreferencesSetting, PRESENTATION } from './settings-registry';
import { SettingsApi } from './settings-api';
import type { SettingLevel, SettingLevelValue, SettingRow } from './settings-types';

function row(key: string, defaultValue: unknown, ...levels: SettingLevelValue[]): SettingRow {
  const last = levels.at(-1);
  return {
    key,
    chain: 'presentation',
    type: 'enum',
    labelKey: key,
    module: 'core',
    defaultValue,
    value: last ? last.value : defaultValue,
    source: last ? last.level : null,
    levels,
    overridableLevels: ['company', 'role', 'user'],
    versions: {},
    writableLevels: ['user'],
    choices: [],
    min: null,
    max: null,
    maxLength: null,
    pattern: null,
  };
}

const at = (level: SettingLevel, value: unknown): SettingLevelValue => ({ level, value });

/** A promise the test settles when it chooses, so "while the chain is loading" is a state it can hold. */
function deferred<T>(): { promise: Promise<T>; resolve: (value: T) => void } {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((settle) => (resolve = settle));
  return { promise, resolve };
}

describe('ApiSettings', () => {
  const me = signal<{ user: { id: string }; company: { id: string } | null } | null>(null);
  let storage: PageMemoryStorage;
  let heard: { kinds: readonly string[]; handler: (changes: readonly LiveChange[]) => void }[];
  let reconnected: (() => void)[];
  let api: {
    chain: ReturnType<typeof vi.fn>;
    change: ReturnType<typeof vi.fn>;
    reset: ReturnType<typeof vi.fn>;
  };

  function settings(): SettingsFacade {
    TestBed.configureTestingModule({
      providers: [
        ...provideQuietFeedback(),
        { provide: SettingsFacade, useClass: ApiSettings },
        BrowserStorageSettings,
        { provide: SETTINGS_STORAGE, useValue: storage },
        { provide: Session, useValue: { me } },
        { provide: SettingsApi, useValue: api },
        {
          provide: LiveChanges,
          useValue: {
            on: (kinds: readonly string[], handler: (changes: readonly LiveChange[]) => void) =>
              heard.push({ kinds, handler }),
            onReconnected: (read: () => void) => reconnected.push(read),
          },
        },
      ],
    });
    const facade = TestBed.inject(SettingsFacade);
    TestBed.tick();
    return facade;
  }

  async function settle(): Promise<void> {
    TestBed.tick();
    await new Promise((done) => setTimeout(done));
    TestBed.tick();
  }

  beforeEach(() => {
    TestBed.resetTestingModule();
    storage = new PageMemoryStorage();
    heard = [];
    reconnected = [];
    me.set({ user: { id: 'u1' }, company: { id: 'c1' } });
    api = {
      chain: vi.fn().mockResolvedValue([]),
      change: vi.fn().mockResolvedValue(undefined),
      reset: vi.fn().mockResolvedValue(undefined),
    };
  });

  it("answers the declared default until the company's chain arrives, then the value in force", async () => {
    const answer = deferred<SettingRow[]>();
    api.chain.mockReturnValue(answer.promise);
    const density = settings().value(PRESENTATION.density);

    expect(density()).toBe('comfortable');
    expect(api.chain).toHaveBeenCalledWith('c1', 'presentation');

    answer.resolve([row('presentation.density', 'comfortable', at('company', 'compact'))]);
    await settle();
    expect(density()).toBe('compact');
  });

  it('keeps what is on screen while the chain is read after a sign-in, and while it cannot be', async () => {
    me.set(null);
    const facade = settings();
    facade.set(PRESENTATION.language, 'ar');
    const language = facade.value(PRESENTATION.language);
    const density = facade.value(PRESENTATION.density);
    expect(language()).toBe('ar');

    const answer = deferred<SettingRow[]>();
    api.chain.mockReturnValueOnce(answer.promise);
    me.set({ user: { id: 'u1' }, company: { id: 'c1' } });
    TestBed.tick();
    expect(language()).toBe('ar');
    await settle();
    expect(language()).toBe('ar');

    answer.resolve([row('presentation.language', 'fr', at('user', 'en'))]);
    await settle();
    expect(language()).toBe('en');
    // The chain answered without this one: nobody chose it, whatever was drawn before.
    expect(density()).toBe('comfortable');

    api.chain.mockRejectedValueOnce(new Error('offline'));
    me.set({ user: { id: 'u1' }, company: { id: 'c2' } });
    TestBed.tick();
    expect(language()).toBe('en');
    await settle();
    expect(language()).toBe('en');
  });

  it('keeps what it knew when the chain cannot be read again', async () => {
    api.chain.mockResolvedValue([row('presentation.scheme', 'light', at('user', 'dark'))]);
    const scheme = settings().value(PRESENTATION.scheme);
    await settle();
    api.chain.mockRejectedValue(new Error('offline'));

    for (const read of reconnected) read();
    await settle();

    expect(scheme()).toBe('dark');
  });

  it('never shows one person the choice of another while theirs is read', async () => {
    api.chain.mockResolvedValue([row('presentation.scheme', 'light', at('user', 'dark'))]);
    const scheme = settings().value(PRESENTATION.scheme);
    await settle();
    expect(scheme()).toBe('dark');

    api.chain.mockReturnValue(new Promise(() => undefined));
    me.set({ user: { id: 'u2' }, company: { id: 'c1' } });
    await settle();

    expect(scheme()).toBe(PRESENTATION.scheme.fallback);
  });

  it('keeps a choice at the user level through the API and shows it at once', async () => {
    api.chain.mockResolvedValue([
      row('presentation.density', 'comfortable', at('company', 'compact')),
    ]);
    const facade = settings();
    await settle();

    facade.set(PRESENTATION.density, 'comfortable');

    expect(facade.value(PRESENTATION.density)()).toBe('comfortable');
    expect(api.change).toHaveBeenCalledWith(
      'c1',
      'presentation.density',
      'user',
      'comfortable',
      undefined,
      undefined,
      true,
    );
    expect(storage.getItem('twes.settings.u1.presentation.density')).toBeNull();
  });

  it('falls back to the level above on reset, without reading the chain again', async () => {
    api.chain.mockResolvedValue([
      row(
        'presentation.density',
        'comfortable',
        at('company', 'compact'),
        at('user', 'comfortable'),
      ),
    ]);
    const facade = settings();
    await settle();
    expect(facade.value(PRESENTATION.density)()).toBe('comfortable');

    facade.reset(PRESENTATION.density);

    expect(facade.value(PRESENTATION.density)()).toBe('compact');
    expect(api.reset).toHaveBeenCalledWith(
      'c1',
      'presentation.density',
      'user',
      undefined,
      undefined,
      true,
    );
    expect(api.chain).toHaveBeenCalledTimes(1);
  });

  it('reads the chain again when the working company changes', async () => {
    api.chain.mockImplementation(async (companyId: string) => [
      row('presentation.scheme', 'light', at('company', companyId === 'c2' ? 'dark' : 'light')),
    ]);
    const scheme = settings().value(PRESENTATION.scheme);
    await settle();
    expect(scheme()).toBe('light');

    me.set({ user: { id: 'u1' }, company: { id: 'c2' } });
    await settle();

    expect(api.chain).toHaveBeenLastCalledWith('c2', 'presentation');
    expect(scheme()).toBe('dark');
  });

  it('reads the chain again when a setting changes in another tab or for the whole company, showing the old value meanwhile', async () => {
    api.chain.mockResolvedValue([row('presentation.scheme', 'light', at('user', 'light'))]);
    const scheme = settings().value(PRESENTATION.scheme);
    await settle();
    const answer = deferred<SettingRow[]>();
    api.chain.mockReturnValue(answer.promise);

    const listener = heard.find((entry) => entry.kinds.includes('setting'));
    listener?.handler([{ kind: 'setting', id: 's1', action: 'setting.changed', actor: null }]);
    await settle();
    expect(scheme()).toBe('light');

    answer.resolve([row('presentation.scheme', 'light', at('user', 'dark'))]);
    await settle();
    expect(api.chain).toHaveBeenCalledTimes(2);
    expect(scheme()).toBe('dark');
  });

  it('reads the chain again when an operator moves a platform setting, said to every screen', async () => {
    api.chain.mockResolvedValue([row('presentation.scheme', 'light', at('user', 'light'))]);
    settings();
    await settle();

    const listener = heard.find((entry) => entry.kinds.includes('platform_setting'));
    listener?.handler([
      { kind: 'platform_setting', id: null, action: 'platform_setting.changed', actor: null },
    ]);
    await settle();

    expect(api.chain).toHaveBeenCalledTimes(2);
  });

  it('reads the chain again once the connection is back, a setting changed meanwhile never being said', async () => {
    api.chain.mockResolvedValue([row('presentation.scheme', 'light', at('user', 'light'))]);
    const scheme = settings().value(PRESENTATION.scheme);
    await settle();
    api.chain.mockResolvedValue([row('presentation.scheme', 'light', at('user', 'dark'))]);

    expect(reconnected).toHaveLength(1);
    reconnected[0]();
    await settle();

    expect(api.chain).toHaveBeenCalledTimes(2);
    expect(scheme()).toBe('dark');
  });

  it('does not lose a choice made while the chain is still loading', async () => {
    const answer = deferred<SettingRow[]>();
    api.chain.mockReturnValue(answer.promise);
    const facade = settings();

    facade.set(PRESENTATION.density, 'compact');
    answer.resolve([row('presentation.density', 'comfortable')]);
    await settle();

    expect(facade.value(PRESENTATION.density)()).toBe('compact');
  });

  it('keeps the browser for the pages shown before anyone signs in', async () => {
    me.set(null);
    const facade = settings();

    facade.set(PRESENTATION.scheme, 'dark');
    await settle();

    expect(facade.value(PRESENTATION.scheme)()).toBe('dark');
    expect(storage.getItem('twes.settings.anonymous.presentation.scheme')).toBe('"dark"');
    expect(api.chain).not.toHaveBeenCalled();
    expect(api.change).not.toHaveBeenCalled();
  });

  it('answers the default for a value the API holds that the web does not accept', async () => {
    api.chain.mockResolvedValue([row('presentation.density', 'comfortable', at('user', 'cosy'))]);
    const facade = settings();
    await settle();

    expect(facade.value(PRESENTATION.density)()).toBe('comfortable');
  });

  it('answers a list screen its own layout, and the empty layout for one never arranged', async () => {
    const layout = { hidden: ['email'], order: [], widths: {}, sort: null };
    api.chain.mockResolvedValue([row('presentation.list.members', null, at('user', layout))]);
    const facade = settings();
    await settle();

    expect(facade.value(listPreferencesSetting('members'))()).toEqual(layout);
    expect(facade.value(listPreferencesSetting('customers'))().hidden).toEqual([]);
  });

  it('keeps the choice for the page when the API refuses it', async () => {
    api.change.mockRejectedValue(new Error('offline'));
    const facade = settings();
    await settle();

    facade.set(PRESENTATION.scheme, 'dark');
    await settle();

    expect(facade.value(PRESENTATION.scheme)()).toBe('dark');
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
      { kind: 'failure', key: 'feedback.choice_not_kept', params: undefined },
    ]);
  });

  it('keeps a refused choice through every read until the page is reloaded, as its message says', async () => {
    api.chain.mockResolvedValue([row('presentation.scheme', 'light')]);
    api.change.mockRejectedValueOnce(new Error('offline'));
    const facade = settings();
    await settle();
    facade.set(PRESENTATION.scheme, 'dark');
    await settle();

    // The connection back, then a change this tab made: each reads the chain, which never heard of the choice.
    reconnected[0]();
    await settle();
    facade.set(PRESENTATION.density, 'compact');
    heard[0].handler([]);
    await settle();

    expect(facade.value(PRESENTATION.scheme)()).toBe('dark');
  });

  it('follows the API again once a later choice of that setting is kept', async () => {
    api.change.mockRejectedValueOnce(new Error('offline'));
    const facade = settings();
    await settle();
    facade.set(PRESENTATION.scheme, 'dark');
    await settle();
    facade.set(PRESENTATION.scheme, 'light');
    await settle();

    // Changed since in another tab.
    api.chain.mockResolvedValue([row('presentation.scheme', 'light', at('user', 'dark'))]);
    reconnected[0]();
    await settle();

    expect(facade.value(PRESENTATION.scheme)()).toBe('dark');
  });

  it('keeps a choice over a read asked before it was kept, which could not hold it', async () => {
    const facade = settings();
    await settle();
    const early = deferred<SettingRow[]>();
    api.chain.mockReturnValueOnce(early.promise);
    reconnected[0]();

    facade.set(PRESENTATION.scheme, 'dark');
    await settle();
    early.resolve([row('presentation.scheme', 'light')]);
    await settle();

    expect(facade.value(PRESENTATION.scheme)()).toBe('dark');
  });

  it('forgets a refused choice with the company it was made in', async () => {
    api.change.mockRejectedValueOnce(new Error('offline'));
    const facade = settings();
    await settle();
    facade.set(PRESENTATION.scheme, 'dark');
    await settle();

    api.chain.mockResolvedValue([row('presentation.scheme', 'light')]);
    me.set({ user: { id: 'u1' }, company: { id: 'c2' } });
    await settle();

    expect(facade.value(PRESENTATION.scheme)()).toBe('light');
  });

  it('says a forgotten choice the API did not take, the level above shown for the page', async () => {
    api.reset.mockRejectedValue(new Error('offline'));
    const facade = settings();
    await settle();

    facade.reset(PRESENTATION.scheme);
    await settle();

    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
      { kind: 'failure', key: 'feedback.choice_not_kept', params: undefined },
    ]);
  });

  it('says nothing of a choice whose answer came for a session that moved', async () => {
    api.change.mockRejectedValue(new SessionLeft('/api/companies/c1/settings'));
    const facade = settings();
    await settle();

    facade.set(PRESENTATION.scheme, 'dark');
    await settle();

    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);
  });

  it('refuses a key nobody registered', () => {
    const invented = defineSetting('presentation.invented', 1, (raw) =>
      typeof raw === 'number' ? raw : undefined,
    );
    const facade = settings();

    expect(() => facade.value(invented)).toThrow(UnregisteredSetting);
    expect(() => facade.set(invented, 2)).toThrow(UnregisteredSetting);
    expect(() => facade.reset(invented)).toThrow(UnregisteredSetting);
  });
});
