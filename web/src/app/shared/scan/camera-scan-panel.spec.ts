// SPDX-License-Identifier: AGPL-3.0-or-later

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
import { Session } from '../session/session';
import { BrowserStorageSettings } from '../settings/browser-storage-settings';
import { PageMemoryStorage, SETTINGS_STORAGE, SettingsFacade } from '../settings/settings-facade';
import { provideQuietFeedback } from '../testing/feedback';
import { BarcodeReader } from './barcode-reader';
import { Camera, type CameraDevice, CameraRefused } from './camera';
import { CAMERA_CHOICE_KEY, CameraScanPanel } from './camera-scan-panel';
import { CAMERA_FRAME_MS } from './camera-scanning';
import { LoadFailed } from '../errors/load-failed';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({});
  }
}

/** A stream as far as the panel touches it: tracks it stops when it is done with them. */
function stream() {
  const stop = vi.fn();
  return { stream: { getTracks: () => [{ stop }] } as unknown as MediaStream, stop };
}

describe('CameraScanPanel', () => {
  const devices: CameraDevice[] = [
    { id: 'front', label: 'Front camera' },
    { id: 'back', label: 'Back camera' },
  ];
  const camera = {
    available: () => true,
    devices: vi.fn(async () => devices),
    open: vi.fn(),
  };
  const read = vi.fn(async (): Promise<readonly string[]> => []);
  let fixture: ComponentFixture<CameraScanPanel>;
  let storage: PageMemoryStorage;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  /** Opens the panel and waits until it has asked for a camera and, when one opened, listed them. */
  async function open(): Promise<void> {
    fixture = TestBed.createComponent(CameraScanPanel);
    fixture.detectChanges();
    await vi.waitFor(() => expect(camera.open).toHaveBeenCalled());
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  beforeEach(() => {
    storage = new PageMemoryStorage();
    camera.open.mockReset();
    camera.devices.mockClear();
    read.mockReset().mockResolvedValue([]);
    TestBed.configureTestingModule({
      imports: [CameraScanPanel],
      providers: [
        provideTranslateService(),
        provideTranslateLoader(StaticLoader),
        provideQuietFeedback(),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MatDialogRef, useValue: { close: vi.fn() } },
        { provide: Camera, useValue: camera },
        { provide: SETTINGS_STORAGE, useValue: storage },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: Session, useValue: { me: () => null } },
        { provide: BarcodeReader, useValue: { read } },
      ],
    });
  });

  it('opens the camera facing away the first time, then offers every camera by its name', async () => {
    camera.open.mockResolvedValue(stream().stream);
    await open();

    expect(camera.open).toHaveBeenCalledWith(null);
    q('camera-choice')!.click();
    await settle();
    const options = document.body.querySelectorAll('[role="option"]');
    expect(
      Array.from(options).map((option) =>
        option.querySelector('[data-option-label]')?.textContent?.trim(),
      ),
    ).toEqual(['Front camera', 'Back camera']);
  });

  it('opens the camera chosen here last time, and remembers a new choice', async () => {
    storage.setItem(CAMERA_CHOICE_KEY, 'back');
    const first = stream();
    camera.open.mockResolvedValueOnce(first.stream).mockResolvedValueOnce(stream().stream);
    await open();
    expect(camera.open).toHaveBeenLastCalledWith('back');

    q('camera-choice')!.click();
    await settle();
    document.body.querySelector<HTMLElement>('[data-testid="camera-choice-option-front"]')!.click();
    await settle();
    await vi.waitFor(() => expect(camera.open).toHaveBeenLastCalledWith('front'));

    expect(first.stop).toHaveBeenCalled();
    expect(camera.open).toHaveBeenLastCalledWith('front');
    expect(storage.getItem(CAMERA_CHOICE_KEY)).toBe('front');
  });

  it('falls back to any camera when the one remembered is gone', async () => {
    storage.setItem(CAMERA_CHOICE_KEY, 'unplugged');
    camera.open
      .mockRejectedValueOnce(new CameraRefused('none'))
      .mockResolvedValueOnce(stream().stream);
    await open();

    expect(camera.open.mock.calls).toEqual([['unplugged'], [null]]);
    expect(q('camera-refused')).toBeNull();
  });

  it('says why the camera would not open', async () => {
    camera.open.mockRejectedValue(new CameraRefused('denied'));
    await open();

    expect(q('camera-refused')?.textContent).toContain('scan.camera.refused.denied');
  });

  /** A camera the browser opens only when told to: two choices in a row are both still opening. */
  function opensLater(): { opened: MediaStream; stop: ReturnType<typeof vi.fn>; open: () => void } {
    const made = stream();
    let open = (): void => undefined;
    camera.open.mockImplementationOnce(
      () =>
        new Promise<MediaStream>((resolve) => {
          open = () => resolve(made.stream);
        }),
    );
    return { opened: made.stream, stop: made.stop, open: () => open() };
  }

  async function chooseCamera(id: string): Promise<void> {
    q('camera-choice')!.click();
    await settle();
    document.body.querySelector<HTMLElement>(`[data-testid="camera-choice-option-${id}"]`)!.click();
    await settle();
  }

  it.each([
    ['in the order asked', ['front', 'back']],
    ['the last one first', ['back', 'front']],
  ] as const)(
    'keeps only the camera chosen last when two open %s, and lets the other go',
    async (_, order) => {
      camera.open.mockResolvedValueOnce(stream().stream);
      await open();
      const cameras = { front: opensLater(), back: opensLater() };
      await chooseCamera('front');
      await chooseCamera('back');
      await vi.waitFor(() => expect(camera.open).toHaveBeenLastCalledWith('back'));

      for (const id of order) {
        cameras[id].open();
        await settle();
        await new Promise((resolve) => setTimeout(resolve));
      }

      expect(cameras.front.stop).toHaveBeenCalled();
      expect(cameras.back.stop).not.toHaveBeenCalled();
      const video = fixture.nativeElement.querySelector('video') as HTMLVideoElement;
      expect(video.srcObject).toBe(cameras.back.opened);
    },
  );

  it('lets the screen sleep again when its wake lock is granted after the panel closed', async () => {
    const release = vi.fn(async () => undefined);
    let grant = (): void => undefined;
    Object.defineProperty(navigator, 'wakeLock', {
      configurable: true,
      value: {
        request: () =>
          new Promise<{ release: () => Promise<void> }>((resolve) => {
            grant = () => resolve({ release });
          }),
      },
    });
    try {
      camera.open.mockResolvedValue(stream().stream);
      await open();

      fixture.destroy();
      grant();
      await new Promise((resolve) => setTimeout(resolve));

      expect(release).toHaveBeenCalledTimes(1);
    } finally {
      delete (navigator as unknown as Record<string, unknown>)['wakeLock'];
    }
  });

  it('leaves no listener behind when it closes before the browser gave the camera', async () => {
    const late = opensLater();
    fixture = TestBed.createComponent(CameraScanPanel);
    fixture.detectChanges();
    await vi.waitFor(() => expect(camera.open).toHaveBeenCalled());
    const listened = vi.spyOn(document, 'addEventListener');

    fixture.destroy();
    late.open();
    await new Promise((resolve) => setTimeout(resolve));

    expect(late.stop).toHaveBeenCalled();
    expect(listened.mock.calls.map(([type]) => type)).not.toContain('visibilitychange');
    listened.mockRestore();
  });

  it('says a camera that stopped by itself, and opens it again on asking', async () => {
    const track = { stop: vi.fn(), onended: null as (() => void) | null };
    camera.open.mockResolvedValueOnce({ getTracks: () => [track] } as unknown as MediaStream);
    await open();

    track.onended?.();
    fixture.detectChanges();
    expect(q('camera-refused')?.textContent).toContain('scan.camera.refused.lost');

    camera.open.mockResolvedValueOnce(stream().stream);
    q('camera-retry')!.click();
    await settle();
    expect(camera.open).toHaveBeenCalledTimes(2);
    expect(q('camera-refused')).toBeNull();
  });

  it('says the code reader could not be loaded rather than read nothing, and loads it again on asking', async () => {
    const context = vi
      .spyOn(HTMLCanvasElement.prototype, 'getContext')
      .mockReturnValue({ drawImage: vi.fn(), getImageData: vi.fn() } as never);
    const wide = vi.spyOn(HTMLVideoElement.prototype, 'videoWidth', 'get').mockReturnValue(640);
    try {
      camera.open.mockResolvedValue(stream().stream);
      read.mockRejectedValueOnce(new LoadFailed(new Error('offline')));
      await open();
      await vi.waitFor(() => {
        fixture.detectChanges();
        expect(q('camera-refused')?.textContent).toContain('scan.camera.refused.decoder');
      });
      // Not asked for again on every frame: a reader that did not load waits for the person.
      await new Promise((resolve) => setTimeout(resolve, CAMERA_FRAME_MS * 3));
      expect(read).toHaveBeenCalledOnce();

      q('camera-retry')!.click();
      await settle();
      await vi.waitFor(() => expect(read.mock.calls.length).toBeGreaterThan(1));
      fixture.detectChanges();
      expect(q('camera-refused')).toBeNull();
    } finally {
      context.mockRestore();
      wide.mockRestore();
    }
  });

  it('lets go of the camera when it closes', async () => {
    const opened = stream();
    camera.open.mockResolvedValue(opened.stream);
    await open();

    fixture.destroy();

    expect(opened.stop).toHaveBeenCalled();
  });
});
