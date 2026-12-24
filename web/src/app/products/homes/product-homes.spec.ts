// SPDX-License-Identifier: AGPL-3.0-or-later

import { UnsavedChanges } from '../../shared/form/unsaved-changes';
import { computed, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../../auth/auth-facade';
import type { StockLocationRow } from '../../inventory/inventory-types';
import type { UnreadPart } from '../../shared/errors/unknown-refusal';
import { Session } from '../../shared/session/session';
import {
  provideQuietFeedback,
  RecordedFeedback,
  successToasts,
} from '../../shared/testing/feedback';
import { Feedback } from '../../shared/feedback/feedback';
import { ProductHomes } from './product-homes-facade';
import { ProductHomesSection } from './product-homes';
import { groupByEstablishment } from './product-home-order';
import type { ProductHomeRow } from '../products-types';
import { announceSaved } from '../../shared/testing/live';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({ products: { homes: { add: 'Ajouter', clear: 'Retirer', main: 'Principal' } } });
  }
}

const location = (id: string, code: string, extra: Partial<StockLocationRow> = {}) =>
  ({
    id,
    establishmentId: 'e1',
    parentId: null,
    kind: 'zone',
    code,
    name: `Zone ${code}`,
    isDefault: false,
    childCount: 0,
    movementCount: 0,
    drawnOnFloorId: null,
    ...extra,
  }) as StockLocationRow;

const home: ProductHomeRow = {
  id: 'h1',
  establishmentId: 'e1',
  establishmentCode: 'SIEGE',
  establishmentName: 'Siège',
  locationId: 'l1',
  locationCode: 'A-12',
  locationName: 'Zone A-12',
  position: 0,
  main: true,
};
const second: ProductHomeRow = {
  ...home,
  id: 'h2',
  locationId: 'l2',
  locationCode: 'B-03',
  locationName: 'Zone B-03',
  position: 1,
  main: false,
};

describe('ProductHomesSection', () => {
  const homes = signal<readonly ProductHomeRow[]>([]);
  const locations = signal<readonly StockLocationRow[]>([location('l1', 'A-12')]);
  const homesRead = signal(true);
  const readFailed = signal(false);
  const shownError = signal<string | null>(null);
  const unreadParts = signal<readonly UnreadPart[]>([]);
  const facade = {
    homes: homes.asReadonly(),
    homesRead: homesRead.asReadonly(),
    groups: computed(() => groupByEstablishment(homes())),
    locations: locations.asReadonly(),
    busy: signal(false).asReadonly(),
    error: shownError.asReadonly(),
    readFailed: readFailed.asReadonly(),
    unreadParts: unreadParts.asReadonly(),
    load: vi.fn(),
    add: vi.fn(),
    move: vi.fn(),
    remove: vi.fn(),
    putBack: vi.fn(async () => 'saved'),
  };
  const auth = { me: () => ({ user: { id: 'u1' }, company: { id: 'c1', name: 'Acme' } }) };
  let fixture: ComponentFixture<ProductHomesSection>;
  /** What the section told the product page about the product's version. */
  const moved: string[] = [];

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function open(readOnly = false): Promise<void> {
    fixture = TestBed.createComponent(ProductHomesSection);
    fixture.componentRef.setInput('productId', 'p1');
    fixture.componentRef.setInput('version', 7);
    fixture.componentRef.setInput('readOnly', readOnly);
    moved.length = 0;
    fixture.componentInstance.moved.subscribe((how) => moved.push(how));
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    homesRead.set(true);
    readFailed.set(false);
    shownError.set(null);
    unreadParts.set([]);
    homes.set([]);
    locations.set([location('l1', 'A-12')]);
    facade.load.mockReset().mockResolvedValue(undefined);
    facade.add.mockReset().mockResolvedValue('saved');
    facade.move.mockReset().mockResolvedValue('saved');
    facade.remove.mockReset().mockResolvedValue('saved');
    TestBed.configureTestingModule({
      imports: [ProductHomesSection],
      providers: [
        ...provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: ProductHomes, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
      ],
    });
  });

  it('reads this product’s homes and the locations it may be given', async () => {
    await open();

    expect(facade.load).toHaveBeenCalledWith('c1', 'p1');
  });

  // The homes stand under their establishment's name: one renamed elsewhere is read again too.
  it.each(['product_home_location', 'stock_location', 'establishment'])(
    'reads the homes again when %s changes elsewhere',
    async (kind) => {
      await open();
      facade.load.mockClear().mockResolvedValue(undefined);

      await announceSaved(kind, 'x1');

      expect(facade.load).toHaveBeenCalledWith('c1', 'p1');
    },
  );

  it('says so plainly while the product lives nowhere in particular', async () => {
    await open();

    expect(q('product-homes-none')).not.toBeNull();
    expect(q('product-homes-list')).toBeNull();
  });

  it('says nothing of homes nobody read, and adds none over them', async () => {
    homesRead.set(false);
    readFailed.set(true);
    shownError.set('network');

    await open();
    fixture.componentInstance['chosen'].set('l1');
    fixture.detectChanges();

    expect(q('product-homes-error')).not.toBeNull();
    expect(q('product-homes-none')).toBeNull();
    expect((q('product-home-add') as HTMLButtonElement).disabled).toBe(true);

    homesRead.set(true);
    fixture.detectChanges();
    expect((q('product-home-add') as HTMLButtonElement).disabled).toBe(false);
  });

  it('shows each home by its establishment and the location a person reads', async () => {
    homes.set([home]);

    await open();

    expect(q('product-homes-group-e1')?.textContent).toContain('Siège');
    expect(q('product-homes-group-e1')?.textContent).toContain('A-12');
    expect(q('product-homes-none')).toBeNull();
  });

  it('shows a main home first and the others after it, in their order', async () => {
    homes.set([second, home]);

    await open();

    const rows = Array.from(
      fixture.nativeElement.querySelectorAll('[data-testid="product-homes-list"] li'),
    ) as HTMLElement[];
    expect(rows.map((row) => row.textContent)).toEqual([
      expect.stringContaining('A-12'),
      expect.stringContaining('B-03'),
    ]);
    expect(q('product-home-main-l1')).not.toBeNull();
    expect(q('product-home-main-l2')).toBeNull();
  });

  it('adds the chosen place after the others and says it was saved', async () => {
    await open();
    fixture.componentInstance['chosen'].set('l1');
    fixture.detectChanges();
    // A place chosen and not added holds the page until it is.
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);

    q('product-home-add')!.click();
    await fixture.whenStable();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);

    // The product's version the homes were read at: they are shown beside the product form.
    expect(facade.add).toHaveBeenCalledWith('c1', 'p1', 'l1', 7);
    expect(successToasts()).toContain('products.homes.saved');
    expect(moved).toEqual(['saved']);
  });

  it('keeps the place chosen next while the one before it is being added', async () => {
    locations.set([location('l1', 'A-12'), location('l2', 'B-03')]);
    await open();
    fixture.componentInstance['chosen'].set('l1');
    fixture.detectChanges();
    facade.add.mockImplementationOnce(async () => {
      fixture.componentInstance['chosen'].set('l2');
      return 'saved';
    });

    q('product-home-add')!.click();
    await fixture.whenStable();

    expect(fixture.componentInstance['chosen']()).toBe('l2');
  });

  it('says nothing saved and tells the product page when the product was saved since', async () => {
    facade.add.mockResolvedValue('changed');
    await open();
    fixture.componentInstance['chosen'].set('l1');
    fixture.detectChanges();

    q('product-home-add')!.click();
    await fixture.whenStable();

    expect(successToasts()).not.toContain('products.homes.saved');
    expect(moved).toEqual(['changed']);
  });

  it('tells the product page nothing when a home is refused for itself', async () => {
    facade.add.mockResolvedValue('refused');
    await open();
    fixture.componentInstance['chosen'].set('l1');
    fixture.detectChanges();

    q('product-home-add')!.click();
    await fixture.whenStable();

    expect(moved).toEqual([]);
  });

  /** Nothing chosen is not a home at the empty string: the API would answer 422 on a claim nobody made. */
  it('does not add while no location is chosen', async () => {
    await open();

    expect((q('product-home-add') as HTMLButtonElement).disabled).toBe(true);
  });

  it('moves a home along its order, the main one having nothing above it and the last nothing below', async () => {
    homes.set([home, second]);
    await open();

    expect((q('product-home-up-l1') as HTMLButtonElement).disabled).toBe(true);
    expect((q('product-home-down-l2') as HTMLButtonElement).disabled).toBe(true);
    q('product-home-up-l2')!.click();
    await fixture.whenStable();

    expect(facade.move).toHaveBeenCalledWith('c1', 'p1', second, -1, 7);
    expect(successToasts()).toContain('products.homes.reordered');
    expect(moved).toEqual(['saved']);
  });

  it('removes one home, naming it', async () => {
    homes.set([home, second]);
    await open();

    q('product-home-remove-l1')!.click();
    await fixture.whenStable();

    expect(facade.remove).toHaveBeenCalledWith('c1', 'p1', home, 7);
    expect(successToasts()).toContain('products.homes.cleared');
    expect(moved).toEqual(['saved']);

    // Undo first: « Annuler » puts it back where it stood, on the version the product page holds then.
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    expect(said[0].action?.key).toBe('products.homes.undo');
    fixture.componentRef.setInput('version', 8);
    said[0].action!.run();
    await fixture.whenStable();
    expect(facade.putBack).toHaveBeenCalledWith('c1', 'p1', home, 8);
  });

  /** A home is set with product.write; somebody who may only read one sees where it lives and changes nothing. */
  it('offers neither the picker nor a change to somebody who may not write', async () => {
    homes.set([home, second]);

    await open(true);

    expect(q('product-homes-list')).not.toBeNull();
    expect(q('product-home-main-l1')).not.toBeNull();
    expect(q('product-home-add')).toBeNull();
    expect(q('product-home-remove-l1')).toBeNull();
    expect(q('product-home-up-l2')).toBeNull();
  });

  it('keeps the homes when the stock could not read its locations, naming them under the intro', async () => {
    homes.set([home]);
    locations.set([]);
    unreadParts.set([{ unread: 'stock_locations', code: 'not_found' }]);
    await open();

    expect(q('product-home-main-l1')).not.toBeNull();
    expect(q('product-homes-unread-stock_locations')?.textContent?.trim()).toBe(
      'unread.stock_locations',
    );
    expect(q('product-homes-error')).toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open();
    shownError.set('network');
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(q('product-homes-error')).not.toBeNull();
    expect(q('product-homes-retry')).toBeNull();

    readFailed.set(true);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    const before = facade.load.mock.calls.length;
    q('product-homes-retry')!.click();

    expect(facade.load).toHaveBeenCalledTimes(before + 1);
  });
});
