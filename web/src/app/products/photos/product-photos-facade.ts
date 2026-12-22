// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, inject, Injectable, signal } from '@angular/core';
import { requestState } from '../../shared/feedback/request-state';
import { OpenSubject } from '../../shared/feedback/open-subject';
import { moved } from '../homes/product-home-order';
import { ProductPhotosApi, ProductPhotosRefused } from './product-photos-api';
import type { PhotoSize, ProductPhotoRefusal, ProductPhotoRow } from './product-photos-types';
import { failureOf } from '../../shared/errors/unknown-refusal-api';

/**
 * One product's photos: its gallery in order, one main. Its own facade, as each tab of the product has one: a gallery
 * that fails to load or refuses a photo says so about itself, not about the whole product.
 */
@Injectable()
export class ProductPhotos {
  private readonly api = inject(ProductPhotosApi);
  private readonly photosSignal = signal<readonly ProductPhotoRow[]>([]);
  private readonly state = requestState<ProductPhotoRefusal>((error) =>
    error instanceof ProductPhotosRefused ? error.refusal : { code: failureOf(error), params: {} },
  );
  private readonly loadedForSignal = signal<string | null>(null);
  /** The product whose gallery is held, one after the other on the same page. */
  private readonly product = new OpenSubject(() => {
    this.photosSignal.set([]);
    this.loadedForSignal.set(null);
  });

  readonly photos = this.photosSignal.asReadonly();
  readonly busy = this.state.busy;
  /** Why the last change was refused; null once another succeeds. */
  readonly refusal = this.state.error;
  /** Whether `refusal` is a read's failure, which « Réessayer » answers; a refused upload is not. */
  readonly readFailed = this.state.readFailed;
  readonly main = computed(() => this.photosSignal().find((photo) => photo.main) ?? null);
  /** The product whose gallery is held: what is held answers for that product only. */
  readonly loadedFor = this.loadedForSignal.asReadonly();

  async load(companyId: string, productId: string): Promise<void> {
    await this.state.read(() =>
      this.product.open(
        productId,
        () => this.api.list(companyId, productId),
        (photos) => {
          this.photosSignal.set(photos);
          this.loadedForSignal.set(productId);
        },
      ),
    );
  }

  clearError(): void {
    this.state.clearError();
  }

  /** A photo sent, last in the gallery; main when it is the first. */
  async add(companyId: string, productId: string, file: File): Promise<boolean> {
    return this.change(companyId, productId, () => this.api.add(companyId, productId, file));
  }

  async markMain(companyId: string, productId: string, photoId: string): Promise<boolean> {
    return this.change(companyId, productId, () =>
      this.api.markMain(companyId, productId, photoId),
    );
  }

  /** A photo one step towards the start (−1) or the end (1); which one is main does not change. */
  async move(
    companyId: string,
    productId: string,
    photoId: string,
    step: -1 | 1,
  ): Promise<boolean> {
    const ids = this.photosSignal().map((photo) => photo.id);
    const next = moved(ids, photoId, step);
    return next.every((id, index) => id === ids[index])
      ? false
      : this.order(companyId, productId, next);
  }

  /** The gallery in this order, every photo named once: what a drag drops. */
  async order(companyId: string, productId: string, ids: readonly string[]): Promise<boolean> {
    // Shown at once in the order asked, as the drag left it; the API's answer replaces it.
    const byId = new Map(this.photosSignal().map((photo) => [photo.id, photo]));
    const arranged = ids.flatMap((id) => byId.get(id) ?? []);
    if (arranged.length === byId.size) this.photosSignal.set(arranged);
    return this.change(companyId, productId, () => this.api.order(companyId, productId, ids));
  }

  async remove(companyId: string, productId: string, photoId: string): Promise<boolean> {
    return this.change(companyId, productId, () => this.api.remove(companyId, productId, photoId));
  }

  /** A removed photo back where it was: what « Annuler » on the toast does. */
  async restore(companyId: string, productId: string, photoId: string): Promise<boolean> {
    return this.change(companyId, productId, () => this.api.restore(companyId, productId, photoId));
  }

  url(companyId: string, productId: string, photoId: string, size: PhotoSize): string {
    return this.api.url(companyId, productId, photoId, size);
  }

  private async change(
    companyId: string,
    productId: string,
    call: () => Promise<unknown>,
  ): Promise<boolean> {
    // What the gallery holds now, whoever else changed it meanwhile.
    const reread = () =>
      this.product.again(
        productId,
        () => this.api.list(companyId, productId),
        (photos) => this.photosSignal.set(photos),
      );
    if (await this.state.write(call, { reread })) return true;
    // A refused change is read again too, a drag shown at once going back to the order kept.
    await this.state.readAfter(reread);
    return false;
  }
}
