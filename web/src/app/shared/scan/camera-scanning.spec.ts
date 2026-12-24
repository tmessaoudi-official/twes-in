// SPDX-License-Identifier: AGPL-3.0-or-later

import { LoadFailed } from '../errors/load-failed';
import { describe, expect, it } from 'vitest';
import {
  CAMERA_ABSENT_FRAMES,
  CAMERA_ABSENT_MS,
  CAMERA_FRAME_MS,
  CameraScanning,
} from './camera-scanning';

/** A camera whose frames are the codes a test says it sees, and a clock the test moves. */
function rig(seen: (at: number) => readonly string[], absentMs?: () => number) {
  let now = 0;
  const accepted: string[] = [];
  const scanning = new CameraScanning({
    now: () => now,
    read: () => Promise.resolve(seen(now)),
    accept: (code) => accepted.push(code),
    ...(absentMs === undefined ? {} : { absentMs }),
  });
  const at = async (time: number) => {
    now = time;
    await scanning.frame();
  };
  return { scanning, accepted, at };
}

describe('CameraScanning', () => {
  it('counts a code once while it stays in view, however many frames show it', async () => {
    const { accepted, at } = rig(() => ['3017620422003']);

    for (let time = 0; time <= 5000; time += 100) await at(time);

    expect(accepted).toEqual(['3017620422003']);
  });

  it('counts it again once it has left the view and come back, as a till counts a second item', async () => {
    const { accepted, at } = rig((time) =>
      time < 1000 || time >= 1000 + CAMERA_ABSENT_MS ? ['3017620422003'] : [],
    );

    for (let time = 0; time <= 1000 + CAMERA_ABSENT_MS + 500; time += 100) await at(time);

    expect(accepted).toEqual(['3017620422003', '3017620422003']);
  });

  it('waits as long as the company says before a code counts again', async () => {
    const away = (time: number) => (time >= 1000 && time < 1000 + 1500 ? [] : ['ABC-1']);
    const patient = rig(away, () => 2000);
    const quick = rig(away, () => 1000);

    for (let time = 0; time <= 4000; time += 100) {
      await patient.at(time);
      await quick.at(time);
    }

    expect(patient.accepted).toEqual(['ABC-1']);
    expect(quick.accepted).toEqual(['ABC-1', 'ABC-1']);
  });

  it('does not count a code that only flickered out for a frame or two', async () => {
    const { accepted, at } = rig((time) => (time === 300 || time === 400 ? [] : ['ABC-1']));

    for (let time = 0; time <= 2000; time += 100) await at(time);

    expect(accepted).toEqual(['ABC-1']);
  });

  it('counts a code held in view once when the machine reads its frames slower than the absence', async () => {
    // A busy till or an old phone decodes a frame in more than CAMERA_ABSENT_MS: the label never left the view, so
    // the time between two frames showing it is no absence, and the item is not counted twice.
    const { accepted, at } = rig(() => ['3017620422003']);

    for (let time = 0; time <= 5 * (CAMERA_ABSENT_MS + 200); time += CAMERA_ABSENT_MS + 200)
      await at(time);

    expect(accepted).toEqual(['3017620422003']);
  });

  it('does not count a code that flickered out for a frame or two on a slow machine', async () => {
    const step = CAMERA_ABSENT_MS + 200;
    const { accepted, at } = rig((time) =>
      time === 2 * step || time === 3 * step ? [] : ['ABC-1'],
    );

    for (let time = 0; time <= 6 * step; time += step) await at(time);

    expect(accepted).toEqual(['ABC-1']);
  });

  it('counts it again on a slow machine once it stayed out of view for as many frames as a flicker cannot', async () => {
    const step = CAMERA_ABSENT_MS + 200;
    const gone = (time: number) => time >= 2 * step && time < (2 + CAMERA_ABSENT_FRAMES) * step;
    const { accepted, at } = rig((time) => (gone(time) ? [] : ['ABC-1']));

    for (let time = 0; time <= (4 + CAMERA_ABSENT_FRAMES) * step; time += step) await at(time);

    expect(accepted).toEqual(['ABC-1', 'ABC-1']);
  });

  it.each([
    [200, 1],
    [450, 2],
  ])(
    'still counts again as soon as a company chose (%i ms) at the camera’s own pace, %i empty frame(s) apart',
    async (absent, empty) => {
      // The frames asked of a short absence are those it spans at CAMERA_FRAME_MS, so the setting means what it says.
      const back = (1 + empty) * CAMERA_FRAME_MS;
      const { accepted, at } = rig(
        (time) => (time > 0 && time < back ? [] : ['ABC-1']),
        () => absent,
      );

      for (let time = 0; time <= back; time += CAMERA_FRAME_MS) await at(time);

      expect(accepted).toEqual(['ABC-1', 'ABC-1']);
    },
  );

  it('counts another code at once, and each code of a frame holding several', async () => {
    const { accepted, at } = rig((time) => (time < 500 ? ['A-1'] : ['A-1', 'B-2']));

    for (let time = 0; time <= 1000; time += 100) await at(time);

    expect(accepted).toEqual(['A-1', 'B-2']);
  });

  it('says a decoder that did not load, which no later frame would read either', async () => {
    const scanning = new CameraScanning({
      now: () => 0,
      read: () => Promise.reject(new LoadFailed(new Error('offline'))),
      accept: () => undefined,
    });

    await expect(scanning.frame()).rejects.toBeInstanceOf(LoadFailed);
  });

  it('keeps scanning when a frame cannot be read', async () => {
    let calls = 0;
    const accepted: string[] = [];
    const scanning = new CameraScanning({
      now: () => calls * 100,
      read: () => {
        calls += 1;
        return calls === 1 ? Promise.reject(new Error('frame lost')) : Promise.resolve(['X-9']);
      },
      accept: (code) => accepted.push(code),
    });

    await scanning.frame();
    await scanning.frame();

    expect(accepted).toEqual(['X-9']);
  });
});
