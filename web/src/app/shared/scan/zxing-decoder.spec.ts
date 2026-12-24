// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import { LoadFailed } from '../errors/load-failed';
import { ZxingBarcodeReader } from './zxing-barcode-reader';
import { codeReader, composeCode, type Zxing } from './zxing-decoder';

describe('composeCode', () => {
  it('types a GS1 label as a GS1 scanner does: its symbology identifier, then its data with the separators', () => {
    expect(
      composeCode({
        text: '0113017620422000\u001d10LOT-7',
        symbologyIdentifier: ']C1',
        contentType: 'GS1',
        isValid: true,
      }),
    ).toBe(']C10113017620422000\u001d10LOT-7');
  });

  it('types any other code as its text alone', () => {
    expect(
      composeCode({
        text: '3017620422003',
        symbologyIdentifier: ']E0',
        contentType: 'Text',
        isValid: true,
      }),
    ).toBe('3017620422003');
  });

  it('types nothing for a symbol that did not decode', () => {
    expect(
      composeCode({
        text: '301762',
        symbologyIdentifier: ']E0',
        contentType: 'Text',
        isValid: false,
      }),
    ).toBeNull();
    expect(
      composeCode({ text: '', symbologyIdentifier: ']Q1', contentType: 'Text', isValid: true }),
    ).toBeNull();
  });
});

const frame = {} as ImageData;
const read = [{ text: 'X-9', symbologyIdentifier: ']C0', contentType: 'Text', isValid: true }];

describe('codeReader', () => {
  const library = () => ({
    prepareZXingModule: vi.fn(async () => undefined),
    purgeZXingModule: vi.fn(),
    readBarcodes: vi.fn(async () => read),
  });
  const reader = (load: () => Promise<ReturnType<typeof library>>) =>
    codeReader(load as unknown as () => Promise<Zxing>);

  it('loads the decoder once, with the first frame', async () => {
    const zxing = library();
    const load = vi.fn(async () => zxing);
    const readCodes = reader(load);
    expect(load).not.toHaveBeenCalled();

    expect(await readCodes(frame)).toEqual(['X-9']);
    expect(await readCodes(frame)).toEqual(['X-9']);

    expect(load).toHaveBeenCalledOnce();
    expect(zxing.prepareZXingModule).toHaveBeenCalledOnce();
  });

  it('loads its code again after a failure, which it names as a part that could not be fetched', async () => {
    const load = vi.fn(async () => library()).mockRejectedValueOnce(new TypeError('offline'));
    const readCodes = reader(load);

    await expect(readCodes(frame)).rejects.toBeInstanceOf(LoadFailed);
    expect(await readCodes(frame)).toEqual(['X-9']);
  });

  it('forgets the WebAssembly that did not arrive, which the library would answer for ever', async () => {
    const zxing = library();
    zxing.prepareZXingModule.mockRejectedValueOnce(new Error('offline'));
    const readCodes = reader(async () => zxing);

    await expect(readCodes(frame)).rejects.toBeInstanceOf(LoadFailed);
    expect(zxing.purgeZXingModule).toHaveBeenCalledOnce();
    expect(await readCodes(frame)).toEqual(['X-9']);
  });

  it('does not take a frame it cannot read for a decoder that did not load', async () => {
    const zxing = library();
    zxing.readBarcodes.mockRejectedValueOnce(new Error('frame lost'));
    const readCodes = reader(async () => zxing);

    await expect(readCodes(frame)).rejects.toThrow('frame lost');
    expect(zxing.purgeZXingModule).not.toHaveBeenCalled();
  });
});

describe('ZxingBarcodeReader', () => {
  it('fetches the decoder again after it could not be', async () => {
    const load = vi
      .fn(async () => ({ readCodes: async () => ['X-9'] }))
      .mockRejectedValueOnce(new TypeError('offline'));
    const reader = new ZxingBarcodeReader(load);

    await expect(reader.read(frame)).rejects.toBeInstanceOf(LoadFailed);
    expect(await reader.read(frame)).toEqual(['X-9']);
    expect(await reader.read(frame)).toEqual(['X-9']);
    expect(load).toHaveBeenCalledTimes(2);
  });
});
