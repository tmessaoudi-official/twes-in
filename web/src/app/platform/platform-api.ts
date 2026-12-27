// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import type {
  CompanyCompanyReadValidationCreate as CompanyCompanyRead,
  CompanyCompanyWriteValidationCreate as CompanyCompanyWrite,
  FailedMessages,
  ModuleDemandModuleDemandRead,
  PlatformAccountPlatformAccountRead,
  PlatformCompanyPlatformCompanyRead,
  PlatformSubscriptionPlatformSubscriptionRead,
  PlatformSubscriptionPlatformSubscriptionWriteRecordReviseValidationRecordRevise as PlatformSubscriptionPlatformSubscriptionWrite,
  PlatformOwnerInvitationPlatformOwnerInvitationReadValidationInvite as PlatformOwnerInvitationPlatformOwnerInvitationRead,
  PlatformOwnerInvitationPlatformOwnerInvitationWriteValidationInvite as PlatformOwnerInvitationPlatformOwnerInvitationWrite,
  SettingChangesSettingChangesWriteRecordReviseValidationSettingChangesWriteRecordRevise as PlatformSettingChangesBody,
  SettingSettingRead,
} from '../api/types.gen';
import type { ListPage } from '../shared/list/list-types';
import { stepUpAsked } from '../shared/step-up/step-up-api';
import { isRecordChanged } from '../shared/errors/record-changed';
import type { VersionedSettingChange } from '../shared/settings/settings-types';
import { toApiChange } from '../shared/settings/settings-api';
import type {
  AccountAction,
  PlatformAccountSearch,
  PlatformCompanySearch,
  FailedMessagesRead,
  ModuleDemandRow,
  PlatformSubscriptionRow,
  SubscriptionTerms,
  NewCompany,
  PlatformAccountRow,
  PlatformSupportRule,
  PlatformCompanyRow,
  PlatformCountry,
  PlatformError,
  PlatformNumber,
  PlatformSettings,
  PlatformSwitch,
  SupportChannel,
} from './platform-types';
import {
  PLATFORM_COUNTRY,
  PLATFORM_PHONES,
  PLATFORM_UNPAID,
  type PlatformPhones,
  type PlatformUnpaid,
} from './platform-types';
import { refusedFor } from '../shared/errors/said-already';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { TextsParts } from '../shared/i18n/texts-part';
import { typedText } from '../shared/form/typed-text';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

export class PlatformRefused extends Error {
  /** The fields a 422 named, each with its reason and params: a save refused says each on its own field. */
  constructor(
    readonly code: PlatformError | UnknownRefusal,
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

/** The HTTP edge of the platform feature: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class PlatformApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  /** One page of the companies the search finds, as Hydra carries it: the rows and the total. */
  companies(search: PlatformCompanySearch): Promise<ListPage<PlatformCompanyRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<HydraPage<PlatformCompanyPlatformCompanyRead>>('/api/platform/companies', {
          headers: { Accept: 'application/ld+json' },
          params: companyParams(search),
        }),
      );
      return { rows: page.member.map(toRow), total: totalOf(page) };
    });
  }

  /** One company as the list says it, whatever page holds it; null when it is gone. */
  async company(companyId: string): Promise<PlatformCompanyRow | null> {
    try {
      return toRow(
        await firstValueFrom(
          this.http.get<PlatformCompanyPlatformCompanyRead>(
            `/api/platform/companies/${encodeURIComponent(companyId)}`,
          ),
        ),
      );
    } catch (error) {
      if (error instanceof HttpErrorResponse && error.status === 404) return null;
      throw refusedFor(error, new PlatformRefused(codeOf(error, 'refused')));
    }
  }

  /** Opens a company, which waits for its first owner; answers its identifier. A name already taken is refused. */
  createCompany(company: NewCompany): Promise<string> {
    const body: CompanyCompanyWrite = { ...company };
    return this.guard(
      async () =>
        (await firstValueFrom(this.http.post<CompanyCompanyRead>('/api/companies', body))).id ?? '',
      'name_taken',
    );
  }

  /** Mails an owner's invitation for that company; an address that already belongs to it is refused. */
  inviteOwner(companyId: string, email: string): Promise<void> {
    const body: PlatformOwnerInvitationPlatformOwnerInvitationWrite = { email };
    return this.guard(async () => {
      await firstValueFrom(
        this.http.post<PlatformOwnerInvitationPlatformOwnerInvitationRead>(
          `/api/platform/companies/${encodeURIComponent(companyId)}/owners`,
          body,
        ),
      );
    }, 'already_member');
  }

  /** Takes back an owner invitation nobody used: its link then answers that it no longer exists. */
  withdrawOwnerInvitation(companyId: string, invitationId: string): Promise<void> {
    return this.guard(async () => {
      await firstValueFrom(
        this.http.delete(
          `/api/platform/companies/${encodeURIComponent(companyId)}/owner-invitations/${encodeURIComponent(invitationId)}`,
        ),
      );
    });
  }

  approve(companyId: string): Promise<PlatformCompanyRow> {
    return this.decide(companyId, 'approve');
  }

  /** Refuses a waiting company or suspends an open one; the reason, when given, is what the owners' mail says. */
  reject(companyId: string, reason: string | null): Promise<PlatformCompanyRow> {
    return this.decide(companyId, 'reject', reason === null ? {} : { reason });
  }

  /**
   * The platform's own settings as its overview shows them, read once: whether anyone may sign up (closed unless set)
   * and whether a new company waits (it does unless set), how companies reach the operators (each channel empty where
   * it is not set), every whole-number setting but the demo's count as a delay in the order the API declares them,
   * the demo (open unless switched off, and its count), and the version of each key's row, which a save sends back.
   */
  settings(): Promise<PlatformSettings> {
    return this.guard(async () => {
      const rows = await firstValueFrom(
        this.http.get<SettingSettingRead[]>('/api/platform/settings'),
      );
      const valueOf = (key: string) => rows.find((row) => row.key === key)?.value;
      const channel = (name: SupportChannel) => {
        const value = valueOf(`support.${name}`);
        return typeof value === 'string' ? value : '';
      };
      // What the API holds each channel to, so its field refuses a wrong value as it is typed, in the API's words.
      const ruleOf = (name: SupportChannel): PlatformSupportRule => {
        const row = rows.find((each) => each.key === `support.${name}`);
        return {
          pattern: row?.pattern ?? null,
          patternReason: row?.patternReason ?? null,
          maxLength: row?.maxLength ?? null,
        };
      };
      return {
        signup: {
          enabled: valueOf('signup.enabled') === true,
          approvalRequired: valueOf('signup.approval_required') !== false,
          resuspendUpdatesReason: valueOf('approval.resuspend_updates_reason') === true,
          deletionWithdrawnWhenSoleOwner:
            valueOf('account.deletion_withdrawn_when_sole_owner') === true,
        },
        showComing: valueOf('presentation.show-coming') === true,
        support: {
          phone: channel('phone'),
          whatsapp: channel('whatsapp'),
          email: channel('email'),
          status_url: channel('status_url'),
        },
        supportRules: {
          phone: ruleOf('phone'),
          whatsapp: ruleOf('whatsapp'),
          email: ruleOf('email'),
          status_url: ruleOf('status_url'),
        },
        delays: rows
          .filter((row) => row.type === 'int' && row.key !== undefined && !OWN_CARDS.has(row.key))
          .map(toNumber),
        demo: {
          enabled: valueOf('demo.enabled') !== false,
          most: ((row) => (row === undefined ? null : toNumber(row)))(
            rows.find((row) => row.key === DEMO_MOST),
          ),
        },
        passkeys: rows.some((row) => row.key === PASSKEY_SIGN_IN)
          ? { signInAlone: valueOf(PASSKEY_SIGN_IN) !== false }
          : null,
        imports: {
          rows: ((row) => (row === undefined ? null : toNumber(row)))(
            rows.find((row) => row.key === IMPORT_ROWS),
          ),
        },
        country: platformCountry(rows),
        phones: platformPhones(rows),
        unpaid: platformUnpaid(rows),
        versions: platformVersions(rows),
        overrides: rows.flatMap((row) =>
          row.key === undefined || row.source !== 'platform'
            ? []
            : [{ key: row.key, labelKey: row.labelKey ?? row.key, value: row.value }],
        ),
        values: Object.fromEntries(
          rows.flatMap((row) => (row.key === undefined ? [] : [[row.key, row.value]])),
        ),
      };
    });
  }

  /** One switch, the last word being the operator's: it sends no version. */
  setSwitch(key: PlatformSwitch, value: boolean): Promise<void> {
    return this.guard(async () => {
      await firstValueFrom(
        this.http.put<SettingSettingRead>(`/api/platform/settings/${key}`, { value }),
      );
    });
  }

  /**
   * Every key a form changed, stored together or not at all, each with the version its row held when read; one saved
   * since refuses the whole save as `record_changed`.
   */
  async saveSettings(changes: readonly VersionedSettingChange[]): Promise<void> {
    try {
      await this.guard(async () => {
        const body: PlatformSettingChangesBody = { changes: changes.map(toApiChange) };
        await firstValueFrom(this.http.put<null>('/api/platform/settings', body));
      });
    } catch (error) {
      // A setting refused by its shape is said in the settings' refusal texts, which the platform's own do not carry.
      if (error instanceof PlatformRefused && error.refusals.length > 0)
        await this.openRefusalTexts();
      throw error;
    }
  }

  /** Gives one setting back to its declared default; the platform keeps no value of its own for it. */
  async resetSetting(key: string, version: number): Promise<void> {
    try {
      await this.guard(async () => {
        await firstValueFrom(
          this.http.delete<null>(`/api/platform/settings/${encodeURIComponent(key)}`, {
            params: { version },
          }),
        );
      });
    } catch (error) {
      // Refused by the setting's own rule (a passkey someone's only factor), said in the settings' refusal texts.
      if (error instanceof PlatformRefused && error.refusals.length > 0)
        await this.openRefusalTexts();
      throw error;
    }
  }

  /** Texts that could not be fetched leave the field saying « Valeur refusée. », and the next refusal asks again. */
  private async openRefusalTexts(): Promise<void> {
    let words: readonly string[];
    try {
      const [{ SETTING_REFUSAL_TEXTS }, { FORM_REFUSAL_TEXTS }] = await Promise.all([
        import('../shared/settings/setting-refusals'),
        import('../shared/form/form-refusal-texts'),
      ]);
      words = [SETTING_REFUSAL_TEXTS, FORM_REFUSAL_TEXTS];
    } catch {
      // failure-kept: the code holding the words could not be fetched: the refusal is said all the same, a field with no words saying « Valeur refusée. ».
      return;
    }
    // A phone's refusals are the phone field's own, whose words live with the form refusals.
    const parts = this.injector.get(TextsParts);
    await Promise.all(
      words.map((part) =>
        parts.open(part).catch(() => {
          // failure-kept: a read of words: unread, a refusal says « Valeur refusée. », as every form does for one it has no words for.
        }),
      ),
    );
  }

  private decide(
    companyId: string,
    decision: 'approve' | 'reject',
    body: { reason?: string } = {},
  ): Promise<PlatformCompanyRow> {
    return this.guard(async () =>
      toRow(
        await firstValueFrom(
          this.http.post<PlatformCompanyPlatformCompanyRead>(
            `/api/platform/companies/${encodeURIComponent(companyId)}/${decision}`,
            body,
          ),
        ),
      ),
    );
  }

  /** One page of the accounts the search finds, each with the companies it belongs to. */
  accounts(search: PlatformAccountSearch): Promise<ListPage<PlatformAccountRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<HydraPage<PlatformAccountPlatformAccountRead>>('/api/platform/accounts', {
          headers: { Accept: 'application/ld+json' },
          params: accountParams(search),
        }),
      );
      return { rows: page.member.map(toAccount), total: totalOf(page) };
    });
  }

  actOnAccount(userId: string, action: AccountAction): Promise<PlatformAccountRow> {
    return this.guard(
      async () =>
        toAccount(
          await firstValueFrom(
            this.http.post<PlatformAccountPlatformAccountRead>(
              `/api/platform/accounts/${encodeURIComponent(userId)}/${action}`,
              {},
            ),
          ),
        ),
      // Only an owner's lock is the platform's: an account that owns no company any more is refused.
      action === 'unlock' ? 'not_an_owner' : 'own_account',
    );
  }

  /** A company's subscription, or null where licensing does not manage it: the API answers that with a 404. */
  async subscription(companyId: string): Promise<PlatformSubscriptionRow | null> {
    try {
      return toSubscription(
        await firstValueFrom(
          this.http.get<PlatformSubscriptionPlatformSubscriptionRead>(subscriptionPath(companyId)),
        ),
      );
    } catch (error) {
      if (error instanceof HttpErrorResponse && error.status === 404) return null;
      throw refusedFor(error, new PlatformRefused(codeOf(error, 'refused')));
    }
  }

  /**
   * Sets the terms, starting to manage the company or revising what it holds, on the version they were read at: 0 when
   * the company had no subscription. One set, stopped or carried forward since refuses them as `record_changed`.
   */
  setSubscription(
    companyId: string,
    terms: SubscriptionTerms,
    version: number,
  ): Promise<PlatformSubscriptionRow> {
    const body: PlatformSubscriptionPlatformSubscriptionWrite = { ...terms, version };
    return this.guard(
      async () =>
        toSubscription(
          await firstValueFrom(
            this.http.put<PlatformSubscriptionPlatformSubscriptionRead>(
              subscriptionPath(companyId),
              body,
            ),
          ),
        ),
      'refused',
    );
  }

  /**
   * Stops managing the company: its terms are erased, which nothing keeps afterwards (the audit log names them only),
   * and it gets full access again. It names the version read, so terms set or stopped since refuse as `record_changed`.
   */
  stopSubscription(companyId: string, version: number): Promise<void> {
    return this.guard(async () => {
      await firstValueFrom(
        this.http.delete(subscriptionPath(companyId), { params: { version: String(version) } }),
      );
    }, 'refused');
  }

  /** How many companies wait for each planned module, the most asked for first. */
  moduleDemand(): Promise<ModuleDemandRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<ModuleDemandModuleDemandRead[]>('/api/platform/module-demand'),
        )
      ).map((read) => ({
        key: read.key,
        labelKey: read.labelKey,
        planned: read.planned,
        companies: read.companies,
      })),
    );
  }

  /** How many messages the worker gave up on, by kind, the most first. */
  failedMessages(): Promise<FailedMessagesRead> {
    return this.guard(async () => {
      const read = await firstValueFrom(
        this.http.get<FailedMessages>('/api/platform/failed-messages'),
      );
      return {
        total: read.total,
        kinds: read.kinds.map(({ kind, count }) => ({ kind, count })),
      };
    });
  }

  /** A 409 means something different on each endpoint, so each names its own. */
  private async guard<T>(
    call: () => Promise<T>,
    conflict: PlatformError = 'own_account',
  ): Promise<T> {
    try {
      return await call();
    } catch (error) {
      // Its words opened before the form says them: a reason only one form meets is in the refusals' own part.
      const refusals = await formRefusalsIn(this.injector, error);
      // A refusal that names its fields is said on them; the page line then only asks to correct what is marked. A
      // conflict's reason is the state of what was acted on, which no field shows: the page's line says it.
      const code =
        refusals.length === 0
          ? codeOf(error, conflict)
          : error instanceof HttpErrorResponse && error.status === 409
            ? 'conflict'
            : 'invalid';
      throw refusedFor(error, new PlatformRefused(code, refusals));
    }
  }
}

/** A collection as Hydra answers it. */
interface HydraPage<T> {
  readonly member: readonly T[];
  readonly totalItems?: number;
}

function totalOf(page: HydraPage<unknown>): number {
  if (page.totalItems === undefined) throw new Error('A page came without its total.');
  return page.totalItems;
}

function pagingParams(page: number, itemsPerPage: number, q: string): HttpParams {
  let params = new HttpParams().set('page', page).set('itemsPerPage', itemsPerPage);
  if (typedText(q) !== '') params = params.set('q', typedText(q));
  return params;
}

function companyParams(search: PlatformCompanySearch): HttpParams {
  let params = pagingParams(search.page, search.itemsPerPage, search.q);
  for (const status of search.statuses) params = params.append('status[]', status);
  for (const code of search.countryCodes) params = params.append('countryCode[]', code);
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

function accountParams(search: PlatformAccountSearch): HttpParams {
  let params = pagingParams(search.page, search.itemsPerPage, search.q);
  if (search.active !== null) params = params.set('active', search.active);
  if (search.platformOperator !== null)
    params = params.set('platformOperator', search.platformOperator);
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

/** How many demo sandboxes may exist at once: a whole-number setting with a card of its own, not a delay. */
const DEMO_MOST = 'demo.sandboxes_max';
/** How many rows one imported file may hold: a card of its own too. */
const IMPORT_ROWS = 'import.max_rows';
const OWN_CARDS: ReadonlySet<string> = new Set([DEMO_MOST, IMPORT_ROWS]);
/** Whether a passkey alone signs in. */
const PASSKEY_SIGN_IN = 'identity.passkey_sign_in';
/** The platform's country and the countries it may be set to, or null where the API declares no such setting. */
function platformCountry(rows: readonly SettingSettingRead[]): PlatformCountry | null {
  const row = rows.find((each) => each.key === PLATFORM_COUNTRY);
  if (row === undefined || typeof row.value !== 'string') return null;
  return { key: PLATFORM_COUNTRY, value: row.value, choices: row.choices ?? [] };
}

/**
 * The platform's policy for a phone outside the ranges its country hands out, its default while none is set; null
 * where the API declares no such setting.
 */
function platformPhones(rows: readonly SettingSettingRead[]): PlatformPhones | null {
  const row = rows.find((each) => each.key === PLATFORM_PHONES);
  const value = row?.value ?? row?.default;
  return value === 'refuse' || value === 'keep' ? { key: PLATFORM_PHONES, value } : null;
}

/** What a company keeps once unpaid, its default while none is set; null where the API declares no such setting. */
function platformUnpaid(rows: readonly SettingSettingRead[]): PlatformUnpaid | null {
  const row = rows.find((each) => each.key === PLATFORM_UNPAID);
  const value = row?.value ?? row?.default;
  return value === 'read_only' || value === 'locked' ? { key: PLATFORM_UNPAID, value } : null;
}

function toNumber(row: SettingSettingRead): PlatformNumber {
  return {
    key: row.key ?? '',
    labelKey: row.labelKey ?? '',
    value: Number(row.value ?? row.default),
    min: row.min === null || row.min === undefined ? null : Number(row.min),
    max: row.max === null || row.max === undefined ? null : Number(row.max),
  };
}

const subscriptionPath = (companyId: string): string =>
  `/api/platform/companies/${encodeURIComponent(companyId)}/subscription`;

function toRow(read: PlatformCompanyPlatformCompanyRead): PlatformCompanyRow {
  return {
    id: read.id ?? '',
    name: read.name ?? '',
    countryCode: read.countryCode ?? '',
    status: read.status ?? 'pending',
    createdAt: read.createdAt ?? '',
    owners: read.owners ?? [],
    ownerInvitations: (read.ownerInvitations ?? []).map((invitation) => ({
      id: invitation.id,
      email: invitation.email,
      expiresAt: invitation.expiresAt,
      expired: invitation.expired,
      mailFailed: invitation.mailFailed,
    })),
    opened: read.opened ?? true,
    subscription:
      read.subscription === null || read.subscription === undefined
        ? null
        : {
            stage: read.subscription.stage,
            access: read.subscription.access,
            coveredUntil: read.subscription.coveredUntil,
            daysLeft: read.subscription.daysLeft ?? null,
          },
  };
}

function toSubscription(
  read: PlatformSubscriptionPlatformSubscriptionRead,
): PlatformSubscriptionRow {
  return {
    companyId: read.companyId ?? '',
    periodCount: read.periodCount,
    periodUnit: read.periodUnit,
    trialEndsOn: read.trialEndsOn ?? null,
    paidThrough: read.paidThrough ?? null,
    price: read.price ?? null,
    currency: read.currency ?? null,
    graceDays: read.graceDays ?? null,
    unpaidMode: read.unpaidMode ?? null,
    holdDays: read.holdDays ?? null,
    stage: read.stage,
    access: read.access,
    coveredUntil: read.coveredUntil,
    graceEndsAt: read.graceEndsAt,
    daysLeft: read.daysLeft ?? null,
    updatedAt: read.updatedAt,
    version: read.version ?? 0,
  };
}

function toAccount(read: PlatformAccountPlatformAccountRead): PlatformAccountRow {
  return {
    id: read.id ?? '',
    email: read.email ?? '',
    displayName: read.displayName ?? '',
    active: read.active ?? false,
    platformOperator: read.platformOperator ?? false,
    createdAt: read.createdAt ?? '',
    companies: (read.companies ?? []).map((company) => ({
      id: company.id ?? '',
      name: company.name ?? '',
      role: company.role ?? '',
    })),
    passwordLockedUntil: read.passwordLockedUntil ?? null,
  };
}

function codeOf(error: unknown, conflict: PlatformError): PlatformError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  // Every platform write waits for the operator to prove who is at the screen again (docs/SPEC.md § 7).
  if (stepUpAsked(error)) return 'step_up_required';
  if (error.status === 409) {
    return isRecordChanged(error.error) ? 'record_changed' : conflict;
  }
  return error.status === 404 ? 'not_found' : unnamedRefusal(error, 'refused');
}

/** Each platform key's row version, 0 where none is stored: what a save names it by. */
export function platformVersions(rows: readonly SettingSettingRead[]): Record<string, number> {
  return Object.fromEntries(
    rows.flatMap((row) =>
      row.key === undefined ? [] : [[row.key, row.versions?.['platform'] ?? 0]],
    ),
  );
}
