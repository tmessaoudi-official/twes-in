// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { StepUp } from '../shared/step-up/step-up';
import { CompanyApi, CompanyRefused } from './company-api';
import type {
  CompanyError,
  CompanyProfile,
  CompanyProfileChanges,
  RemovedLogo,
} from './company-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The profile of the company being worked in, and its revision. */
@Injectable({ providedIn: 'root' })
export class CompanyProfileFacade {
  private readonly api = inject(CompanyApi);
  private readonly stepUp = inject(StepUp);
  private readonly profileSignal = sessionSignal<CompanyProfile | null>(null);
  private readonly state = requestState(codeOf);
  private readonly reads = new LatestRequest();
  private readonly logoRefusalSignal = sessionSignal<FieldRefusal | null>(null);

  readonly profile = this.profileSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  /** The fields the last save was refused on, each with the reason the screens translate. */
  readonly refusals = this.state.refusals;
  /** What the API refused of the picture last sent, for the zone that took it to say; null once one is kept. */
  readonly logoRefusal = this.logoRefusalSignal.asReadonly();

  /** The profile is opened: what was refused of a picture on an earlier visit is no longer said. */
  forgetLogoRefusal(): void {
    this.logoRefusalSignal.set(null);
  }

  async load(companyId: string): Promise<void> {
    await this.state.read(() =>
      this.reads.take(
        () => this.api.profile(companyId),
        (profile) => this.profileSignal.set(profile),
      ),
    );
  }

  /** True when the API kept the revision; the page then shows what it kept, normalised. */
  async save(
    companyId: string,
    changes: CompanyProfileChanges,
    version: number | null,
  ): Promise<boolean> {
    return this.state.write(async () => {
      // New bank details wait for the person to prove who they are again; the rest of the profile asks nothing.
      const kept = await this.stepUp.retrying(
        () => this.api.reviseProfile(companyId, changes, version),
        (error) => error instanceof CompanyRefused && error.code === 'step_up_required',
        'step_up.intro_sensitive',
      );
      // A read asked before the save would put back what it replaced.
      this.reads.next();
      // answer-order: the save's own answer, newer than every read, which the line above drops.
      this.profileSignal.set(kept);
    });
  }

  clearError(): void {
    this.state.clearError();
  }

  /** True when the API kept the picture; the profile then names the new version, so the screen reads it again. */
  async uploadLogo(companyId: string, file: File): Promise<boolean> {
    this.logoRefusalSignal.set(null);
    const answer = await this.state.writeOrRefuse(async () => {
      const logoVersion = await this.api.uploadLogo(companyId, file);
      // answer-order: the picture's version alone, merged into whatever profile is held.
      this.profileSignal.update((profile) => (profile ? { ...profile, logoVersion } : profile));
    }, refusalsOf);
    // What was refused of the picture (empty, too large or wide, not one) is said where it was chosen.
    if (answer !== null && 'refused' in answer)
      // answer-order: the zone takes one picture at a time.
      this.logoRefusalSignal.set(answer.refused[0] ?? null);
    return answer !== null && 'kept' in answer;
  }

  /**
   * The company has no logo afterwards: the one taken off, which « Annuler » puts back, null when it had none, false
   * when the removal failed, said through the error.
   */
  async removeLogo(companyId: string): Promise<RemovedLogo | null | false> {
    let removed: RemovedLogo | null = null;
    const done = await this.changeLogo(async () => {
      removed = await this.api.removeLogo(companyId);
      return null;
    });
    return done ? removed : false;
  }

  /** True when the logo taken off is the logo again; the profile then names its version. */
  async restoreLogo(companyId: string, logoId: string): Promise<boolean> {
    return this.changeLogo(() => this.api.restoreLogo(companyId, logoId));
  }

  private async changeLogo(change: () => Promise<string | null>): Promise<boolean> {
    return this.state.write(async () => {
      const logoVersion = await change();
      // answer-order: the picture's version alone, merged into whatever profile is held.
      this.profileSignal.update((profile) => (profile ? { ...profile, logoVersion } : profile));
    });
  }
}

function codeOf(error: unknown): CompanyError | UnknownRefusal {
  return error instanceof CompanyRefused ? error.code : failureOf(error);
}

function refusalsOf(error: unknown): readonly FieldRefusal[] {
  return error instanceof CompanyRefused ? error.refusals : [];
}
