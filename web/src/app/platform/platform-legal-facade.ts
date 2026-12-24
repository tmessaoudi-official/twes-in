// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, inject, Injectable } from '@angular/core';
import { Feedback } from '../shared/feedback/feedback';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { saidAlready, sessionLeft } from '../shared/errors/said-already';
import { type ReadFailure, refusalKey } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import type { LegalLanguage } from '../shared/legal/legal-api';
import type { LegalPage } from '../shared/legal/legal-pages';
import { StepUp } from '../shared/step-up/step-up';
import { stepUpAsked } from '../shared/step-up/step-up-api';
import { LegalIdentityRefused, LegalTextRefused, PlatformLegalApi } from './platform-legal-api';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { LegalIdentity, LegalStatusRow, LegalVersionRow } from './platform-legal-types';
import { sessionSignal } from '../shared/session/session-data';

/**
 * The operator's legal pages (docs/SPEC.md § 8 row 148): where each page stands in each language, and the history of
 * the one open. Writing publishes a new version at once; validating marks the latest one checked.
 */
@Injectable({ providedIn: 'root' })
export class PlatformLegalFacade {
  private readonly api = inject(PlatformLegalApi);
  private readonly stepUp = inject(StepUp);
  private readonly feedback = inject(Feedback);
  private readonly overviewSignal = sessionSignal<readonly LegalStatusRow[]>([]);
  private readonly versionsSignal = sessionSignal<readonly LegalVersionRow[]>([]);
  /**
   * A failure is one thing here, the API not reached or refusing, which it then names by its code. A proof of who is at
   * the screen the operator declined is their own choice, said nowhere.
   */
  private readonly state = requestState<ReadFailure>((error) =>
    stepUpAsked(error) ? null : failureOf(error),
  );
  private readonly identitySignal = sessionSignal<Readonly<Record<string, string>>>({});
  private readonly identityRefusalsSignal = sessionSignal<readonly FieldRefusal[]>([]);
  private readonly bodyRefusalSignal = sessionSignal<FieldRefusal | null>(null);
  private readonly countrySignal = sessionSignal<string | null>(null);
  private opened: { page: LegalPage; language: LegalLanguage } | null = null;
  private readonly overviews = new LatestRequest();
  private readonly identities = new LatestRequest();
  private readonly countries = new LatestRequest();
  /** The text whose versions are held: another one's, or what the API refused of it, says nothing of this one. */
  private readonly text = new OpenSubject(() => {
    this.versionsSignal.set([]);
    this.forgetBodyRefusal();
  });
  /** The version of each placeholder's row when read, which a save sends back. */
  private identityVersions: Readonly<Record<string, number>> = {};

  readonly overview = this.overviewSignal.asReadonly();
  /** The open page's versions in its language, the latest first. */
  readonly versions = this.versionsSignal.asReadonly();
  readonly busy = this.state.busy;
  /** The publisher's and host's identity, by placeholder, the empty ones included, in the API's order. */
  readonly identity = this.identitySignal.asReadonly();
  /** What the API refused in the last save of the identity, each field by its placeholder; none once one is kept. */
  readonly identityRefusals = this.identityRefusalsSignal.asReadonly();
  /** The platform's own country, which the identity's phones start on; null until read. */
  readonly country = this.countrySignal.asReadonly();
  /** Whether the last read did not reach the API: the pages say so, with « Réessayer ». */
  readonly failed = this.state.readFailed;
  /** Why, when the API answered. */
  readonly failure = this.state.error;
  /**
   * Whether the last save or publication was not confirmed, which reading again would not undo: said in its own
   * words. A proof the operator declined is their own choice and sets neither.
   */
  readonly saveFailed = computed(
    () => this.state.error() !== null && !this.state.readFailed() && this.bodyRefusal() === null,
  );
  /** Why the API refused the last version written, said under the text; null once it is typed again. */
  readonly bodyRefusal = this.bodyRefusalSignal.asReadonly();

  async load(): Promise<void> {
    await this.state.read(() => {
      const latest = this.identities.next();
      return this.overviews.take(
        () => Promise.all([this.api.overview(), this.api.identity()]),
        ([overview, identity]) => {
          this.overviewSignal.set(overview);
          if (latest()) this.holdIdentity(identity);
        },
      );
    });
  }

  /**
   * The platform's country again, which another operator may have moved: the identity being typed and the versions it
   * was read at stay as they are, so a save still finds out what another operator saved since.
   */
  async rereadCountry(): Promise<void> {
    await this.state.read(() =>
      this.countries.take(
        () => this.api.identity(),
        (identity) => this.countrySignal.set(identity.country),
      ),
    );
  }

  /**
   * The pages' overview again, and the open page's versions, which another operator may have written or validated: the
   * text being typed is the page's own and stays.
   */
  async rereadTexts(): Promise<void> {
    const opened = this.opened;
    await this.state.read(async () => {
      if (opened === null) await this.rereadOverview();
      else await this.refresh(opened.page, opened.language);
    });
  }

  /**
   * Saves every placeholder changed, together or not at all. `saved_since`: another operator saved one of them since it
   * was read, nothing was kept, and the identity is read again so the form shows what is saved. `refused`: the API
   * refused a field, nothing was kept, and `identityRefusals` says which and why.
   */
  async saveIdentity(
    changes: Readonly<Record<string, string>>,
  ): Promise<'saved' | 'saved_since' | 'refused' | 'failed'> {
    const save = async (): Promise<'saved' | 'saved_since'> => {
      const versioned = Object.entries(changes).map(([placeholder, value]) => {
        const version = this.identityVersions[placeholder];
        if (version === undefined) throw new Error(`No version was read for ${placeholder}.`);
        return { placeholder, value, version };
      });
      return this.proven(() => this.api.saveIdentity(versioned));
    };
    const answer = await this.state.writeOrRefuse(
      save,
      (error) => (error instanceof LegalIdentityRefused ? error.refusals : []),
      {
        reread: () =>
          this.identities.take(
            () => this.api.identity(),
            (identity) => this.holdIdentity(identity),
          ),
      },
    );
    // answer-order: one form saves the identity, held while it does, so no later save is on its way.
    this.identityRefusalsSignal.set(answer !== null && 'refused' in answer ? answer.refused : []);
    if (answer === null) return 'failed';
    return 'refused' in answer ? 'refused' : answer.kept;
  }

  async open(page: LegalPage, language: LegalLanguage): Promise<void> {
    this.opened = { page, language };
    await this.state.read(() =>
      this.text.open(
        textKey(page, language),
        () => this.api.versions(page, language),
        (versions) => this.versionsSignal.set(versions),
      ),
    );
  }

  /** @returns whether a new version was published */
  async write(body: string): Promise<boolean> {
    const opened = this.opened;
    if (opened === null) return false;
    this.bodyRefusalSignal.set(null);
    return this.change(
      opened,
      () => this.api.write(opened.page, opened.language, body),
      (error) => {
        if (!this.text.isOpen(textKey(opened.page, opened.language))) return;
        this.bodyRefusalSignal.set(
          error instanceof LegalTextRefused ? (error.refusals[0] ?? null) : null,
        );
      },
    );
  }

  /**
   * The draft the platform now ships of the open page, to read in the editor; null when it could not be read, which is
   * said here, unless an interceptor said it already or the session moved.
   */
  async shippedDraft(): Promise<string | null> {
    const opened = this.opened;
    if (opened === null) return null;
    try {
      return await this.api.draft(opened.page, opened.language);
    } catch (error) {
      if (!sessionLeft(error) && !saidAlready(error)) {
        // Only the connection is a read to try again; an answer the API gave is named by its code.
        const failure = failureOf(error);
        const { key, params } = refusalKey(
          'platform.legal',
          failure === 'network' ? 'shipped_failed' : failure,
        );
        this.feedback.failure(key, params);
      }
      return null;
    }
  }

  /**
   * The text was typed again, or another one opened: what the API said of the last one no longer says what it holds.
   * The write's error goes with it, or it would be said again as a save not confirmed.
   */
  forgetBodyRefusal(): void {
    if (this.bodyRefusalSignal() === null) return;
    this.bodyRefusalSignal.set(null);
    this.state.clearError();
  }

  /**
   * Validates the version read, by its id. `published_since`: another operator published one while this one was read or
   * the proof was given, so nothing was validated, and the versions are read again.
   */
  async validate(versionId: string): Promise<'validated' | 'published_since' | 'failed'> {
    const opened = this.opened;
    if (opened === null) return 'failed';
    let outcome: 'validated' | 'published_since' = 'validated';
    const answered = await this.change(opened, async () => {
      outcome = await this.api.validate(opened.page, opened.language, versionId);
    });
    return answered ? outcome : 'failed';
  }

  /** A platform write waits for the operator to prove who is at the screen again (docs/SPEC.md § 7, the step-up list). */
  private proven<T>(call: () => Promise<T>): Promise<T> {
    return this.stepUp.retrying(call, stepUpAsked, 'step_up.intro_change');
  }

  private async refresh(page: LegalPage, language: LegalLanguage): Promise<void> {
    await Promise.all([
      this.rereadOverview(),
      this.text.again(
        textKey(page, language),
        () => this.api.versions(page, language),
        (versions) => this.versionsSignal.set(versions),
      ),
    ]);
  }

  private rereadOverview(): Promise<boolean> {
    return this.overviews.take(
      () => this.api.overview(),
      (overview) => this.overviewSignal.set(overview),
    );
  }

  private holdIdentity(identity: LegalIdentity): void {
    this.identitySignal.set(identity.values);
    this.countrySignal.set(identity.country);
    this.identityVersions = identity.versions;
  }

  /** A write on the open page's text, whose overview and versions are then read again. */
  private async change(
    opened: { page: LegalPage; language: LegalLanguage },
    call: () => Promise<unknown>,
    failed?: (error: unknown) => void,
  ): Promise<boolean> {
    return this.state.write(() => this.proven(call), {
      failed,
      reread: () => this.refresh(opened.page, opened.language),
    });
  }
}

/** One page in one language: what a text's versions, and what was refused of it, belong to. */
function textKey(page: LegalPage, language: LegalLanguage): string {
  return `${page} ${language}`;
}
