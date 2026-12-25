// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MatDialogRef } from '@angular/material/dialog';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { PhonePairingDialog } from './phone-pairing-dialog';
import { type PairingState, PhonePairing } from './phone-pairing';
import type { PhoneWay } from './phone-way';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

describe('PhonePairingDialog', () => {
  const state = signal<PairingState | null>(null);
  const oneWay = {
    links: [{ way: 'network', url: 'https://twes.example/pair#abc' }],
    way: 'network',
  } as const;
  const pairing = {
    state,
    comeBy: vi.fn((way: PhoneWay) => state.update((held) => held && { ...held, way })),
    open: vi.fn(async () => {
      state.set({ id: 'p-1', ...oneWay, phone: 'waiting' });
    }),
    end: vi.fn(() => state.set(null)),
    ensure: vi.fn(async () => {
      if (state() === null) await pairing.open();
    }),
  };
  const close = vi.fn();
  let fixture: ComponentFixture<PhonePairingDialog>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(PhonePairingDialog);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    state.set(null);
    pairing.open.mockClear();
    pairing.end.mockClear();
    pairing.ensure.mockClear();
    close.mockReset();
    TestBed.configureTestingModule({
      imports: [PhonePairingDialog],
      providers: [
        provideTranslateService(),
        provideTranslateLoader(StaticLoader),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close } },
        { provide: PhonePairing, useValue: pairing },
      ],
    });
  });

  it('asks for a live link on opening, and shows it as a code and as an address', async () => {
    await open();

    expect(pairing.ensure).toHaveBeenCalledOnce();
    expect(q('phone-pair-qr')?.querySelectorAll('rect[data-module]').length).toBeGreaterThan(100);
    expect(q('phone-pair-url')?.textContent).toContain('https://twes.example/pair#abc');
    expect(q('phone-pair-status')?.textContent).toContain('scan.phone.waiting');
  });

  it('keeps the link already open, and says when the phone is there', async () => {
    state.set({ id: 'p-1', ...oneWay, phone: 'connected' });
    await open();

    expect(pairing.open).not.toHaveBeenCalled();
    expect(q('phone-pair-status')?.textContent).toContain('scan.phone.connected');
  });

  it('says the code lapsed in place of the code, and makes a new one on request', async () => {
    await open();
    state.set({ id: 'p-1', ...oneWay, phone: 'expired' });
    fixture.detectChanges();

    expect(q('phone-pair-qr')).toBeNull();
    expect(q('phone-pair-url')).toBeNull();
    expect(q('phone-pair-status')?.textContent).toContain('scan.phone.expired');
    expect(q('phone-pair-end')).toBeNull();
    pairing.open.mockClear();

    q('phone-pair-renew')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(pairing.open).toHaveBeenCalledOnce();
    expect(q('phone-pair-status')?.textContent).toContain('scan.phone.waiting');
    expect(q('phone-pair-renew')).toBeNull();
  });

  it('says the link could not be prepared, and prepares it on asking again', async () => {
    pairing.ensure.mockRejectedValueOnce(new Error('down'));
    await open();

    expect(q('phone-pair-opening')).toBeNull();
    expect(q('phone-pair-failed')?.textContent).toContain('scan.phone.not_opened');

    q('phone-pair-retry')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(q('phone-pair-failed')).toBeNull();
    expect(q('phone-pair-status')?.textContent).toContain('scan.phone.waiting');
  });

  it('says so too when a new code could not be made in place of the lapsed one', async () => {
    await open();
    state.set({ id: 'p-1', ...oneWay, phone: 'expired' });
    fixture.detectChanges();
    pairing.open.mockImplementationOnce(async () => {
      state.set(null);
      throw new Error('down');
    });

    q('phone-pair-renew')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(q('phone-pair-failed')).not.toBeNull();
    expect(q('phone-pair-retry')).not.toBeNull();
  });

  it('says the phone is gone when the lending ends while it is open, and offers a new code', async () => {
    await open();
    state.set(null);
    fixture.detectChanges();

    expect(q('phone-pair-opening')).toBeNull();
    expect(q('phone-pair-status')?.textContent).toContain('scan.phone.ended');
    q('phone-pair-retry')!.click();
    await fixture.whenStable();
    expect(pairing.open).toHaveBeenCalledTimes(2);
  });

  it('says nothing of the way where there is one, and with two shows the link of the one chosen', async () => {
    await open();
    expect(q('phone-pair-ways')).toBeNull();

    state.set({
      id: 'p-1',
      links: [...oneWay.links, { way: 'tailnet', url: 'https://shop-pc.tail1234.ts.net/pair#abc' }],
      way: 'network',
      phone: 'waiting',
    });
    fixture.detectChanges();
    expect(q('phone-pair-url')?.textContent).toContain('https://twes.example/pair#abc');
    expect(q('phone-pair-way-hint')?.textContent).toContain('scan.phone.way.network_hint');

    q('phone-pair-tailnet')!.querySelector('button')!.click();
    fixture.detectChanges();

    expect(pairing.comeBy).toHaveBeenCalledExactlyOnceWith('tailnet');
    expect(q('phone-pair-url')?.textContent).toContain('https://shop-pc.tail1234.ts.net/pair#abc');
    expect(q('phone-pair-way-hint')?.textContent).toContain('scan.phone.way.tailnet_hint');
  });

  it('lets the phone go', async () => {
    await open();

    q('phone-pair-end')!.click();

    expect(pairing.end).toHaveBeenCalled();
    expect(close).toHaveBeenCalled();
  });
});
