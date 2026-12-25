// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  type OnInit,
  signal,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import { MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { TranslatePipe } from '@ngx-translate/core';
import { QrCode } from '../../qr/qr-code';
import { PhonePairing } from './phone-pairing';

/**
 * Lends a phone to this tab as a scanner (docs/SPEC.md § 7, 2026-09-23 09:45, slice 4): the link as a QR code for the
 * phone's camera and as an address to type, whether the phone is there yet, and the way to let it go. Closing the
 * dialog keeps the phone scanning; letting it go, leaving or signing out ends it. A code no phone opened in time is
 * said to have lapsed, and a link that could not be prepared to have failed, with a new one a press away. Where the
 * installation is reached over Tailscale too, the person says which way the phone comes: both carry the same link.
 */
@Component({
  selector: 'app-phone-pairing-dialog',
  imports: [
    MatButtonModule,
    MatButtonToggleModule,
    MatDialogModule,
    MatIconModule,
    TranslatePipe,
    QrCode,
  ],
  templateUrl: './phone-pairing-dialog.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PhonePairingDialog implements OnInit {
  protected readonly pairing = inject(PhonePairing);
  private readonly dialog = inject(MatDialogRef<PhonePairingDialog>);
  /** A code is being asked for: one press asks once. */
  protected readonly opening = signal(false);
  /** The code last asked for could not be made. */
  protected readonly failed = signal(false);

  /** The address shown: the one for the way chosen. */
  protected readonly url = computed(() => {
    const state = this.pairing.state();
    return state?.links.find((link) => link.way === state.way)?.url ?? '';
  });

  /** Opened again, it shows a code a phone can still claim: the one held, or a new one when it lapsed. */
  ngOnInit(): Promise<void> {
    return this.prepare(() => this.pairing.ensure());
  }

  protected async renew(): Promise<void> {
    if (this.opening()) return;
    await this.prepare(() => this.pairing.open());
  }

  private async prepare(asked: () => Promise<void>): Promise<void> {
    this.opening.set(true);
    this.failed.set(false);
    try {
      await asked();
    } catch {
      this.failed.set(true);
    } finally {
      this.opening.set(false);
    }
  }

  protected end(): void {
    this.pairing.end();
    this.dialog.close();
  }
}
