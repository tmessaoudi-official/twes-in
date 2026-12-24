// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  input,
  type OnInit,
  output,
  signal,
} from '@angular/core';
import { LiveChanges } from '../../shared/realtime/live-changes';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../../auth/auth-facade';
import { locationLabels } from '../../inventory/inventory-forms';
import { Label } from '../../shared/a11y/label';
import { Feedback } from '../../shared/feedback/feedback';
import { saidOfTheOneLeft } from '../../shared/feedback/undone-elsewhere';
import { Select } from '../../shared/form/select';
import { UnsavedChanges } from '../../shared/form/unsaved-changes';
import { StatusBadge } from '../../shared/ui/status-badge';
import { type HomesWrite, ProductHomes } from './product-homes-facade';
import type { ProductHomeRow } from '../products-types';
import { ReadFailed } from '../../shared/feedback/read-failed';
import { UnreadParts } from '../../shared/feedback/unread-parts';
import { RefusalPipe } from '../../shared/errors/refusal-pipe';

/**
 * Where a product normally lives: several places per establishment, in an order, the first the main one a receipt
 * proposes (docs/SPEC.md rows 101 and 188).
 *
 * A home is a PROPOSAL: it is what a receipt offers so a person putting goods away answers that question once
 * instead of on every receipt, and nothing here refuses a movement to anywhere else. So removing one is an ordinary
 * button and not a confirmed destruction — nothing is lost, and the same shelf can be added again in one step.
 */
@Component({
  selector: 'app-product-homes',
  imports: [
    RefusalPipe,
    ReadFailed,
    UnreadParts,
    FormsModule,
    MatButtonModule,
    MatIconModule,
    Select,
    StatusBadge,
    TranslatePipe,
    Label,
  ],
  templateUrl: './product-homes.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProductHomesSection implements OnInit {
  private readonly homes = inject(ProductHomes);
  private readonly auth = inject(AuthFacade);
  private readonly feedback = inject(Feedback);
  private readonly destroyRef = inject(DestroyRef);

  readonly productId = input.required<string>();
  /** The product's version, which a write sends back: the homes are shown beside the product form and move it. */
  readonly version = input.required<number>();
  readonly readOnly = input(false);
  /**
   * The product's version moved here (`saved`), or a write was refused as made over one saved since (`changed`): the
   * product page reads the product again, so its form stands on the version the homes left.
   */
  readonly moved = output<'saved' | 'changed'>();

  protected readonly groups = this.homes.groups;
  protected readonly homesRead = this.homes.homesRead;
  protected readonly busy = this.homes.busy;
  protected readonly error = this.homes.error;
  protected readonly readFailed = this.homes.readFailed;
  protected readonly unreadParts = this.homes.unreadParts;
  protected readonly chosen = signal('');
  /** A place chosen and not added yet. */
  private readonly unsaved = computed(() => (this.chosen() === '' ? 0 : 1));

  /** Every location of the company, read as a person reads a shelf: its path, then its name. */
  protected readonly choices = computed(() =>
    [...locationLabels(this.homes.locations())].map(([value, label]) => ({ value, label })),
  );

  private readonly companyId = computed(() => this.auth.me()?.company?.id ?? null);

  constructor() {
    inject(UnsavedChanges).declare(this.unsaved);
    // A home given or taken elsewhere, or a location or an establishment renamed, shows here at once.
    inject(LiveChanges).reloadOn(
      ['product_home_location', 'stock_location', 'establishment'],
      async () => {
        const companyId = this.companyId();
        if (companyId !== null) await this.homes.load(companyId, this.productId());
      },
      this.destroyRef,
    );
  }

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    const companyId = this.companyId();
    if (companyId !== null) void this.homes.load(companyId, this.productId());
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.companyId();
    if (companyId !== null) await this.homes.load(companyId, this.productId());
  }

  protected async add(): Promise<void> {
    const companyId = this.companyId();
    const locationId = this.chosen();
    if (companyId === null || locationId === '') return;
    const outcome = await this.homes.add(companyId, this.productId(), locationId, this.version());
    if (outcome === 'saved') {
      if (this.chosen() === locationId) this.chosen.set('');
      this.feedback.success('products.homes.saved');
    }
    this.told(outcome);
  }

  protected async move(home: ProductHomeRow, step: -1 | 1): Promise<void> {
    const companyId = this.companyId();
    if (companyId === null) return;
    const outcome = await this.homes.move(companyId, this.productId(), home, step, this.version());
    if (outcome === 'saved') this.feedback.success('products.homes.reordered');
    this.told(outcome);
  }

  protected async remove(home: ProductHomeRow): Promise<void> {
    const companyId = this.companyId();
    if (companyId === null) return;
    const outcome = await this.homes.remove(companyId, this.productId(), home, this.version());
    // Undo first: nothing asks before a home is taken off, and « Annuler » puts it back where it stood.
    if (outcome === 'saved') {
      this.feedback.success(
        'products.homes.cleared',
        {},
        { key: 'products.homes.undo', run: () => void this.putBack(companyId, home) },
      );
    }
    this.told(outcome);
  }

  /** On the version the product holds when « Annuler » is pressed, which the removal moved. */
  private async putBack(companyId: string, home: ProductHomeRow): Promise<void> {
    const outcome = await this.homes.putBack(companyId, this.productId(), home, this.version());
    if (outcome === 'saved') this.feedback.success('products.homes.put_back');
    if (!this.destroyRef.destroyed) this.told(outcome);
    // The toast outlived the tab: another product may be open, whose page must not say this one's refusal as its own.
    else if (outcome === 'changed') this.feedback.failure('live.saved_since');
    else if (outcome === 'refused') saidOfTheOneLeft(this.feedback, 'products.errors', this.homes);
  }

  private told(outcome: HomesWrite): void {
    if (outcome !== 'refused') this.moved.emit(outcome);
  }
}
