// SPDX-License-Identifier: AGPL-3.0-or-later

import { DOCUMENT, inject, InjectionToken, type Signal } from '@angular/core';

/**
 * One named preference: its key, the value used until someone chooses, and the parser that turns whatever was
 * stored into a valid value or `undefined` (stored data is never trusted, it may predate a release).
 */
export interface SettingDefinition<T> {
  readonly key: string;
  readonly fallback: T;
  readonly parse: (raw: unknown) => T | undefined;
}

export class UnregisteredSetting extends Error {
  constructor(key: string) {
    super(`setting "${key}" is not registered in settings-registry.ts`);
    this.name = 'UnregisteredSetting';
  }
}

/**
 * The port every screen reads its presentation preferences through: the application answers it from the API
 * (platform → company → role → user), a test from the browser's storage.
 */
export abstract class SettingsFacade {
  /** The current value for the signed-in user, following sign-in changes. Throws UnregisteredSetting. */
  abstract value<T>(setting: SettingDefinition<T>): Signal<T>;

  /** Throws UnregisteredSetting. */
  abstract set<T>(setting: SettingDefinition<T>, value: T): void;

  /** Forgets the person's choice: the value returns to what the level above holds, the declared default when none does. */
  abstract reset<T>(setting: SettingDefinition<T>): void;

  /**
   * Reads the chain again, for a screen that wrote a setting by another route than this facade, as the company's
   * settings are through `SettingsApi`. The answer to such a write says what it changed, which this tab hears too; this
   * asks at once, without counting on that word.
   */
  abstract refresh(): void;
}

export type SettingsStorage = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>;

/** A storage that lasts as long as the page: what the adapter uses when the browser refuses its own. */
export class PageMemoryStorage implements SettingsStorage {
  private readonly items = new Map<string, string>();

  getItem(key: string): string | null {
    return this.items.get(key) ?? null;
  }

  setItem(key: string, value: string): void {
    this.items.set(key, value);
  }

  removeItem(key: string): void {
    this.items.delete(key);
  }
}

export const SETTINGS_STORAGE = new InjectionToken<SettingsStorage>('SETTINGS_STORAGE', {
  providedIn: 'root',
  factory: () => {
    try {
      // Reading the property itself throws when site data is blocked.
      const storage = inject(DOCUMENT).defaultView?.localStorage;
      return storage ?? new PageMemoryStorage();
    } catch {
      // failure-kept: site data blocked, what is chosen holds for this page.
      return new PageMemoryStorage();
    }
  },
});
