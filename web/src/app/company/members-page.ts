// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  DOCUMENT,
  effect,
  ElementRef,
  inject,
  linkedSignal,
  OnInit,
  signal,
  untracked,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { DayPipe, MomentPipe } from '../shared/i18n/format-pipes';
import { toSignal } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatDialog } from '@angular/material/dialog';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { type Words, wordsOf } from '../shared/i18n/words/words';
import { RoleKeyPipe, roleWords } from '../shared/i18n/role-key';
import { firstValueFrom } from 'rxjs';
import { revealInvalid } from '../shared/form/reveal-invalid';
import { Select } from '../shared/form/select';
import { unsavedChanges } from '../shared/form/dirty-count';
import { EMAIL_MAX, emailRule, emailTypo } from '../shared/form/email-rule';
import { lengthSaid } from '../shared/form/length-said';
import { AuthFacade } from '../auth/auth-facade';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { BUILT_IN_ROLES, type MemberRow } from './company-types';
import { MembersFacade } from './members-facade';
import { CapitalizePipe } from '../shared/i18n/capitalize-pipe';
import { RolesFacade } from './roles-facade';
import type { RoleRow } from './roles-types';
import { Feedback } from '../shared/feedback/feedback';
import { saidOfTheOneLeft } from '../shared/feedback/undone-elsewhere';
import { MemberRoleDialog, type MemberRoleChoice } from './member-role-dialog';
import { MemberDevicesDialog, type MemberDevicesOf } from './member-devices/member-devices-dialog';
import { type Actor, mayRemove } from './role-bounds';
import { onTypedText, typedText } from '../shared/form/typed-text';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { ReadFailed } from '../shared/feedback/read-failed';
import { SaidOf } from '../shared/form/refused/said-of';

/** The members list as configuration: its columns, what a person may hide, and its page sizes. */
export const MEMBERS_LIST: ListDescriptor<MemberRow> = {
  id: 'members',
  // An open invitation names nobody yet, so its address identifies the row.
  rowId: (row) => (row.status !== 'joined' ? `invited:${row.email}` : row.userId),
  columns: [
    {
      id: 'name',
      label: 'members.name',
      value: (row) => row.displayName,
      sortable: true,
      filterable: true,
      hideable: false,
    },
    {
      id: 'email',
      label: 'members.email',
      value: (row) => row.email,
      sortable: true,
      filterable: true,
    },
    // Who may do what is what the list is read for: an address gives way first.
    {
      id: 'role',
      priority: 'high',
      label: 'members.role',
      value: (row) => row.role,
      sortable: true,
    },
  ],
  filters: [
    {
      id: 'role',
      label: 'members.role',
      multiple: true,
      value: (row) => row.role,
      options: [],
    },
  ],
};

/**
 * What a role is called on screen. A built-in role is the same in every company, so the release translates it; a
 * role a company made for itself carries the name that company gave it, and ngx-translate answers an unknown key
 * with the key, so the same expression renders both.
 */
export const roleLabel = (role: RoleRow): Pick<Words, 'label' | 'ownWords'> =>
  // roles-key: a built-in role alone, which the release ships
  role.builtIn ? { label: `roles.${role.name}` } : { label: role.name, ownWords: true };

/** The members list with its role filter offering exactly the roles this company has. */
export const membersList = (roles: readonly RoleRow[]): ListDescriptor<MemberRow> => ({
  ...MEMBERS_LIST,
  filters: [
    {
      ...MEMBERS_LIST.filters![0],
      options: roles.map((role) => ({
        value: role.name,
        ...roleLabel(role),
        capitalize: role.builtIn,
      })),
    },
  ],
});

/** Who belongs to the company being worked in, and what an administrator does about it. */
@Component({
  selector: 'app-members-page',
  imports: [
    ReadFailed,
    RefusalPipe,
    ReactiveFormsModule,
    MatFormFieldModule,
    MatInputModule,
    Select,
    MatButtonModule,
    TranslatePipe,
    RoleKeyPipe,
    DataList,
    DataListCell,
    CapitalizePipe,
    DayPipe,
    MomentPipe,
    SaidOf,
  ],
  templateUrl: './members-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MembersPage implements OnInit {
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly members = inject(MembersFacade);
  private readonly rolesFacade = inject(RolesFacade);
  private readonly auth = inject(AuthFacade);
  private readonly feedback = inject(Feedback);
  private readonly document = inject(DOCUMENT);
  private readonly dialog = inject(MatDialog);
  private readonly translate = inject(TranslateService);

  protected readonly roles = this.rolesFacade.roles;
  /** Asked of the release's own names, never of the roles list, which a reader of the team may not read. */
  protected readonly isShipped = (role: string): boolean =>
    BUILT_IN_ROLES.some((shipped) => shipped === role);
  /** The roles the person may give, as the API bounds them: an admin is never offered « propriétaire » (hunt N-1). */
  protected readonly roleOptions = computed(() =>
    this.grantable().map((role) => ({
      value: role.name,
      ...roleLabel(role),
      capitalize: role.builtIn,
    })),
  );
  /**
   * The role an invitation starts at: « membre », or the only one this person may give. Several without « membre » are
   * left to be chosen, since none of them is the least one by its name; none at all leaves the API to say so.
   */
  private readonly firstRole = computed(() => {
    const offered = this.roleOptions().map((option) => option.value);
    if (offered.length === 0 || offered.includes('member')) return 'member';
    return offered.length === 1 ? offered[0]! : '';
  });
  /**
   * Removing somebody is destructive, so it sits behind "⋮" rather than under the pointer. An invitation nobody has
   * accepted is sent again, sent at another role or withdrawn where it is listed: a mistyped address is put right here.
   */
  protected readonly list = computed<ListDescriptor<MemberRow>>(() => ({
    ...membersList(this.roles()),
    actions: [
      {
        // A member's « Activité »: the journal narrowed to them (docs/SPEC.md § 7, 2026-09-26 23:04).
        id: 'activity',
        label: 'members.activity',
        labelParams: (row) => ({ name: row.displayName }),
        icon: 'history',
        link: () => ['/company/activity'],
        linkQuery: (row) => ({ actor: row.userId }),
        shown: (row) => this.mayReadActivity() && row.status === 'joined',
      },
      {
        id: 'remove',
        label: 'members.remove',
        icon: 'person_remove',
        destructive: true,
        run: (row) => void this.remove(row),
        disabled: () => this.busy(),
        // Removing someone is not leaving: one's own row offers no « Retirer », and the API refuses it as well.
        shown: (row) =>
          this.mayManage() &&
          row.status === 'joined' &&
          row.userId !== this.auth.me()?.user.id &&
          this.mayTake(row.role),
        confirm: (row) => ({
          kind: 'corrigeable',
          title: 'members.remove_title',
          message: 'members.remove_message',
          messageParams: { name: row.displayName },
          confirmLabel: 'members.remove_confirm',
          keepLabel: 'members.keep',
        }),
      },
      {
        // A member's password locked by wrong guesses: the owner lets them back in, without the wait or the mailed link.
        id: 'unlock',
        rare: true,
        label: 'members.unlock',
        icon: 'lock_open',
        run: (row) => void this.unlock(row),
        disabled: () => this.busy(),
        shown: (row) =>
          this.isOwner() &&
          row.status === 'joined' &&
          row.passwordLockedUntil !== null &&
          row.userId !== this.auth.me()?.user.id,
      },
      {
        // A phone lost or a till left open: the owner sees where a member is signed in here and signs them out.
        id: 'devices',
        rare: true,
        label: 'members.devices.open',
        icon: 'smartphone',
        run: (row) => void this.showDevices(row),
        shown: (row) =>
          this.isOwner() &&
          this.mayManage() &&
          row.status === 'joined' &&
          row.userId !== this.auth.me()?.user.id,
      },
      {
        id: 'resend',
        // Occasional: behind « ⋮ », so the list keeps the width it had.
        rare: true,
        label: 'members.resend',
        icon: 'forward_to_inbox',
        run: (row) => void this.resend(row),
        disabled: () => this.busy(),
        shown: (row) =>
          this.mayManage() &&
          row.status !== 'joined' &&
          this.mayGive(row.role) &&
          !this.roleGone(row),
      },
      {
        // An invitation's in the form, which sends it again; a member's from a dialog, its toast putting it back.
        id: 'change-role',
        rare: true,
        label: 'members.change_role',
        icon: 'manage_accounts',
        run: (row) => this.changeRole(row),
        disabled: () => this.busy(),
        // A member's role is taken and another given; an invitation's is withdrawn and sent again: both bounded.
        shown: (row) =>
          this.mayManage() &&
          (row.status === 'joined' ? this.mayTake(row.role) : this.mayGive(row.role)) &&
          this.roleOptions().some((option) => option.value !== row.role),
      },
      {
        // Undone from its toast, which sends it again: no question first.
        id: 'withdraw',
        rare: true,
        label: 'members.withdraw',
        icon: 'cancel',
        run: (row) => void this.withdraw(row),
        disabled: () => this.busy(),
        shown: (row) =>
          this.mayManage() &&
          row.status !== 'joined' &&
          row.invitationId !== null &&
          this.mayGive(row.role),
      },
    ],
  }));
  protected readonly rowTestId = (row: MemberRow): string => `member-${row.email}`;
  protected readonly rows = this.members.members;
  protected readonly busy = this.members.busy;
  protected readonly error = this.members.error;
  /** What the line above says: an address refused in the form is said under the address alone. */
  protected readonly lineError = computed(() => (this.saidUnderAddress() ? null : this.error()));
  /** Whether the form said the last refusal under its address; the next one is the page's again until placed too. */
  private readonly saidUnderAddress = linkedSignal({
    source: this.members.error,
    computation: () => false,
  });
  protected readonly company = computed(() => this.auth.me()?.company ?? null);

  /** The list and the roles, each saying its own failure. */
  private async read(companyId: string): Promise<void> {
    await Promise.all([this.members.load(companyId), this.rolesFacade.loadRoles(companyId)]);
  }

  /** « Réessayer » on what could not be read: read as on opening, the activity bar showing it. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.read(companyId);
  }
  /** What the list says before it holds anything. */
  protected readonly emptyState: EmptyState = { icon: 'group', title: 'members.none' };
  protected readonly mayManage = computed(() => this.auth.hasPermission('user.write'));
  /**
   * Why the roles could not be read, said to whoever may read them: a reader of the team is refused them and needs
   * none. One lost connection takes the members with it and is said once, by the list, whose retry reads both.
   */
  protected readonly rolesUnread = computed(() =>
    this.rolesFacade.readFailed() &&
    !this.members.readFailed() &&
    (this.mayManage() || this.auth.hasPermission('company.settings'))
      ? this.rolesFacade.error()
      : null,
  );
  /** Lifting a member's password lock is the owner's alone, whatever a custom role grants, as the API holds it. */
  protected readonly isOwner = computed(() => this.auth.me()?.company?.role === 'owner');
  protected readonly mayReadActivity = computed(() => this.auth.hasPermission('audit.read'));
  /** The person acting, as the API's role bounds read them: their role here. */
  private readonly actor = computed<Actor>(() => {
    const me = this.auth.me();
    return { role: me?.company?.role ?? '' };
  });
  /** The roles the API says this reader may give, so nothing is offered that it would then refuse. */
  private readonly grantable = computed(() => this.roles().filter((role) => role.grantable));

  /** Whether a role may be taken from whoever holds it: removing them, or changing it for another. */
  private mayTake(roleName: string): boolean {
    return mayRemove(this.actor(), roleName);
  }

  /**
   * Whether an invitation to a role may be sent again, changed or withdrawn. A role deleted since bounds nothing, as
   * the API says; one this company still has is given only by whoever may give it.
   */
  private mayGive(roleName: string): boolean {
    const role = this.roles().find((each) => each.name === roleName);
    return role === undefined || role.grantable;
  }

  /**
   * Whether an invitation names a role the company no longer has: only an open one keeps its role from being deleted.
   * Sent again as it was it could only be refused, so another role is offered instead.
   */
  protected roleGone(row: MemberRow): boolean {
    const roles = this.roles();
    return roles.length > 0 && !roles.some((each) => each.name === row.role);
  }

  protected readonly form = new FormGroup({
    email: new FormControl('', {
      nonNullable: true,
      validators: [onTypedText(Validators.required), emailRule],
    }),
    role: new FormControl<string>('member', {
      nonNullable: true,
      validators: [Validators.required],
    }),
  });
  /** No role chosen though several are offered, said once the invitation was sent for or the field left. */
  protected roleMissing(): boolean {
    const role = this.form.controls.role;
    return role.touched && role.invalid;
  }
  private readonly typedEmail = toSignal(this.form.controls.email.valueChanges, {
    initialValue: this.form.controls.email.value,
  });
  /** The address a slip of a key most likely meant, offered under the field and never written into it. */
  protected readonly typo = computed(() => emailTypo(this.typedEmail()));
  /** An address past what any address may be is said with its count, before « invalid », which it also is. */
  protected readonly emailTooLong = computed(() =>
    lengthSaid(typedText(this.typedEmail()), EMAIL_MAX),
  );
  /** The invitation already waiting for the address typed, which sending replaces. */
  protected readonly replaces = computed(() => {
    const typed = typedText(this.typedEmail()).toLowerCase();
    return (
      this.rows().find((row) => row.status !== 'joined' && row.email.toLowerCase() === typed) ??
      null
    );
  });
  /** An invitation typed and not sent: leaving or reloading would lose it, so the page is held while it is there. */
  protected readonly changes = unsavedChanges(
    signal(this.form),
    computed(() => ({ email: '', role: this.firstRole() })),
  );

  constructor() {
    // The roles arrive after the form and move with the company's: one nobody chose follows where an invitation starts;
    // one chosen and no longer offered is asked for again, never sent unseen nor traded for another.
    effect(() => {
      const first = this.firstRole();
      const offered = this.roleOptions();
      const role = this.form.controls.role;
      const gone = offered.length > 0 && !offered.some((option) => option.value === role.value);
      untracked(() => {
        if (role.pristine) {
          role.reset(first);
        } else if (gone) {
          role.setValue('');
          role.markAsTouched();
        }
      });
    });
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(
        // An account's lock changes outside the company, by a guess, the operator or the mailed link: it is said here too.
        ['membership', 'invitation', 'role', 'account'],
        () => this.members.load(companyId),
        this.destroyRef,
      );
      this.live.reloadOn(
        // Who may give which role moves with the company's choice, the roles and the reader's own role.
        ['setting', 'role', 'membership'],
        () => this.rolesFacade.loadRoles(companyId),
        this.destroyRef,
      );
      await this.read(companyId);
    }
  }

  protected async add(): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy() || revealInvalid(this.form, this.host)) return;
    const { email, role } = this.form.getRawValue();
    const row = await this.members.add(companyId, typedText(email), role);
    if (row !== null) {
      // The next address, or its role, given while this one was on its way stays.
      const now = this.form.getRawValue();
      if (now.email === email && now.role === role) {
        this.form.reset({ email: '', role: this.firstRole() });
      }
      // Every address is invited, one with an account included: nobody is a member until they accept.
      this.feedback.success('members.invited');
      return;
    }
    const code = this.error();
    if (code === 'already_member' || code === 'invalid_email') {
      // Said under the address, where the cursor goes; the next address typed runs the field's checks again.
      this.saidUnderAddress.set(true);
      this.form.controls.email.setErrors({ [code]: true });
      this.form.controls.email.markAsTouched();
      this.document.getElementById('member-email-input')?.focus();
    }
  }

  protected async unlock(row: MemberRow): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId && (await this.members.unlock(companyId, row.userId))) {
      this.feedback.success('members.unlocked', { name: row.displayName });
    }
  }

  /** A new link to the same address at the same role: the one sent before stops working. */
  protected async resend(row: MemberRow): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId && (await this.members.add(companyId, row.email, row.role)) !== null) {
      this.feedback.success('members.resent', { email: row.email });
    } else {
      this.saidOnceLeft();
    }
  }

  /** A way back pressed on a toast that outlived the page, and refused: said as a toast, its line being gone. */
  private saidOnceLeft(): void {
    if (this.destroyRef.destroyed) saidOfTheOneLeft(this.feedback, 'members.errors', this.members);
  }

  /**
   * An invitation's address put in the form, its role ready to change: inviting again replaces the one sent. A
   * member's role chosen again in a dialog, without removing them and inviting them again (hunt F5).
   */
  protected changeRole(row: MemberRow): void {
    if (row.status !== 'joined') {
      // A role gone starts where a first invitation does.
      const role = this.roleGone(row) ? this.firstRole() : row.role;
      this.form.setValue({ email: row.email, role });
      this.form.controls.role.markAsDirty();
      this.document.getElementById('member-role-input')?.focus();
      return;
    }
    void this.chooseRole(row);
  }

  private async showDevices(row: MemberRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId) return;
    await firstValueFrom(
      this.dialog
        .open<MemberDevicesDialog, MemberDevicesOf, void>(MemberDevicesDialog, {
          data: { companyId, userId: row.userId, name: row.displayName },
          autoFocus: 'dialog',
        })
        .afterClosed(),
    );
  }

  private async chooseRole(row: MemberRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId) return;
    const chosen = await firstValueFrom(
      this.dialog
        .open<MemberRoleDialog, MemberRoleChoice, string | null>(MemberRoleDialog, {
          data: { name: row.displayName, role: row.role, options: this.roleOptions() },
          autoFocus: 'first-tabbable',
        })
        .afterClosed(),
    );
    if (chosen) await this.setRole(companyId, row, chosen, row.role);
  }

  /**
   * Said once done, naming the role now held; « Annuler » puts the one before back. An owner stepping down is offered
   * no « Annuler »: putting it back would ask of their new role what it no longer grants.
   */
  private async setRole(
    companyId: string,
    row: MemberRow,
    role: string,
    before: string,
  ): Promise<void> {
    if (!(await this.members.changeRole(companyId, row.userId, role))) {
      this.saidOnceLeft();
      return;
    }
    const said = { name: row.displayName, role: this.roleName(role) };
    if (row.userId === this.auth.me()?.user.id) {
      this.feedback.effect('members.role_changed', said, 'corrigeable');
      return;
    }
    this.feedback.effect('members.role_changed', said, 'corrigeable', {
      key: 'members.undo',
      run: () => void this.setRole(companyId, row, before, role),
    });
  }

  private roleName(name: string): string {
    const role = this.roles().find((each) => each.name === name);
    return wordsOf(this.translate, role === undefined ? roleWords(name) : roleLabel(role));
  }

  protected async withdraw(row: MemberRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || row.invitationId === null) return;
    if (await this.members.withdraw(companyId, row.invitationId)) {
      const said = { email: row.email };
      if (this.roleGone(row)) {
        this.feedback.effect('members.withdrawn', said, 'corrigeable');
        return;
      }
      this.feedback.effect('members.withdrawn', said, 'corrigeable', {
        key: 'members.undo',
        run: () => void this.resend(row),
      });
    }
  }

  /** Said once done, naming who lost access as the question did; a refusal is said by the error line instead. */
  protected async remove(row: MemberRow): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId && (await this.members.remove(companyId, row.userId))) {
      this.feedback.effect('members.removed', { name: row.displayName }, 'corrigeable');
    }
  }
}
