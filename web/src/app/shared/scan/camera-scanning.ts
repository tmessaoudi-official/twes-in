// SPDX-License-Identifier: AGPL-3.0-or-later

import { LoadFailed } from '../errors/load-failed';

/**
 * How long a code must have been out of the camera's view before it counts again. A camera sees the same label on
 * every frame for as long as it is held up, where a handheld scanner reads it once per trigger; a till counts the
 * second item when it is presented again, so the label must first have left the view. Short enough for a cashier's
 * pace, long enough that a frame or two lost to blur is not a new item.
 */
export const CAMERA_ABSENT_MS = 700;

/**
 * How many frames in a row must have been read without a code before it counts again, beside `CAMERA_ABSENT_MS`. Time
 * alone is no proof the label left: a busy till or an old phone decodes a frame in more than the absence, and a label
 * held still was counted on every frame. A frame or two lost to blur is not a new item, however slow the machine.
 */
export const CAMERA_ABSENT_FRAMES = 3;

/** How often a frame is asked for: fast enough to feel instant, slow enough to leave the page its breath. */
export const CAMERA_FRAME_MS = 150;

/**
 * The frames in a row a code must have been missing from before it counts again: those the absence a company chose
 * leaves room for at the camera's own pace, so a short one still means what it says, and never more than
 * `CAMERA_ABSENT_FRAMES`.
 */
function framesAsked(absentMs: number): number {
  return Math.min(CAMERA_ABSENT_FRAMES, Math.max(1, Math.ceil(absentMs / CAMERA_FRAME_MS) - 1));
}

/** What the scanning loop needs from the world: a clock, a reading of the current frame, and where a code goes. */
export interface CameraScanningPorts {
  readonly now: () => number;
  /** The codes on the frame showing now, composed as a handheld scanner would type them. */
  readonly read: () => Promise<readonly string[]>;
  readonly accept: (code: string) => void;
  /** How long a code must have been out of view before it counts again; `CAMERA_ABSENT_MS` unless a company chose. */
  readonly absentMs?: () => number;
}

/**
 * The camera as a scanner that never stops (docs/SPEC.md § 7, 2026-09-23 09:45, slice 3): each frame is read, and a
 * code counts when it comes into view — once while it stays there, again once it has left and come back.
 */
export class CameraScanning {
  /** When each code was last seen on a frame. */
  private readonly lastSeen = new Map<string, number>();
  /** How many frames in a row were read without each code since it was last seen. */
  private readonly framesWithout = new Map<string, number>();

  constructor(private readonly ports: CameraScanningPorts) {}

  /**
   * Reads one frame. A frame that cannot be read is skipped: the next one is a moment away. A decoder that could not be
   * fetched is thrown (`LoadFailed`): no frame is read without it.
   */
  async frame(): Promise<void> {
    let codes: readonly string[];
    try {
      codes = await this.ports.read();
    } catch (error) {
      if (error instanceof LoadFailed) throw error;
      return;
    }
    const now = this.ports.now();
    const inView = new Set(codes);
    for (const code of this.lastSeen.keys())
      if (!inView.has(code)) this.framesWithout.set(code, (this.framesWithout.get(code) ?? 0) + 1);
    for (const code of inView) {
      const last = this.lastSeen.get(code);
      const away = this.framesWithout.get(code) ?? 0;
      this.lastSeen.set(code, now);
      this.framesWithout.set(code, 0);
      const absent = this.ports.absentMs?.() ?? CAMERA_ABSENT_MS;
      if (last === undefined || (away >= framesAsked(absent) && now - last >= absent))
        this.ports.accept(code);
    }
  }
}
