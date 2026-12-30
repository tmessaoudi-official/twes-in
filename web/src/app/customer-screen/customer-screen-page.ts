// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  ElementRef,
  inject,
  Injector,
  signal,
  viewChild,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { Router } from '@angular/router';
import { CompanyBrand } from '../company/company-brand';
import { keepConnected } from '../notifications/live-connection';
import { TranslatePipe } from '@ngx-translate/core';
import { LatestRequest } from '../shared/feedback/request-state';
import { ReadFailed } from '../shared/feedback/read-failed';
import { CustomerView } from '../shared/customer-view/customer-view';
import { FormatFacade } from '../shared/i18n/format-facade';
import { AmountPipe, DayPipe } from '../shared/i18n/format-pipes';
import { Session } from '../shared/session/session';
import { CustomerScreenApi } from './customer-screen-api';
import {
  CUSTOMER_SCREEN_PLACE_STORAGE,
  forgetPlace,
  rememberedPlace,
  rememberPlace,
} from './customer-screen-place';
import type { ScreenPlace, ScreenProduct } from './customer-screen-types';
import { typedText } from '../shared/form/typed-text';
import { onceDrawn } from '../shared/a11y/once-drawn';

/**
 * The customer screen (docs/SPEC.md § 7, 2026-10-03 08:20): the one screen a customer may be left in front of. Opening
 * it holds the sign-in on it (`CustomerView`), and everything it draws is what the API sent of an allow-list — name, final
 * price, our own reference and barcode, in or out of stock when the company says so, the promotions open to everyone —
 * so there is no cost, no supplier and no other customer on it to hide. A scanner typing into the field and pressing
 * Enter is a search like any other. Outside the shell, so it carries no menu.
 *
 * It stands at one establishment and says that establishment's stock: at a company with several, it asks where it
 * stands the first time and remembers the answer on the device, per company. When the establishments cannot be read, it
 * stands where the device remembers, and waits when it remembers none: never at the default one, unsaid.
 */
@Component({
  selector: 'app-customer-screen-page',
  imports: [
    CompanyBrand,
    AmountPipe,
    DayPipe,
    FormsModule,
    MatButtonModule,
    MatCardModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    ReadFailed,
    TranslatePipe,
  ],
  templateUrl: './customer-screen-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CustomerScreenPage {
  private readonly api = inject(CustomerScreenApi);
  private readonly session = inject(Session);
  private readonly view = inject(CustomerView);
  private readonly router = inject(Router);
  private readonly format = inject(FormatFacade);
  private readonly storage = inject(CUSTOMER_SCREEN_PLACE_STORAGE);
  private readonly injector = inject(Injector);
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly field = viewChild<ElementRef<HTMLInputElement>>('field');
  /** The latest search, so that a slow earlier answer never replaces a later one. */
  private turn = 0;

  protected readonly words = signal('');
  /** What the last search asked, answered or still looked up. */
  private readonly asked = signal('');
  /** The words the list shown answers, for the line that says nothing was found for them. */
  protected readonly answered = signal('');
  /** The products the last search found; null before any search. */
  protected readonly results = signal<readonly ScreenProduct[] | null>(null);
  protected readonly failed = signal(false);
  protected readonly currency = computed(() => this.session.me()?.company?.currency ?? '');
  /** The establishments the screen may stand at; it asks only when there are several. */
  protected readonly places = signal<readonly ScreenPlace[]>([]);
  /** The establishments could not be read: said with « Réessayer », and read again with the next answer of the API. */
  protected readonly placesUnread = signal(false);
  private readonly placeReads = new LatestRequest();
  /** Where it stands; null says the default establishment's stock, which the API reads when none is named. */
  protected readonly place = signal<string | null>(null);
  protected readonly placeName = computed(
    () => this.places().find((place) => place.id === this.place())?.name ?? null,
  );
  /** Whether it is asking where it stands, which it does before it looks anything up. */
  protected readonly choosing = signal(false);
  /** Until the establishments are known, a search could only say the default one's stock: the field waits. */
  protected readonly ready = signal(false);

  constructor() {
    // Outside the shell, whose bell holds the connection of every other screen.
    keepConnected({ centre: false });
    void this.holdTheSignIn();
    void this.standSomewhere();
    // The screen faces a customer: a price, a promotion, a tax or the stock changed elsewhere shows without a reload.
    this.live.reloadOn(
      ['price_list', 'product', 'stock', 'delivery_note', 'invoice', 'tax_component'],
      () => this.readAgain(),
      this.destroyRef,
    );
  }

  private async readAgain(): Promise<void> {
    if (this.placesUnread()) await this.standSomewhere();
    await this.lookAgain();
  }

  /** The last search asked again, as it stands: the words and the field are left as they are. */
  private async lookAgain(): Promise<void> {
    const words = this.asked();
    const companyId = this.session.me()?.company?.id;
    if (this.results() === null || words === '' || companyId === undefined) return;
    const turn = ++this.turn;
    try {
      const found = await this.api.find(companyId, words, this.place());
      if (turn !== this.turn) return;
      this.answered.set(words);
      this.results.set(found);
    } catch {
      if (turn !== this.turn) return;
      this.results.set(null);
      this.failed.set(true);
    }
  }

  protected async standSomewhere(): Promise<void> {
    const companyId = this.session.me()?.company?.id;
    if (companyId === undefined) {
      this.ready.set(true);
      return;
    }
    const remembered = rememberedPlace(this.storage, companyId);
    try {
      await this.placeReads.take(
        () => this.api.places(companyId),
        (places) => {
          this.placesUnread.set(false);
          this.places.set(places);
          if (places.length > 1) {
            if (places.some((place) => place.id === remembered)) this.place.set(remembered);
            else this.choosing.set(true);
          } else {
            this.place.set(null);
          }
          this.ready.set(true);
          this.focusLater();
        },
      );
    } catch {
      // Said on the page, with « Réessayer ». A place deleted since is answered as not said, never as another's.
      this.placesUnread.set(true);
      if (remembered === null || this.ready()) return;
      this.place.set(remembered);
      this.ready.set(true);
      this.focusLater();
    }
  }

  protected choose(placeId: string): void {
    const companyId = this.session.me()?.company?.id;
    if (companyId === undefined) return;
    rememberPlace(this.storage, companyId, placeId);
    // What is still being looked up was asked where the screen stood before.
    this.turn++;
    this.place.set(placeId);
    this.choosing.set(false);
    this.results.set(null);
    this.failed.set(false);
    this.focusLater();
  }

  protected change(): void {
    this.choosing.set(true);
  }

  private focusLater(): void {
    onceDrawn(this.injector, () => this.field()?.nativeElement.focus());
  }

  protected async search(event: Event): Promise<void> {
    event.preventDefault();
    const words = typedText(this.words());
    const companyId = this.session.me()?.company?.id;
    if (words === '' || companyId === undefined) return;
    const turn = ++this.turn;
    this.words.set('');
    this.asked.set(words);
    try {
      const placeId = this.place();
      const found = await this.api.find(companyId, words, placeId);
      if (turn !== this.turn) return;
      this.answered.set(words);
      this.results.set(found);
      this.failed.set(false);
      if (this.placesUnread()) void this.standSomewhere();
      // The stock of a place deleted meanwhile is answered as not said: make sure the place is still there.
      if (placeId !== null && found.length > 0 && found.every((item) => item.inStock === null)) {
        await this.stillThere(companyId, placeId);
      }
    } catch {
      if (turn !== this.turn) return;
      // What a customer reads must not be a stale answer: the list is dropped and the line says it could not look.
      this.results.set(null);
      this.failed.set(true);
    }
    this.field()?.nativeElement.focus();
  }

  private async stillThere(companyId: string, placeId: string): Promise<void> {
    let places: ScreenPlace[];
    try {
      places = await this.api.places(companyId);
    } catch {
      // failure-kept: nothing says the place chosen is gone, so it stands.
      return;
    }
    // Another place chosen meanwhile is the person's, and stands.
    if (this.place() !== placeId || places.some((place) => place.id === placeId)) return;
    forgetPlace(this.storage, companyId);
    this.places.set(places);
    this.place.set(null);
    this.results.set(null);
    this.choosing.set(places.length > 1);
  }

  /** Without the API's hold the screen would be a page any other tab could leave: it goes home instead, `CustomerView` saying why. */
  private async holdTheSignIn(): Promise<void> {
    if (await this.view.on()) return;
    await this.router.navigateByUrl('/');
  }

  protected async leave(): Promise<void> {
    if (await this.view.leave()) await this.router.navigateByUrl('/');
  }

  /** A minimum quantity as the price list writes it, without the trailing zeros of its three decimals. */
  protected quantity(value: string): string {
    return this.format.quantity(value);
  }
}
