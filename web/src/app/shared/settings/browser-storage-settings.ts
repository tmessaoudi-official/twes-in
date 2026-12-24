// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, DestroyRef, inject, Injectable, type Signal, signal } from '@angular/core';
import { Session } from '../session/session';
import {
  SETTINGS_STORAGE,
  type SettingDefinition,
  SettingsFacade,
  UnregisteredSetting,
} from './settings-facade';
import { isRegisteredSetting } from './settings-registry';
import { StorageChanges } from './storage-changes';

const FORGOTTEN = Symbol('forgotten');

/** One person's key for one setting, written out whole so the stored-items gate reads it. */
function storageKeyOf(user: string, setting: string): string {
  return `twes.settings.${user}.${setting}`;
}

/** Where every key of this adapter starts (`twes.settings.`), which a change in another tab is told by. */
const PREFIX = storageKeyOf('', '').slice(0, -1);

/**
 * Presentation preferences kept in the browser, one key per user and setting (`twes.settings.<user>.<key>`).
 * Every write is also remembered for the page, so a browser that refuses storage still gets a working screen.
 */
@Injectable()
export class BrowserStorageSettings extends SettingsFacade {
  private readonly session = inject(Session);
  private readonly storage = inject(SETTINGS_STORAGE);
  private readonly written = signal(new Map<string, unknown>());

  constructor() {
    super();
    // A choice made in another tab wins over one this page made before it: it is the latest, and the one stored.
    inject(StorageChanges).follow(
      (key) => key.startsWith(PREFIX),
      // Forgetting what this page wrote makes every answer read the storage again.
      () => this.written.set(new Map()),
      inject(DestroyRef),
    );
  }

  value<T>(setting: SettingDefinition<T>): Signal<T> {
    this.assertRegistered(setting);
    return computed(() => {
      const key = this.storageKey(setting);
      const written = this.written();
      if (written.has(key)) {
        const value = written.get(key);
        return value === FORGOTTEN ? setting.fallback : (value as T);
      }
      return this.read(key, setting);
    });
  }

  set<T>(setting: SettingDefinition<T>, value: T): void {
    this.assertRegistered(setting);
    const key = this.storageKey(setting);
    this.remember(key, value);
    try {
      this.storage.setItem(key, JSON.stringify(value));
    } catch {
      // failure-kept: blocked or full storage: the page keeps the choice until it is reloaded.
    }
  }

  /** Nothing to read again: this adapter's answer is already whatever the browser holds right now. */
  refresh(): void {
    return;
  }

  reset<T>(setting: SettingDefinition<T>): void {
    this.assertRegistered(setting);
    const key = this.storageKey(setting);
    this.remember(key, FORGOTTEN);
    try {
      this.storage.removeItem(key);
    } catch {
      // failure-kept: same as set: the page already answers the default.
    }
  }

  private read<T>(key: string, setting: SettingDefinition<T>): T {
    try {
      const raw = this.storage.getItem(key);
      return raw === null ? setting.fallback : (setting.parse(JSON.parse(raw)) ?? setting.fallback);
    } catch {
      // failure-kept: storage refused, or not what this page wrote: the default.
      return setting.fallback;
    }
  }

  private remember(key: string, value: unknown): void {
    this.written.update((written) => new Map(written).set(key, value));
  }

  private storageKey(setting: SettingDefinition<unknown>): string {
    return storageKeyOf(this.session.me()?.user.id ?? 'anonymous', setting.key);
  }

  private assertRegistered(setting: SettingDefinition<unknown>): void {
    if (!isRegisteredSetting(setting.key)) throw new UnregisteredSetting(setting.key);
  }
}
