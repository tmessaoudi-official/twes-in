// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { computed, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import type { FormControl } from '@angular/forms';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import type { MemberRow } from './company-types';
import { MembersFacade } from './members-facade';
import { RolesFacade } from './roles-facade';
import type { RoleRow } from './roles-types';
import { MEMBERS_LIST, MembersPage } from './members-page';
import { provideQuietFeedback, type RecordedFeedback } from '../shared/testing/feedback';
import { Feedback } from '../shared/feedback/feedback';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { announceSaved } from '../shared/testing/live';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      roles: { owner: 'propriétaire', admin: 'administrateur', member: 'membre' },
      form: { errors: { required: 'Ce champ est obligatoire.' } },
      members: {
        title: 'Membres',
        invite_title: 'Inviter un membre',
        of: 'Entreprise {{company}}',
        back: 'Retour',
        name: 'Nom',
        email: 'Adresse e-mail',
        email_invalid: 'E-mail invalide',
        role: 'Rôle',
        actions: 'Actions',
        add: 'Ajouter',
        invited_row: 'Invitation en attente',
        invited_until: 'Invitation en attente jusqu’au {{day}}',
        expired_on: 'Invitation expirée le {{day}} sans avoir servi : renvoyez-la',
        unsent: 'Invitation non envoyée : l’e-mail n’a pas pu partir, renvoyez-la',
        replaces: 'Une invitation attend déjà {{email}}.',
        resend: 'Renvoyer l’invitation',
        password_locked_until: 'Mot de passe verrouillé jusqu’au {{moment}}',
        unlock: 'Déverrouiller le mot de passe',
        unlocked: 'Le mot de passe de {{name}} est déverrouillé.',
        change_role: 'Changer le rôle',
        change_role_title: 'Changer le rôle de {{name}}',
        change_role_confirm: 'Changer',
        keep: 'Garder',
        withdraw: 'Retirer l’invitation',
        added: 'Membre ajouté.',
        remove: 'Retirer',
        remove_message: "{{name}} n'aura plus accès à cette entreprise.",
        none: 'Aucun membre.',
        roles_unread: 'Les rôles n’ont pas pu être lus.',
        errors: { last_owner: 'Au moins un propriétaire', network: 'Serveur injoignable.' },
      },
    });
  }
}

const owner: MemberRow = {
  userId: 'u1',
  email: 'owner@example.test',
  displayName: 'Owner',
  role: 'owner',
  joinedAt: '2026-09-09T10:00:00+00:00',
  status: 'joined',
  invitationId: null,
  expiresAt: null,
  passwordLockedUntil: null,
  mailFailed: false,
};

const invited: MemberRow = {
  userId: '',
  email: 'invited@example.test',
  displayName: '',
  role: 'member',
  joinedAt: '',
  status: 'invited',
  invitationId: 'i1',
  expiresAt: '2026-11-02T10:00:00+00:00',
  passwordLockedUntil: null,
  mailFailed: false,
};

describe('MembersPage', () => {
  // Who is signed in: someone else than the owner row, whom the removal cases act on.
  let signedIn = 'u-me';
  // The role the signed-in person holds here, and its own permissions: what the API's role bounds read.
  const actor = signal<{ role: string; permissions: readonly string[] }>({
    role: 'owner',
    permissions: ['*'],
  });
  const rows = signal<readonly MemberRow[]>([]);
  const error = signal<string | null>(null);
  const members = {
    members: rows.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: computed(() => error() !== null),
    load: vi.fn(),
    refresh: vi.fn(async () => undefined),
    add: vi.fn(),
    remove: vi.fn(),
    withdraw: vi.fn(),
    changeRole: vi.fn(async () => true),
    unlock: vi.fn(async () => true),
    clearError: vi.fn(() => error.set(null)),
  };
  const auth = {
    me: () => ({
      user: { id: signedIn },
      company: { id: 'c1', name: 'Acme', role: actor().role },
      permissions: actor().permissions,
    }),
    hasPermission: vi.fn(),
  };
  const role = (
    name: string,
    builtIn: boolean,
    permissions: readonly string[] = [],
    grantable = true,
  ): RoleRow => ({
    id: `r-${name}`,
    name,
    builtIn,
    wildcard: false,
    permissions,
    memberCount: 0,
    version: 1,
    grantable,
  });
  const companyRoles = signal<readonly RoleRow[]>([]);
  const rolesError = signal<string | null>(null);
  const roles = {
    roles: companyRoles.asReadonly(),
    groups: signal([]).asReadonly(),
    busy: signal(false).asReadonly(),
    error: rolesError.asReadonly(),
    readFailed: computed(() => rolesError() !== null),
    detail: signal('').asReadonly(),
    loadRoles: vi.fn(),
    refresh: vi.fn(async () => undefined),
    create: vi.fn(),
    revise: vi.fn(),
    remove: vi.fn(),
    clearError: vi.fn(),
  };
  let fixture: ComponentFixture<MembersPage>;

  const text = (testId: string): string | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`)?.textContent?.trim() ?? null;

  beforeEach(async () => {
    signedIn = 'u-me';
    actor.set({ role: 'owner', permissions: ['*'] });
    rows.set([owner]);
    error.set(null);
    rolesError.set(null);
    members.load.mockReset().mockResolvedValue(undefined);
    members.add.mockReset().mockResolvedValue(owner);
    members.remove.mockReset().mockResolvedValue(true);
    members.withdraw.mockReset().mockResolvedValue(true);
    members.unlock.mockReset().mockResolvedValue(true);
    auth.hasPermission.mockReset().mockReturnValue(true);
    companyRoles.set([
      role('owner', true),
      role('admin', true),
      role('member', true),
      role('barista', false),
    ]);
    roles.loadRoles.mockReset().mockResolvedValue(undefined);

    TestBed.configureTestingModule({
      imports: [MembersPage],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MembersFacade, useValue: members },
        { provide: RolesFacade, useValue: roles },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(MembersPage);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  });

  it('loads the members of the company being worked in', () => {
    expect(members.load).toHaveBeenCalledWith('c1');
  });

  it('reads the members again when an account’s lock changes outside the company, by a guess or the operator', async () => {
    members.load.mockClear();

    await announceSaved('account', 'u7', null, 'account.locked');

    expect(members.load).toHaveBeenCalledExactlyOnceWith('c1');
  });

  it.each(['setting', 'role', 'membership'])(
    'reads the roles again on a %s change, which moves who may give which',
    async (kind) => {
      roles.loadRoles.mockClear();

      await announceSaved(kind, 'x1');

      expect(roles.loadRoles).toHaveBeenCalledExactlyOnceWith('c1');
    },
  );

  it('shows every member it was given', () => {
    expect(text('member-owner@example.test')).toContain('Owner');
    // Translated lowercase to sit inside sentences, a shipped role alone in its column read « propriétaire ».
    expect(text('member-owner@example.test')).toContain('Propriétaire');
  });

  it('offers the roles the company made, beside those the release ships', async () => {
    // Hardcoding owner/admin/member here meant a role the company had just made could be held by nobody.
    const select = fixture.nativeElement.querySelector(
      '[data-testid="member-role"]',
    ) as HTMLElement;
    select.click();
    fixture.detectChanges();
    await fixture.whenStable();

    const offered = [...document.querySelectorAll('[role="option"] [data-option-label]')].map((o) =>
      o.textContent?.trim(),
    );
    // A shipped role is raised standing alone; a company's own name is left as it was typed.
    expect(offered).toEqual(['Propriétaire', 'Administrateur', 'Membre', 'barista']);
  });

  it('names the invitation form, so it does not read as part of the list above it', () => {
    expect(
      fixture.nativeElement.querySelector('[data-testid="member-invite-title"]')?.textContent,
    ).toContain('Inviter un membre');
  });

  it('names a custom role by its own name, having no translation to look up', () => {
    rows.set([{ ...owner, email: 'barista@example.test', role: 'barista' }]);
    fixture.detectChanges();

    expect(text('member-barista@example.test')).toContain('barista');
    expect(text('member-barista@example.test')).not.toContain('Barista');
    expect(text('member-barista@example.test')).not.toContain('roles.');
  });

  // The roles list is read by whoever manages the roles or the team: a reader of the team holds none of it.
  it('names a shipped role in words, and a role of the company’s own as typed, without the roles list', () => {
    companyRoles.set([]);
    rows.set([owner, { ...owner, userId: 'u2', email: 'barista@example.test', role: 'barista' }]);
    fixture.detectChanges();

    expect(text('member-owner@example.test')).toContain('Propriétaire');
    expect(text('member-barista@example.test')).toContain('barista');
  });

  it('says the roles could not be read, and reads the page again on « Réessayer »', () => {
    companyRoles.set([]);
    rolesError.set('network');
    fixture.detectChanges();
    expect(text('members-roles-error')).toBe(
      'Les rôles n’ont pas pu être lus. Serveur injoignable.',
    );
    members.load.mockClear();
    roles.loadRoles.mockClear();

    (
      fixture.nativeElement.querySelector('[data-testid="members-roles-retry"]') as HTMLElement
    ).click();

    expect(roles.loadRoles).toHaveBeenCalledExactlyOnceWith('c1');
    expect(members.load).toHaveBeenCalledExactlyOnceWith('c1');
  });

  it('says one failure once when neither the members nor the roles could be read', () => {
    error.set('network');
    rolesError.set('network');
    fixture.detectChanges();

    expect(text('members-error')).toBe('Serveur injoignable.');
    expect(text('members-roles-error')).toBeNull();
  });

  it('refuses to submit an address that is not one', async () => {
    const component = fixture.componentInstance as unknown as {
      form: { setValue: (v: { email: string; role: string }) => void };
      add: () => Promise<void>;
    };
    component.form.setValue({ email: 'not-an-address', role: 'member' });
    fixture.detectChanges();

    await component.add();

    expect(members.add).not.toHaveBeenCalled();
    expect(document.activeElement?.getAttribute('data-testid')).toBe('member-email');
  });

  // The one e-mail rule the API holds a new member's address to: Angular's own validator takes a domain with no dot.
  it('refuses an address whose domain has no dot, which the API would refuse', async () => {
    const component = fixture.componentInstance as unknown as {
      form: { setValue: (v: { email: string; role: string }) => void };
      add: () => Promise<void>;
    };
    component.form.setValue({ email: 'joiner@example', role: 'member' });

    await component.add();

    expect(members.add).not.toHaveBeenCalled();
  });

  it('offers the address a slip of a key most likely meant, and sends what was typed', async () => {
    const input = fixture.nativeElement.querySelector(
      '[data-testid="member-email"]',
    ) as HTMLInputElement;
    input.value = 'joiner@gmial.com';
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();

    const typo = fixture.nativeElement.querySelector('[data-testid="member-email-typo"]');
    expect(typo?.querySelector('bdi')?.textContent).toBe('joiner@gmail.com');
    await (fixture.componentInstance as unknown as { add: () => Promise<void> }).add();
    expect(members.add).toHaveBeenCalledWith('c1', 'joiner@gmial.com', 'member');
  });

  it('says an address past what any address may be with its count, and sends nothing', async () => {
    const input = fixture.nativeElement.querySelector(
      '[data-testid="member-email"]',
    ) as HTMLInputElement;
    input.value = `${'a'.repeat(250)}@x.tn`;
    input.dispatchEvent(new Event('input'));
    input.dispatchEvent(new Event('blur'));
    fixture.detectChanges();

    const said = fixture.nativeElement.querySelector('[data-testid="member-email-error"]');
    expect(said?.textContent).toContain('255 / 254');
    await (fixture.componentInstance as unknown as { add: () => Promise<void> }).add();
    expect(members.add).not.toHaveBeenCalled();
  });

  it('sends a valid address with the chosen role', async () => {
    const component = fixture.componentInstance as unknown as {
      form: { setValue: (v: { email: string; role: string }) => void };
      add: () => Promise<void>;
    };
    component.form.setValue({ email: 'joiner@example.test', role: 'admin' });

    await component.add();

    expect(members.add).toHaveBeenCalledWith('c1', 'joiner@example.test', 'admin');
  });

  it('keeps the next address typed while the invitation before it is on its way, with its role', async () => {
    const component = fixture.componentInstance as unknown as {
      form: {
        setValue: (v: { email: string; role: string }) => void;
        patchValue: (v: { email: string }) => void;
        getRawValue: () => { email: string; role: string };
      };
      add: () => Promise<void>;
    };
    component.form.setValue({ email: 'joiner@example.test', role: 'admin' });
    members.add.mockImplementationOnce(async () => {
      component.form.patchValue({ email: 'next@example.test' });
      return owner;
    });

    await component.add();

    expect(component.form.getRawValue()).toEqual({ email: 'next@example.test', role: 'admin' });

    // Left as it was sent, it is emptied for the next.
    await component.add();
    expect(component.form.getRawValue()).toEqual({ email: '', role: 'member' });
  });

  it('says an address already a member under the address, once, until it is changed', async () => {
    const component = fixture.componentInstance as unknown as {
      form: {
        setValue: (v: { email: string; role: string }) => void;
        controls: { email: { setValue: (v: string) => void } };
      };
      add: () => Promise<void>;
    };
    members.add.mockImplementationOnce(async () => {
      error.set('already_member');
      return null;
    });
    component.form.setValue({ email: 'joiner@example.test', role: 'admin' });

    await component.add();
    fixture.detectChanges();
    await fixture.whenStable();

    const said = (): Element | null =>
      fixture.nativeElement.querySelector('[data-testid="member-email-error"]');
    expect(said()?.textContent).toContain('members.errors.already_member');
    expect(fixture.nativeElement.querySelector('[data-testid="members-error"]')).toBeNull();
    expect(document.activeElement?.getAttribute('data-testid')).toBe('member-email');

    component.form.controls.email.setValue('other@example.test');
    fixture.detectChanges();
    await fixture.whenStable();
    expect(said()).toBeNull();
    error.set(null);
  });

  it('says an address the API refuses under the address, not on the page’s line', async () => {
    const component = fixture.componentInstance as unknown as {
      form: { setValue: (v: { email: string; role: string }) => void };
      add: () => Promise<void>;
    };
    members.add.mockImplementationOnce(async () => {
      error.set('invalid_email');
      return null;
    });
    component.form.setValue({ email: 'joiner@example.test', role: 'admin' });

    await component.add();
    fixture.detectChanges();
    await fixture.whenStable();

    expect(text('member-email-error')).toBe('E-mail invalide');
    expect(text('members-error')).toBeNull();
    expect(document.activeElement?.getAttribute('data-testid')).toBe('member-email');
    error.set(null);
  });

  // An address pasted with an invisible mark at an end is the address, as the API reads it.
  it('sends an address pasted with invisible marks at its ends without them', async () => {
    const component = fixture.componentInstance as unknown as {
      form: { setValue: (v: { email: string; role: string }) => void; valid: boolean };
      add: () => Promise<void>;
    };
    component.form.setValue({ email: '‏joiner@example.test​', role: 'admin' });
    expect(component.form.valid).toBe(true);

    await component.add();

    expect(members.add).toHaveBeenCalledWith('c1', 'joiner@example.test', 'admin');
  });

  describe('for a person who may give only roles of the company’s own', () => {
    const page = () =>
      fixture.componentInstance as unknown as {
        form: {
          getRawValue: () => { email: string; role: string };
          controls: { email: FormControl<string>; role: FormControl<string> };
        };
        add: () => Promise<void>;
      };
    const settle = async (): Promise<void> => {
      fixture.detectChanges();
      await fixture.whenStable();
      fixture.detectChanges();
    };
    const shipped = [
      role('owner', true, [], false),
      role('admin', true, [], false),
      role('member', true, [], false),
    ];

    it('asks for the role, chosen under its field, rather than send one they may not give', async () => {
      companyRoles.set([...shipped, role('barista', false), role('gérant', false)]);
      await settle();
      expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
      page().form.controls.email.setValue('joiner@example.test');
      await settle();
      await page().add();
      await settle();

      expect(members.add).not.toHaveBeenCalled();
      expect(text('member-role-error')).toBe('Ce champ est obligatoire.');
      expect(document.activeElement?.id).toBe('member-role-input');
      expect(document.activeElement?.getAttribute('aria-invalid')).toBe('true');

      page().form.controls.role.setValue('barista');
      await settle();
      expect(text('member-role-error')).toBeNull();
      await page().add();
      expect(members.add).toHaveBeenCalledWith('c1', 'joiner@example.test', 'barista');
      // The next invitation starts as the first did.
      await settle();
      expect(page().form.getRawValue()).toEqual({ email: '', role: '' });
      expect(text('member-role-error')).toBeNull();
    });

    it('starts on the only role they may give, which holds nothing back when leaving', async () => {
      companyRoles.set([...shipped, role('barista', false)]);
      await settle();
      expect(page().form.getRawValue().role).toBe('barista');
      expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
    });

    it('keeps the role chosen when the roles are read again, and drops one no longer offered', async () => {
      companyRoles.set([...shipped, role('barista', false), role('gérant', false)]);
      await settle();
      page().form.controls.role.setValue('gérant');
      page().form.controls.role.markAsDirty();
      companyRoles.set([
        ...shipped,
        role('barista', false),
        role('gérant', false),
        role('caissier', false),
      ]);
      await settle();
      expect(page().form.getRawValue().role).toBe('gérant');

      // Never traded for another, « membre » included: it is asked for again.
      companyRoles.set([role('member', true), role('caissier', false)]);
      await settle();
      expect(page().form.getRawValue().role).toBe('');
      expect(text('member-role-error')).toBe('Ce champ est obligatoire.');
    });
  });

  it('says nothing of the roles to a reader of the team, who may not read them', async () => {
    auth.hasPermission.mockImplementation((permission: string) => permission === 'user.read');
    const reader = TestBed.createComponent(MembersPage);
    rolesError.set('not_found');
    reader.detectChanges();
    await reader.whenStable();
    reader.detectChanges();

    const el = reader.nativeElement as HTMLElement;
    expect(el.querySelector('[data-testid="member-owner@example.test"]')).not.toBeNull();
    expect(el.querySelector('[data-testid="members-roles-error"]')).toBeNull();
  });

  it('counts an invitation being typed, holding the page until it goes', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    const component = fixture.componentInstance as unknown as {
      form: { setValue: (v: { email: string; role: string }) => void };
      add: () => Promise<void>;
    };
    expect(unsaved.count()).toBe(0);
    component.form.setValue({ email: 'joiner@example.test', role: 'admin' });
    expect(unsaved.count()).toBe(2);

    members.add.mockResolvedValueOnce({ email: 'joiner@example.test' });
    await component.add();

    expect(unsaved.count()).toBe(0);
  });

  it("offers no « Retirer » on the signed-in person's own row: removing someone is not leaving", async () => {
    signedIn = 'u1';
    fixture.detectChanges();
    const more = fixture.nativeElement.querySelector(
      '[data-testid="row-more-u1"]',
    ) as HTMLElement | null;
    more?.click();
    fixture.detectChanges();
    await fixture.whenStable();

    expect(document.querySelectorAll('[data-testid="row-menu-remove-u1"]').length).toBe(0);
  });

  /** Opens a row's « ⋮ » and answers the entry of that action, or null when the row does not offer it. */
  async function menuEntry(rowId: string, action: string): Promise<HTMLElement | null> {
    const more = fixture.nativeElement.querySelector(
      `[data-testid="row-more-${rowId}"]`,
    ) as HTMLElement | null;
    // A row offering nothing behind « ⋮ » draws no « ⋮ » at all.
    if (more === null) return null;
    more.click();
    fixture.detectChanges();
    await fixture.whenStable();
    const entries = document.querySelectorAll<HTMLElement>(
      `[data-testid="row-menu-${action}-${rowId}"]`,
    );
    return entries.length === 0 ? null : entries[entries.length - 1];
  }

  it('lists an open invitation as waiting, until when, offering to send it again, change its role or withdraw it', async () => {
    // A mistyped address stayed listed with no way to take the invitation back: the link lived seven days.
    rows.set([owner, invited]);
    fixture.detectChanges();

    expect(text('member-invited@example.test')).toContain('Invitation en attente jusqu’au');
    for (const action of ['resend', 'change-role', 'withdraw']) {
      expect(await menuEntry('invited:invited@example.test', action), action).not.toBeNull();
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27 }));
      fixture.detectChanges();
      await fixture.whenStable();
    }
    expect(await menuEntry('invited:invited@example.test', 'remove')).toBeNull();
  });

  it('says an invitation that ran out unused, offering to send it again or withdraw it', async () => {
    // It used to vanish from the list: the person waiting said they never got in, and the owner saw nothing.
    rows.set([owner, { ...invited, status: 'expired', expiresAt: '2026-10-20T10:00:00+00:00' }]);
    fixture.detectChanges();

    // The day the moment falls on, never the moment's ISO text (10:00 UTC is the same day everywhere).
    expect(text('member-invited@example.test')).toContain('Invitation expirée le 20/10/2026 sans');
    for (const action of ['resend', 'withdraw']) {
      expect(await menuEntry('invited:invited@example.test', action), action).not.toBeNull();
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27 }));
      fixture.detectChanges();
      await fixture.whenStable();
    }
    expect(await menuEntry('invited:invited@example.test', 'remove')).toBeNull();
  });

  it('says an invitation the worker could not mail as not sent, in red, offering to send it again', async () => {
    // It read « en attente jusqu’au … » while nobody had been told: only « À surveiller » counted it.
    rows.set([owner, { ...invited, mailFailed: true }]);
    fixture.detectChanges();

    const said = document.querySelector('[data-testid="member-unsent"]');
    expect(said?.textContent).toContain('Invitation non envoyée');
    expect(said?.classList.contains('text-error')).toBe(true);
    expect(text('member-invited@example.test')).not.toContain('en attente');
    expect(await menuEntry('invited:invited@example.test', 'resend')).not.toBeNull();
  });

  it('offers another role, not the same link again, for an invitation whose role was deleted since', async () => {
    // Sent again it could only be refused: only an open invitation keeps its role from being deleted.
    const gone: MemberRow = { ...invited, status: 'expired', role: 'Plongeur' };
    rows.set([owner, gone]);
    fixture.detectChanges();

    expect(await menuEntry('invited:invited@example.test', 'resend')).toBeNull();
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27 }));
    fixture.detectChanges();
    await fixture.whenStable();
    (await menuEntry('invited:invited@example.test', 'change-role'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();

    // The form starts on a role that exists, as a first invitation does: a role gone would show nothing chosen.
    const { form } = fixture.componentInstance as unknown as {
      form: { getRawValue: () => { email: string; role: string } };
    };
    expect(form.getRawValue()).toEqual({ email: 'invited@example.test', role: 'member' });
  });

  it('withdraws an invitation whose role was deleted since, offering no way back that would be refused', async () => {
    rows.set([owner, { ...invited, status: 'expired', role: 'Plongeur' }]);
    fixture.detectChanges();

    (await menuEntry('invited:invited@example.test', 'withdraw'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();

    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    await vi.waitFor(() =>
      expect(said).toEqual([expect.objectContaining({ key: 'members.withdrawn' })]),
    );
    expect(said[0].action).toBeUndefined();
  });

  it('withdraws an invitation without a question, and its toast sends it again', async () => {
    rows.set([owner, invited]);
    fixture.detectChanges();

    (await menuEntry('invited:invited@example.test', 'withdraw'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();

    await vi.waitFor(() => expect(members.withdraw).toHaveBeenCalledWith('c1', 'i1'));
    expect(document.querySelector('[data-testid="confirm-run"]')).toBeNull();
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    await vi.waitFor(() =>
      expect(said).toEqual([
        expect.objectContaining({
          key: 'members.withdrawn',
          params: { email: 'invited@example.test' },
          effect: 'corrigeable',
        }),
      ]),
    );
    said[0].action?.run();
    await vi.waitFor(() =>
      expect(members.add).toHaveBeenCalledWith('c1', 'invited@example.test', 'member'),
    );

    // The toast outlives the page: refused then, it is a toast that says so.
    fixture.destroy();
    members.add.mockImplementationOnce(async () => {
      error.set('network');
      return null;
    });
    said[0].action?.run();
    await vi.waitFor(() =>
      expect(said.at(-1)).toMatchObject({ kind: 'failure', key: 'members.errors.network' }),
    );
    expect(error()).toBeNull();
  });

  // Row 241: a clerk who locked their password by mistyping it is let back in by the owner, not after fifteen minutes.
  const locked: MemberRow = {
    ...owner,
    userId: 'u2',
    email: 'clerk@example.test',
    displayName: 'Clerk',
    role: 'member',
    passwordLockedUntil: '2026-10-29T10:15:00+00:00',
  };

  it('says whose password is locked, and the owner lifts it, saying so', async () => {
    rows.set([owner, locked]);
    fixture.detectChanges();

    expect(text('member-lock-u2')).toContain('Mot de passe verrouillé jusqu’au');
    expect(fixture.nativeElement.querySelector('[data-testid="member-lock-u1"]')).toBeNull();
    (await menuEntry('u2', 'unlock'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();

    await vi.waitFor(() => expect(members.unlock).toHaveBeenCalledWith('c1', 'u2'));
    await vi.waitFor(() =>
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
        expect.objectContaining({ key: 'members.unlocked', params: { name: 'Clerk' } }),
      ]),
    );
  });

  it('offers lifting a lock to the owner alone, and only while it holds', async () => {
    rows.set([
      owner,
      locked,
      { ...locked, userId: 'u3', email: 'free@example.test', passwordLockedUntil: null },
    ]);
    fixture.detectChanges();
    expect(await menuEntry('u3', 'unlock')).toBeNull();
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27 }));
    fixture.detectChanges();
    await fixture.whenStable();

    actor.set({ role: 'admin', permissions: ['user.read', 'user.write'] });
    fixture.detectChanges();
    expect(await menuEntry('u2', 'unlock')).toBeNull();
  });

  it('offers a member’s devices to the owner alone, on another member who joined, and opens them', async () => {
    const clerk: MemberRow = {
      ...owner,
      userId: 'u2',
      email: 'clerk@example.test',
      displayName: 'Nadia',
      role: 'member',
    };
    signedIn = 'u1';
    rows.set([owner, clerk, invited]);
    fixture.detectChanges();

    // Their own devices are « Mon compte »'s; an invitation has signed in nowhere yet.
    expect(await menuEntry('u1', 'devices')).toBeNull();
    expect(await menuEntry('invited:invited@example.test', 'devices')).toBeNull();
    (await menuEntry('u2', 'devices'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();

    TestBed.inject(HttpTestingController)
      .expectOne({ method: 'GET', url: '/api/companies/c1/members/u2/sessions' })
      .flush([]);
    await vi.waitFor(() =>
      expect(document.querySelector('[data-testid="member-devices-title"]')).not.toBeNull(),
    );
    document.querySelector<HTMLElement>('[data-testid="member-devices-close"]')!.click();
    fixture.detectChanges();
    await fixture.whenStable();

    actor.set({ role: 'admin', permissions: ['user.read', 'user.write'] });
    fixture.detectChanges();
    expect(await menuEntry('u2', 'devices')).toBeNull();
  });

  it('sends an invitation again at the same role, saying the old link stopped', async () => {
    rows.set([owner, invited]);
    fixture.detectChanges();

    (await menuEntry('invited:invited@example.test', 'resend'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();

    await vi.waitFor(() =>
      expect(members.add).toHaveBeenCalledWith('c1', 'invited@example.test', 'member'),
    );
    await vi.waitFor(() =>
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
        expect.objectContaining({
          key: 'members.resent',
          params: { email: 'invited@example.test' },
        }),
      ]),
    );
  });

  it('changes a member’s role from a dialog, without a question, and its toast puts the old one back', async () => {
    // A member's role could only change by removing them and inviting them again (hunt F5).
    const clerk: MemberRow = {
      ...owner,
      userId: 'u2',
      email: 'clerk@example.test',
      displayName: 'Nadia',
      role: 'member',
    };
    rows.set([owner, clerk]);
    fixture.detectChanges();
    members.changeRole.mockClear();

    (await menuEntry('u2', 'change-role'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    await vi.waitFor(() =>
      expect(document.querySelector('[data-testid="member-role-title"]')?.textContent).toContain(
        'Changer le rôle de Nadia',
      ),
    );
    document.querySelector<HTMLElement>('[data-testid="member-role-change"]')!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    [...document.querySelectorAll<HTMLElement>('[role="option"]')]
      .find((option) => option.textContent?.includes('Administrateur'))!
      .click();
    fixture.detectChanges();
    document.querySelector<HTMLElement>('[data-testid="member-role-confirm"]')!.click();

    await vi.waitFor(() => expect(members.changeRole).toHaveBeenCalledWith('c1', 'u2', 'admin'));
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    await vi.waitFor(() =>
      expect(said).toEqual([
        expect.objectContaining({
          key: 'members.role_changed',
          params: { name: 'Nadia', role: 'administrateur' },
          effect: 'corrigeable',
        }),
      ]),
    );
    said[0].action?.run();
    await vi.waitFor(() =>
      expect(members.changeRole).toHaveBeenLastCalledWith('c1', 'u2', 'member'),
    );

    // The toast outlives the page: refused then, it is a toast that says so.
    fixture.destroy();
    members.changeRole.mockImplementationOnce(async () => {
      error.set('network');
      return false;
    });
    said[0].action?.run();
    await vi.waitFor(() =>
      expect(said.at(-1)).toMatchObject({ kind: 'failure', key: 'members.errors.network' }),
    );
    expect(error()).toBeNull();
  });

  it('changes nothing when the role kept is the one held', async () => {
    rows.set([owner, { ...owner, userId: 'u2', email: 'clerk@example.test', role: 'member' }]);
    fixture.detectChanges();
    members.changeRole.mockClear();

    (await menuEntry('u2', 'change-role'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    await vi.waitFor(() =>
      expect(document.querySelector('[data-testid="member-role-confirm"]')).not.toBeNull(),
    );
    document.querySelector<HTMLElement>('[data-testid="member-role-confirm"]')!.click();
    await fixture.whenStable();

    expect(members.changeRole).not.toHaveBeenCalled();
  });

  it('puts an invitation in the form to change its role, and says sending replaces it', async () => {
    rows.set([owner, invited]);
    fixture.detectChanges();

    (await menuEntry('invited:invited@example.test', 'change-role'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();

    const email = fixture.nativeElement.querySelector(
      '[data-testid="member-email"]',
    ) as HTMLInputElement;
    expect(email.value).toBe('invited@example.test');
    expect(text('member-replaces')).toContain('invited@example.test');
  });

  it('asks before it removes a member, naming them, and removes nothing when the answer is no', async () => {
    // Removing somebody's access used to happen on the click, with no question anywhere on the page.
    const askToRemove = async (): Promise<void> => {
      fixture.nativeElement.querySelector('[data-testid="row-more-u1"]').click();
      fixture.detectChanges();
      await fixture.whenStable();
      const entries = document.querySelectorAll('[data-testid^="row-menu-remove-"]');
      (entries[entries.length - 1] as HTMLElement).click();
      fixture.detectChanges();
      await fixture.whenStable();
    };

    await askToRemove();
    expect(document.querySelector('[data-testid="confirm-message"]')?.textContent).toContain(
      "Owner n'aura plus accès",
    );
    expect(members.remove).not.toHaveBeenCalled();

    (document.querySelector('[data-testid="confirm-keep"]') as HTMLElement).click();
    fixture.detectChanges();
    await fixture.whenStable();
    expect(members.remove).not.toHaveBeenCalled();

    await askToRemove();
    // The last one: a dialog that has just closed can still be in the DOM for a frame.
    const buttons = document.querySelectorAll('[data-testid="confirm-run"]');
    (buttons[buttons.length - 1] as HTMLElement).click();
    fixture.detectChanges();
    await fixture.whenStable();
    await vi.waitFor(() => expect(members.remove).toHaveBeenCalledWith('c1', 'u1'));
    // Said once done, naming who lost access, as the question did.
    await vi.waitFor(() =>
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
        expect.objectContaining({
          key: 'members.removed',
          params: { name: 'Owner' },
          effect: 'corrigeable',
        }),
      ]),
    );
  });

  it('says nothing was done when the removal was refused', async () => {
    members.remove.mockResolvedValue(false);
    fixture.nativeElement.querySelector('[data-testid="row-more-u1"]').click();
    fixture.detectChanges();
    await fixture.whenStable();
    const entries = document.querySelectorAll('[data-testid^="row-menu-remove-"]');
    (entries[entries.length - 1] as HTMLElement).click();
    fixture.detectChanges();
    await fixture.whenStable();
    const buttons = document.querySelectorAll('[data-testid="confirm-run"]');
    (buttons[buttons.length - 1] as HTMLElement).click();
    fixture.detectChanges();
    await fixture.whenStable();

    await vi.waitFor(() => expect(members.remove).toHaveBeenCalled());
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);
  });

  it('says so when the API refused', async () => {
    error.set('last_owner');
    fixture.detectChanges();

    expect(text('members-error')).toBe('Au moins un propriétaire');
  });

  it('hides the form and the remove buttons from someone who may not manage', async () => {
    auth.hasPermission.mockReturnValue(false);
    const other = TestBed.createComponent(MembersPage);
    other.detectChanges();
    await other.whenStable();
    other.detectChanges();

    expect(other.nativeElement.querySelector('[data-testid="member-add"]')).toBeNull();
    expect(other.nativeElement.querySelector('[data-testid="row-more-u1"]')).toBeNull();
  });

  it('says the list is empty when it is', async () => {
    rows.set([]);
    const empty = TestBed.createComponent(MembersPage);
    empty.detectChanges();
    await empty.whenStable();
    empty.detectChanges();

    expect(empty.nativeElement.querySelector('[data-testid="members-empty"]')).not.toBeNull();
  });

  /** What the role dialog of a row offers, by name, or null when the row offers no « Changer le rôle ». */
  async function dialogRoles(rowId: string): Promise<string[] | null> {
    const entry = await menuEntry(rowId, 'change-role');
    if (entry === null) return null;
    entry.click();
    fixture.detectChanges();
    await fixture.whenStable();
    await vi.waitFor(() =>
      expect(document.querySelector('[data-testid="member-role-change"]')).not.toBeNull(),
    );
    document.querySelector<HTMLElement>('[data-testid="member-role-change"]')!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    return [...document.querySelectorAll('[role="option"] [data-option-label]')].map(
      (option) => option.textContent?.trim() ?? '',
    );
  }

  describe('for an admin, offering only what the API accepts (hunt N-1)', () => {
    const anotherOwner: MemberRow = { ...owner, userId: 'u3', email: 'co@example.test' };
    const me: MemberRow = { ...owner, userId: 'u-me', email: 'me@example.test', role: 'admin' };
    const plain: MemberRow = {
      ...owner,
      userId: 'u2',
      email: 'plain@example.test',
      role: 'member',
    };
    const ownerInvited: MemberRow = { ...invited, email: 'next@example.test', role: 'owner' };

    beforeEach(() => {
      actor.set({ role: 'admin', permissions: ['user.read', 'user.write', 'customer.read'] });
      // What the API answers an admin: the owner's role and one holding more than theirs are not theirs to give.
      companyRoles.set([
        role('owner', true, [], false),
        role('admin', true),
        role('member', true),
        role('barista', false, ['customer.read']),
        role('manager', false, ['company.settings'], false),
      ]);
    });

    it('offers no action on an owner’s row and no role change on the admin’s own', async () => {
      rows.set([owner, anotherOwner, me, plain]);
      fixture.detectChanges();

      for (const id of ['u1', 'u3']) {
        for (const action of ['remove', 'change-role']) {
          expect(await menuEntry(id, action), `${action} on ${id}`).toBeNull();
          document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27 }));
          fixture.detectChanges();
          await fixture.whenStable();
        }
      }
      expect(await menuEntry('u-me', 'change-role')).toBeNull();
    });

    it('still offers to remove a member below admin and change their role', async () => {
      rows.set([owner, me, plain]);
      fixture.detectChanges();

      expect(await menuEntry('u2', 'remove')).not.toBeNull();
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27 }));
      fixture.detectChanges();
      await fixture.whenStable();
      expect(await menuEntry('u2', 'change-role')).not.toBeNull();
    });

    it('offers nothing on an invitation to be an owner', async () => {
      rows.set([owner, me, ownerInvited]);
      fixture.detectChanges();

      for (const action of ['resend', 'change-role', 'withdraw']) {
        expect(await menuEntry('invited:next@example.test', action), action).toBeNull();
        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27 }));
        fixture.detectChanges();
        await fixture.whenStable();
      }
    });

    it('offers in the dialog only the roles an admin gives', async () => {
      rows.set([owner, me, plain]);
      fixture.detectChanges();

      expect(await dialogRoles('u2')).toEqual(['Administrateur', 'Membre', 'barista']);
    });

    it('offers in the invitation form only the roles an admin gives', async () => {
      fixture.nativeElement.querySelector('[data-testid="member-role"]').click();
      fixture.detectChanges();
      await fixture.whenStable();

      const offered = [...document.querySelectorAll('[role="option"] [data-option-label]')].map(
        (option) => option.textContent?.trim(),
      );
      expect(offered).toEqual(['Administrateur', 'Membre', 'barista']);
    });

    /** The company keeps the admin role to its owners: the API answers it as not the admin's to give. */
    const keptToOwners = (): void =>
      companyRoles.update((all) =>
        all.map((each) => (each.name === 'admin' ? { ...each, grantable: false } : each)),
      );

    it('offers no admin role in the dialog once the company keeps it to its owners', async () => {
      keptToOwners();
      rows.set([owner, me, plain]);
      fixture.detectChanges();

      expect(await dialogRoles('u2')).toEqual(['Membre', 'barista']);
    });

    it('offers no admin role in the invitation form once the company keeps it to its owners', async () => {
      keptToOwners();
      fixture.nativeElement.querySelector('[data-testid="member-role"]').click();
      fixture.detectChanges();
      await fixture.whenStable();
      const offered = [...document.querySelectorAll('[role="option"] [data-option-label]')].map(
        (option) => option.textContent?.trim(),
      );
      expect(offered).toEqual(['Membre', 'barista']);
    });
  });

  it('offers no « Annuler » when an owner steps down: the undo would ask what their new role refuses', async () => {
    const self: MemberRow = {
      ...owner,
      userId: 'u-me',
      email: 'me@example.test',
      displayName: 'Moi',
    };
    rows.set([owner, self]);
    fixture.detectChanges();
    members.changeRole.mockClear();

    (await menuEntry('u-me', 'change-role'))!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    await vi.waitFor(() =>
      expect(document.querySelector('[data-testid="member-role-change"]')).not.toBeNull(),
    );
    document.querySelector<HTMLElement>('[data-testid="member-role-change"]')!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    [...document.querySelectorAll<HTMLElement>('[role="option"]')]
      .find((option) => option.textContent?.includes('Administrateur'))!
      .click();
    fixture.detectChanges();
    document.querySelector<HTMLElement>('[data-testid="member-role-confirm"]')!.click();

    await vi.waitFor(() => expect(members.changeRole).toHaveBeenCalledWith('c1', 'u-me', 'admin'));
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
    await vi.waitFor(() =>
      expect(said).toEqual([expect.objectContaining({ key: 'members.role_changed' })]),
    );
    expect(said[0].action).toBeUndefined();
  });
});

describe('the members list', () => {
  it('narrows by several roles at once', () => {
    expect(MEMBERS_LIST.filters?.map((filter) => [filter.id, filter.multiple])).toEqual([
      ['role', true],
    ]);
  });
});
