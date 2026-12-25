// SPDX-License-Identifier: AGPL-3.0-or-later

import { DOCUMENT, inject, InjectionToken } from '@angular/core';
import { PageMemoryStorage, type SettingsStorage } from '../../settings/settings-facade';

/** How the phone reaches this installation: on the place's own network, or over its Tailscale one. */
export type PhoneWay = 'network' | 'tailnet';

/** An address a phone opens the link at, and the way that is. */
export interface PhoneLink {
  readonly way: PhoneWay;
  readonly url: string;
}

/** Where this computer remembers the way its phones come: kept on the device, since the phones used beside it are. */
export const PHONE_WAY_STORAGE = new InjectionToken<SettingsStorage>('PHONE_WAY_STORAGE', {
  providedIn: 'root',
  factory: () => {
    try {
      // Reading the property itself throws when site data is blocked.
      return inject(DOCUMENT).defaultView?.localStorage ?? new PageMemoryStorage();
    } catch {
      // failure-kept: site data blocked, what is chosen holds for this page.
      return new PageMemoryStorage();
    }
  },
});

export const PHONE_WAY_KEY = 'twes.scan.phone-way';

export function lastPhoneWay(storage: SettingsStorage): PhoneWay | null {
  try {
    const kept = storage.getItem(PHONE_WAY_KEY);
    return kept === 'network' || kept === 'tailnet' ? kept : null;
  } catch {
    // failure-kept: storage refused: the way is chosen as for a first time.
    return null;
  }
}

export function keepPhoneWay(storage: SettingsStorage, way: PhoneWay): void {
  try {
    storage.setItem(PHONE_WAY_KEY, way);
  } catch {
    // failure-kept: storage refused (site data blocked or full): the choice holds while this window is open.
  }
}
