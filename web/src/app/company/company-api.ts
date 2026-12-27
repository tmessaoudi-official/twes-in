// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { firstValueFrom } from 'rxjs';
import type {
  CompanyProfileCompanyProfileRead,
  UploadCompanyLogoResponse,
  RemoveCompanyLogoResponses,
  RestoreCompanyLogoResponse,
  CompanyProfileCompanyProfileWriteRecordReviseValidationCompanyProfileWriteRecordRevise as CompanyProfileReviseBody,
  EstablishmentEstablishmentRead,
  EstablishmentEstablishmentWriteRecordReviseValidationEstablishmentWriteRecordRevise as EstablishmentRevise,
  EstablishmentEstablishmentWriteValidationEstablishmentWrite as EstablishmentEstablishmentWrite,
  MemberMemberRead,
  NumberingSeriesNumberingSeriesRead,
  NumberingSeriesNumberingSeriesWriteRecordReviseValidationNumberingSeriesWriteRecordRevise as NumberingSeriesRevise,
  WorkingCompanyWorkingCompanyRead,
} from '../api/types.gen';
import {
  KEPT_CONTACTS,
  RESET_PERIODS,
  type CompanyError,
  type CompanyOption,
  type CompanyProfile,
  type CompanyProfileChanges,
  type EstablishmentInput,
  type EstablishmentRow,
  type KeptContact,
  type MemberRole,
  type MemberRow,
  type NumberingChanges,
  type RemovedLogo,
  type NumberingSeriesRow,
  type ResetPeriod,
} from './company-types';
import { type FieldRefusal, refusalsIn } from '../shared/form/field-refusals';
import { stepUpAsked } from '../shared/step-up/step-up-api';
import { isRecordChanged } from '../shared/errors/record-changed';
import { refusedFor } from '../shared/errors/said-already';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the UI translates. */
export class CompanyRefused extends Error {
  constructor(
    readonly code: CompanyError | UnknownRefusal,
    /** Each field a revision was refused on, when the API named them. */
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

/** The HTTP edge of the company feature: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class CompanyApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  /** Every company the session's user belongs to. */
  async companies(): Promise<CompanyOption[]> {
    return this.guard(async () => {
      const rows = await firstValueFrom(
        this.http.get<WorkingCompanyWorkingCompanyRead[]>('/api/me/companies'),
      );
      return rows.map(toOption);
    });
  }

  /** « Entreprise à l’ouverture »: the company every sign-in opens, or null for the one last worked in. */
  async pinAtSignIn(companyId: string | null): Promise<void> {
    await this.guard(async () => {
      await firstValueFrom(this.http.put('/api/me/company-at-sign-in', { companyId }));
    });
  }

  /** Moves the session to another company; the API refuses one the user is not a member of. */
  async switchTo(companyId: string): Promise<CompanyOption> {
    return this.guard(async () =>
      toOption(
        await firstValueFrom(
          this.http.post<WorkingCompanyWorkingCompanyRead>('/api/me/company', { companyId }),
        ),
      ),
    );
  }

  /** The session works in no company any more, as an operator done reading one for support. */
  async leave(): Promise<void> {
    await this.guard(async () => {
      await firstValueFrom(this.http.delete('/api/me/company'));
    });
  }

  async members(companyId: string): Promise<MemberRow[]> {
    return this.guard(async () => {
      const rows = await firstValueFrom(
        this.http.get<MemberMemberRead[]>(
          `/api/companies/${encodeURIComponent(companyId)}/members`,
        ),
      );
      return rows.map(toRow);
    });
  }

  async addMember(companyId: string, email: string, role: MemberRole): Promise<MemberRow> {
    return this.guard(async () =>
      toRow(
        await firstValueFrom(
          this.http.post<MemberMemberRead>(
            `/api/companies/${encodeURIComponent(companyId)}/members`,
            {
              email,
              role,
            },
          ),
        ),
      ),
    );
  }

  /** Another role for someone already a member; answers their row as the list shows it. */
  async changeMemberRole(companyId: string, userId: string, role: MemberRole): Promise<MemberRow> {
    return this.guard(async () =>
      toRow(
        await firstValueFrom(
          this.http.put<MemberMemberRead>(
            `/api/companies/${encodeURIComponent(companyId)}/members/${encodeURIComponent(userId)}/role`,
            { role },
          ),
        ),
      ),
    );
  }

  /** The lock wrong guesses set on a member's password, lifted by the company's owner; answers their row. */
  async unlockMember(companyId: string, userId: string): Promise<MemberRow> {
    return this.guard(async () =>
      toRow(
        await firstValueFrom(
          this.http.post<MemberMemberRead>(
            `/api/companies/${encodeURIComponent(companyId)}/members/${encodeURIComponent(userId)}/unlock`,
            {},
          ),
        ),
      ),
    );
  }

  async removeMember(companyId: string, userId: string): Promise<boolean> {
    return this.guard(async () => {
      await firstValueFrom(
        this.http.delete(
          `/api/companies/${encodeURIComponent(companyId)}/members/${encodeURIComponent(userId)}`,
        ),
      );

      return true;
    });
  }

  /** Takes back an invitation nobody has accepted: its link stops working. */
  async withdrawInvitation(companyId: string, invitationId: string): Promise<boolean> {
    return this.guard(async () => {
      await firstValueFrom(
        this.http.delete(
          `/api/companies/${encodeURIComponent(companyId)}/invitations/${encodeURIComponent(invitationId)}`,
        ),
      );

      return true;
    });
  }

  /** What the company's documents say about it, with what its fiscal preset asks for. */
  async profile(companyId: string): Promise<CompanyProfile> {
    return this.guard(
      async () =>
        toProfile(
          await firstValueFrom(
            this.http.get<CompanyProfileCompanyProfileRead>(
              `/api/companies/${encodeURIComponent(companyId)}/profile`,
            ),
          ),
        ),
      profileCodeOf,
    );
  }

  /** A multipart part named `file`; 422 for a picture the API does not keep. Answers the new logo's version. */
  async uploadLogo(companyId: string, file: File): Promise<string> {
    const body = new FormData();
    body.append('file', file, file.name);
    return this.guard(
      async () =>
        (
          await firstValueFrom(
            this.http.post<UploadCompanyLogoResponse>(companyLogoPath(companyId), body),
          )
        ).logoVersion,
      logoCodeOf,
    );
  }

  /**
   * The company has no logo afterwards: answers the one taken off, which waits in « Récemment supprimés » for
   * « Annuler », or null when it had none.
   */
  async removeLogo(companyId: string): Promise<RemovedLogo | null> {
    return this.guard(async () => {
      const removed = await firstValueFrom(
        this.http.delete<RemoveCompanyLogoResponses[200] | null>(companyLogoPath(companyId)),
      );
      return removed ?? null;
    }, logoCodeOf);
  }

  /** Makes a logo taken off the logo again, the one in place then waiting in its turn; answers its version. */
  async restoreLogo(companyId: string, logoId: string): Promise<string> {
    return this.guard(
      async () =>
        (
          await firstValueFrom(
            this.http.post<RestoreCompanyLogoResponse>(
              // restore-refusals: a logo is one picture, so nothing fills it; a logo no longer kept answers 404, the profile's not_found.
              `${companyLogoPath(companyId)}/${encodeURIComponent(logoId)}/restore`,
              null,
            ),
          )
        ).logoVersion,
      logoCodeOf,
    );
  }

  /** Answers the profile as the API kept it, normalised; 422 when the preset refuses a value. */
  async reviseProfile(
    companyId: string,
    changes: CompanyProfileChanges,
    version: number | null,
  ): Promise<CompanyProfile> {
    const body: CompanyProfileReviseBody = {
      ...changes,
      identifiers: { ...changes.identifiers },
      version,
    };
    try {
      return toProfile(
        await firstValueFrom(
          this.http.put<CompanyProfileCompanyProfileRead>(
            `/api/companies/${encodeURIComponent(companyId)}/profile`,
            body,
          ),
        ),
      );
    } catch (error) {
      throw refusedFor(error, new CompanyRefused(profileCodeOf(error), refusalsOf(error)));
    }
  }

  /** The company's establishments, the default first, each carrying the shape of a code. */
  async establishments(companyId: string): Promise<EstablishmentRow[]> {
    return this.guard(
      async () =>
        (
          await firstValueFrom(
            this.http.get<EstablishmentEstablishmentRead[]>(
              companyPath(companyId, 'establishments'),
            ),
          )
        ).map(toEstablishment),
      rowCodeOf,
    );
  }

  /** A new establishment numbers its documents the way the default one does; 409 when its code is taken. */
  async createEstablishment(
    companyId: string,
    input: EstablishmentInput,
  ): Promise<EstablishmentRow> {
    const body: EstablishmentEstablishmentWrite = { ...input };
    return this.guard(
      async () =>
        toEstablishment(
          await firstValueFrom(
            this.http.post<EstablishmentEstablishmentRead>(
              companyPath(companyId, 'establishments'),
              body,
            ),
          ),
        ),
      rowCodeOf,
    );
  }

  /** `version` is the one the form was opened at: a later one saved elsewhere answers `record_changed`. */
  async reviseEstablishment(
    companyId: string,
    id: string,
    input: EstablishmentInput,
    version: number | null,
  ): Promise<EstablishmentRow> {
    const body: EstablishmentRevise = { ...input, version };
    return this.guard(
      async () =>
        toEstablishment(
          await firstValueFrom(
            this.http.put<EstablishmentEstablishmentRead>(
              `${companyPath(companyId, 'establishments')}/${encodeURIComponent(id)}`,
              body,
            ),
          ),
        ),
      rowCodeOf,
    );
  }

  async numberingSeries(companyId: string): Promise<NumberingSeriesRow[]> {
    return this.guard(
      async () =>
        (
          await firstValueFrom(
            this.http.get<NumberingSeriesNumberingSeriesRead[]>(
              companyPath(companyId, 'numbering-series'),
            ),
          )
        ).map(toSeries),
      rowCodeOf,
    );
  }

  /**
   * `version` is the one the form was opened at: a number given since moves the series on, and the API answers
   * `record_changed` rather than write the form's next number back.
   */
  async reviseNumberingSeries(
    companyId: string,
    id: string,
    changes: NumberingChanges,
    version: number | null,
  ): Promise<NumberingSeriesRow> {
    const body: NumberingSeriesRevise = { ...changes, version };
    return this.guard(
      async () =>
        toSeries(
          await firstValueFrom(
            this.http.put<NumberingSeriesNumberingSeriesRead>(
              `${companyPath(companyId, 'numbering-series')}/${encodeURIComponent(id)}`,
              body,
            ),
          ),
        ),
      rowCodeOf,
    );
  }

  private async guard<T>(
    call: () => Promise<T>,
    refusal: (error: unknown) => CompanyError | UnknownRefusal = codeOf,
  ): Promise<T> {
    try {
      return await call();
    } catch (error) {
      throw refusedFor(
        error,
        new CompanyRefused(refusal(error), await formRefusalsIn(this.injector, error)),
      );
    }
  }
}

/** The contact fields the API says « À vérifier », those the screens know, in the order they show them. */
function keptContacts(raw: readonly string[] | undefined): KeptContact[] {
  return KEPT_CONTACTS.filter((field) => (raw ?? []).includes(field));
}

function toProfile(raw: CompanyProfileCompanyProfileRead): CompanyProfile {
  return {
    name: raw.name ?? '',
    countryCode: raw.countryCode ?? '',
    writable: raw.writable ?? false,
    logoVersion: raw.logoVersion ?? null,
    version: raw.version ?? 0,
    legalName: raw.legalName ?? null,
    legalForm: raw.legalForm ?? null,
    identifiers: raw.identifiers ?? {},
    addressLine1: raw.addressLine1 ?? null,
    addressLine2: raw.addressLine2 ?? null,
    postalCode: raw.postalCode ?? null,
    city: raw.city ?? null,
    email: raw.email ?? null,
    phone: raw.phone ?? null,
    website: raw.website ?? null,
    iban: raw.iban ?? null,
    bic: raw.bic ?? null,
    vatRegime: raw.vatRegime ?? 'standard',
    vatOnDebits: raw.vatOnDebits ?? false,
    offersVatOnDebits: raw.offersVatOnDebits ?? false,
    stampOnDeclaration: raw.stampOnDeclaration ?? false,
    stampAuthorization: raw.stampAuthorization ?? null,
    offersStampOnDeclaration: raw.offersStampOnDeclaration ?? false,
    contactsToCheck: keptContacts(raw.contactsToCheck),
    invoiceFooterText: raw.invoiceFooterText ?? null,
    latePenaltyText: raw.latePenaltyText ?? null,
    identifierFields: (raw.identifierFields ?? []).map((field) => ({
      key: field.key,
      label: field.label,
      pattern: field.pattern ?? null,
      required: field.required,
      ...(field.hint ? { hint: field.hint } : {}),
    })),
    vatRegimes: (raw.vatRegimes ?? []).map((regime) => ({
      code: regime.code,
      label: regime.label,
    })),
  };
}

const companyLogoPath = (companyId: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}/logo`;

/** Where the logo is read, by the version the profile names: a changed logo is a new address, so it can be cached. */
export function companyLogoUrl(companyId: string, version: string): string {
  return `${companyLogoPath(companyId)}?v=${encodeURIComponent(version)}`;
}

/** A picture the API does not keep (422, or 413 from the proxy) is said as such; the rest as everywhere. */
function logoCodeOf(error: unknown): CompanyError | UnknownRefusal {
  if (error instanceof HttpErrorResponse && (error.status === 422 || error.status === 413)) {
    return 'logo_refused';
  }
  return profileCodeOf(error);
}

/** A profile the API refuses is a value its preset does not accept; nothing to do with members. */
function profileCodeOf(error: unknown): CompanyError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  if (stepUpAsked(error)) return 'step_up_required';
  if (error.status === 409 && isRecordChanged(error.error)) return 'record_changed';
  return error.status === 404 ? 'not_found' : unnamedRefusal(error);
}

const companyPath = (companyId: string, collection: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}/${collection}`;

/** A row refused for what it says (422), for a code another row already has (409), or missing (404). */
function rowCodeOf(error: unknown): CompanyError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  if (error.status === 404) {
    return 'not_found';
  }
  if (error.status === 409) {
    if (isRecordChanged(error.error)) return 'record_changed';
    // A code or a format another row holds is refused on its field and said under it, the line asking to correct it.
    return refusalsIn(error.error).length > 0 ? 'invalid' : 'code_taken';
  }
  return unnamedRefusal(error);
}

function toEstablishment(row: EstablishmentEstablishmentRead): EstablishmentRow {
  return {
    id: row.id ?? '',
    code: row.code ?? '',
    name: row.name ?? '',
    addressLine1: row.addressLine1 ?? null,
    addressLine2: row.addressLine2 ?? null,
    postalCode: row.postalCode ?? null,
    city: row.city ?? null,
    phone: row.phone ?? null,
    email: row.email ?? null,
    isDefault: row.isDefault ?? false,
    isActive: row.isActive ?? true,
    codePattern: row.codePattern ?? '',
    codeLocked: row.codeLocked ?? false,
    contactsToCheck: keptContacts(row.contactsToCheck),
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: row.version ?? 0,
  };
}

function toSeries(row: NumberingSeriesNumberingSeriesRead): NumberingSeriesRow {
  const next = (period: ResetPeriod): number =>
    row.nextByResetPeriod?.[period] ?? row.nextNumber ?? 1;
  return {
    id: row.id ?? '',
    establishmentId: row.establishmentId ?? '',
    establishmentCode: row.establishmentCode ?? '',
    documentType: row.documentType ?? '',
    format: row.format ?? '',
    nextNumber: row.nextNumber ?? 1,
    resetPeriod: RESET_PERIODS.find((period) => period === row.resetPeriod) ?? 'yearly',
    isDefault: row.isDefault ?? false,
    numbered: row.numbered ?? false,
    preview: row.preview ?? '',
    nextByResetPeriod: {
      yearly: next('yearly'),
      monthly: next('monthly'),
      never: next('never'),
    },
    version: row.version ?? 0,
  };
}

function toOption(row: WorkingCompanyWorkingCompanyRead): CompanyOption {
  return {
    id: row.companyId ?? '',
    name: row.name ?? '',
    status: row.status ?? '',
    role: row.role ?? '',
    pinned: row.pinned ?? false,
    logoVersion: row.logoVersion ?? null,
    supportAccessUntil: row.supportAccessUntil ?? null,
    supportAccessReason: row.supportAccessReason ?? null,
    access: row.access,
  };
}

function toRow(row: MemberMemberRead): MemberRow {
  return {
    userId: row.userId ?? '',
    email: row.email ?? '',
    displayName: row.displayName ?? '',
    role: row.role ?? '',
    joinedAt: row.joinedAt ?? '',
    status: row.status ?? 'joined',
    invitationId: row.invitationId ?? null,
    expiresAt: row.expiresAt ?? null,
    passwordLockedUntil: row.passwordLockedUntil ?? null,
    mailFailed: row.mailFailed ?? false,
  };
}

function codeOf(error: unknown): CompanyError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  switch (error.status) {
    case 403:
      return stepUpAsked(error) ? 'step_up_required' : 'forbidden';
    case 404:
      return 'not_found';
    case 409:
      // The last owner and oneself are named by their reason; any other conflict here is a member already there.
      return (
        refusalsIn(error.error)
          .map((refusal) => refusal.reason)
          .find(
            (reason): reason is 'last_owner' | 'own_membership' =>
              reason === 'last_owner' || reason === 'own_membership',
          ) ?? 'already_member'
      );
    case 422: {
      // Told apart by the field refused: one word for both sent a person choosing a role to look for an account.
      const fields = refusalsIn(error.error).map((refusal) => refusal.field);
      if (fields.includes('role')) return 'unknown_role';
      return fields.includes('email') ? 'invalid_email' : 'invalid';
    }
    default:
      return unnamedRefusal(error);
  }
}

/** The fields a save was refused on, read from a 422's body only. */
function refusalsOf(error: unknown): readonly FieldRefusal[] {
  return error instanceof HttpErrorResponse && error.status === 422 ? refusalsIn(error.error) : [];
}
