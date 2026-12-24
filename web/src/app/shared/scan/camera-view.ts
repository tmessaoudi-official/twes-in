// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  inject,
  type OnInit,
  output,
  computed,
  signal,
  viewChild,
} from '@angular/core';
import { FormsModule } from '@angular/forms';
import { TranslatePipe } from '@ngx-translate/core';
import { ReadFailed } from '../feedback/read-failed';
import { Select, type SelectOption } from '../form/select';
import { SETTINGS_STORAGE, SettingsFacade } from '../settings/settings-facade';
import { PRESENTATION } from '../settings/settings-registry';
import { signalRead } from './scan-signal';
import { BarcodeReader } from './barcode-reader';
import { Camera, type CameraDevice, CameraRefused, type CameraRefusal } from './camera';
import { CAMERA_FRAME_MS, CameraScanning } from './camera-scanning';

/** Where this browser remembers the camera picked last (a per-viewer convenience, never needed to work). */
export const CAMERA_CHOICE_KEY = 'twes.scan.camera';

/** Why no code is read: the camera did not open, it stopped once open, or its frames have no decoder. */
type CameraTrouble = CameraRefusal | 'lost' | 'decoder';

/** The widest frame handed to the decoder; a larger one costs time and reads no better. */
const FRAME_MAX_WIDTH = 960;

/**
 * This device's camera as a scanner that keeps scanning (docs/SPEC.md § 7, 2026-09-23 09:45, slice 3): the camera's
 * picture, a choice of camera, and each code read the moment it comes into view, with a beep and a buzz as a handheld
 * scanner gives. Where a code goes is the host's: the panel beside a page, or a phone lent to a computer (slice 4).
 */
@Component({
  selector: 'app-camera-view',
  imports: [FormsModule, ReadFailed, Select, TranslatePipe],
  templateUrl: './camera-view.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'flex flex-col gap-3' },
})
export class CameraView implements OnInit {
  private readonly camera = inject(Camera);
  private readonly reader = inject(BarcodeReader);
  private readonly storage = inject(SETTINGS_STORAGE);
  private readonly settings = inject(SettingsFacade);
  private readonly feedback = this.settings.value(PRESENTATION.scanFeedback);
  private readonly recountMs = this.settings.value(PRESENTATION.scanRecountMs);
  /** Each code as it comes into view, composed as a handheld scanner would type it. */
  readonly read = output<string>();
  private readonly video = viewChild.required<ElementRef<HTMLVideoElement>>('video');

  protected readonly devices = signal<readonly CameraDevice[]>([]);
  /** A camera by the name its device gives it, or by its place in the list where it gives none. */
  protected readonly deviceOptions = computed<SelectOption[]>(() =>
    this.devices().map((device, index) => ({
      value: device.id,
      label: device.label || 'scan.camera.unnamed',
      ownWords: device.label !== '',
      params: { number: index + 1 },
      testId: `camera-choice-option-${device.id}`,
    })),
  );
  protected readonly chosen = signal<string | null>(null);
  protected readonly refused = signal<CameraTrouble | null>(null);
  protected readonly lastRead = signal<string | null>(null);

  private stream: MediaStream | null = null;
  private timer: ReturnType<typeof setTimeout> | null = null;
  private reading = false;
  private closed = false;
  /** Which opening is the latest: a camera the browser opens after another was chosen is let go, never shown. */
  private opening = 0;
  private wakeLock: { release(): Promise<void> } | null = null;
  private readonly canvas = document.createElement('canvas');
  private readonly scanning = new CameraScanning({
    now: () => performance.now(),
    read: () => this.readFrame(),
    accept: (code) => this.accept(code),
    absentMs: () => this.recountMs(),
  });

  constructor() {
    inject(DestroyRef).onDestroy(() => {
      this.closed = true;
      this.stop();
      if (this.timer !== null) clearTimeout(this.timer);
      void this.wakeLock?.release().catch(() => {
        // failure-kept: the browser may decline; the lock goes with the page anyway.
      });
      document.removeEventListener('visibilitychange', this.keepAwake);
    });
  }

  async ngOnInit(): Promise<void> {
    await this.start(this.storage.getItem(CAMERA_CHOICE_KEY));
    // Closed while the browser was asking the person: there is nothing left to keep awake.
    if (this.closed) return;
    document.addEventListener('visibilitychange', this.keepAwake);
    void this.keepAwake();
    this.tick();
  }

  protected async choose(deviceId: string): Promise<void> {
    try {
      this.storage.setItem(CAMERA_CHOICE_KEY, deviceId);
    } catch {
      // failure-kept: storage full or refused: the choice holds until the panel closes.
    }
    await this.start(deviceId);
  }

  /** Opens the camera chosen again, after it stopped or its decoder could not be fetched. */
  protected retry(): Promise<void> {
    return this.start(this.chosen());
  }

  private async start(deviceId: string | null): Promise<void> {
    this.stop();
    const asked = ++this.opening;
    let opened: MediaStream;
    try {
      opened = await this.camera.open(deviceId);
    } catch (error) {
      // A later choice is opening: its own answer is the one to say.
      if (asked !== this.opening) return;
      const reason = error instanceof CameraRefused ? error.reason : 'unsupported';
      // The camera remembered is gone (unplugged, another device): any camera does.
      if (reason === 'none' && deviceId !== null) return this.start(null);
      this.refused.set(reason);
      return;
    }
    if (this.closed || asked !== this.opening) {
      for (const track of opened.getTracks()) track.stop();
      return;
    }
    this.stream = opened;
    for (const track of opened.getTracks()) {
      // Unplugged, taken by another application or withdrawn: the browser says it here, never to who stopped it.
      track.onended = () => {
        if (this.stream === opened) this.giveUp('lost');
      };
    }
    this.refused.set(null);
    this.chosen.set(deviceId);
    const video = this.video().nativeElement;
    video.srcObject = this.stream;
    void video.play?.()?.catch(() => {
      // failure-kept: the browser may refuse to play before a gesture; the panel says a camera that does not open on its own.
    });
    // Named only once the person has allowed a camera: asked again now that they have.
    // answer-order: the cameras this browser has, the same for whoever asks last.
    this.devices.set(await this.camera.devices());
  }

  /** Lets the camera go and says why: a picture left on view would look as if it were still read. */
  private giveUp(why: CameraTrouble): void {
    this.stop();
    this.refused.set(why);
  }

  private stop(): void {
    for (const track of this.stream?.getTracks() ?? []) track.stop();
    this.stream = null;
  }

  private tick(): void {
    if (this.closed) return;
    this.timer = setTimeout(async () => {
      if (!this.reading) {
        this.reading = true;
        try {
          await this.scanning.frame();
        } catch {
          // The one thing a frame throws: its decoder could not be fetched.
          if (!this.closed) this.giveUp('decoder');
        }
        this.reading = false;
      }
      this.tick();
    }, CAMERA_FRAME_MS);
  }

  private async readFrame(): Promise<readonly string[]> {
    const video = this.video().nativeElement;
    if (this.stream === null || video.videoWidth === 0) return [];
    const scale = Math.min(1, FRAME_MAX_WIDTH / video.videoWidth);
    this.canvas.width = Math.round(video.videoWidth * scale);
    this.canvas.height = Math.round(video.videoHeight * scale);
    const context = this.canvas.getContext('2d', { willReadFrequently: true });
    if (context === null) return [];
    context.drawImage(video, 0, 0, this.canvas.width, this.canvas.height);
    return this.reader.read(context.getImageData(0, 0, this.canvas.width, this.canvas.height));
  }

  private accept(code: string): void {
    this.lastRead.set(code);
    signalRead(this.feedback());
    this.read.emit(code);
  }

  /** The screen stays on while the camera scans; the browser drops the lock when the page is hidden. */
  private readonly keepAwake = async (): Promise<void> => {
    if (this.closed || document.visibilityState !== 'visible') return;
    const wakeLock = (
      navigator as { wakeLock?: { request(type: 'screen'): Promise<{ release(): Promise<void> }> } }
    ).wakeLock;
    try {
      const held = (await wakeLock?.request('screen')) ?? null;
      // Granted once the panel had closed: the screen may sleep again.
      if (this.closed)
        void held?.release().catch(() => {
          // failure-kept: the browser may decline; the lock goes with the page anyway.
        });
      else this.wakeLock = held;
    } catch {
      // Refused (battery saver, an unsupported browser): the camera scans all the same.
      this.wakeLock = null;
    }
  };
}
