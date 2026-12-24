// SPDX-License-Identifier: AGPL-3.0-or-later

import type { BarcodeReader } from './barcode-reader';
import { loadOnce } from './load-once';

type BarcodeDecoder = typeof import('./zxing-decoder');

/**
 * The camera's decoder, zxing-cpp (`zxing-decoder.ts`), which `BarcodeReader` answers with; what reads a frame is loaded
 * with the first frame. It implements the port rather than extending it, so the port can name it without a cycle.
 */
export class ZxingBarcodeReader implements BarcodeReader {
  private readonly decoder: () => Promise<Pick<BarcodeDecoder, 'readCodes'>>;

  constructor(
    load: () => Promise<Pick<BarcodeDecoder, 'readCodes'>> = () => import('./zxing-decoder'),
  ) {
    this.decoder = loadOnce(load);
  }

  async read(frame: ImageData): Promise<readonly string[]> {
    return (await this.decoder()).readCodes(frame);
  }
}
