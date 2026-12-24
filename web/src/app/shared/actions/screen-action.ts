// SPDX-License-Identifier: AGPL-3.0-or-later

import type { DialogSubject } from '../documents/dialog-subject';
import type { IconName } from '../icons/icons';
import type { ActionGroup } from './record-action';

/**
 * What a screen offers, declared once (docs/SPEC.md § 7, 2026-09-16 point 7 and 2026-09-19 23:17, row 45). The
 * toolbar beside the title, the command palette, the keyboard shortcut and the "?" sheet all read this one list,
 * so an action cannot exist in one of them and be missing from another.
 *
 * `shown` and `disabled` are values rather than predicates: a screen recomputes its whole declaration when what it
 * depends on changes, so there is nothing for a reader to call. An action that cannot apply is absent; one that
 * cannot run *for now* — a save in flight — is present and refused, because a control that vanishes mid-save is a
 * control nobody can learn.
 *
 * The class of an action is DERIVED, not declared twice: an action carrying `confirm` is a confirm action, one marked
 * `undoable` asks nothing because its toast offers « Annuler » over « Récemment supprimés », and any other is plain.
 *
 * What a consequential action does to the record is its KIND (docs/SPEC.md § 7, 2026-09-25 22:17): a confirmation
 * must say it, so `ActionConfirm.kind` is required and a new confirmation cannot be written without choosing one.
 */
export interface ScreenAction {
  id: string;
  /** A translation key; also the accessible name where the control shows only an icon. */
  label: string;
  labelParams?: Record<string, string>;
  icon?: IconName;
  /** The state's next step, drawn filled. At most one action carries it. */
  primary?: boolean;
  /**
   * What E runs, whichever screen this is (docs/SPEC.md § 7, 2026-09-24 22:51): the step that moves the record on,
   * Émettre or Encaisser, never a save. Declared rather than read from `primary`, which a record page's save carries.
   * When several are offered at once, the first one declared is the one E runs.
   */
  next?: boolean;
  /**
   * Stays in the bar on a phone, drawn as its named icon, where every other frequent action but the next step folds into
   * « ⋮ »: a record page's save, without which a new document could only be left by its back link.
   */
  keep?: boolean;
  /** Where « ⋮ » lists it; the groups follow `ACTION_GROUPS`, and an action of none comes after them. */
  group?: ActionGroup;
  /** Folded into "⋮" rather than shown. Destructive actions are always folded, whatever this says. */
  rare?: boolean;
  /** Drawn as destructive, never a visible button, and asks before it runs when `confirm` is given. */
  destructive?: boolean;
  /** Taken back from the toast it ends on, so it asks nothing and says « annulable » where its kind is said. */
  undoable?: boolean;
  /** An address rather than a command: the PDF, which opens in its own tab. */
  href?: string;
  /** A `routerLink` array, for an action that navigates inside the app. */
  link?: unknown[];
  /** What it does. Exactly one of `href`, `link` and `run` is given. */
  run?: () => void;
  disabled?: boolean;
  /** Absent means shown. */
  shown?: boolean;
  /** What to ask before running it: translation keys for the question and the word on its confirming button. */
  confirm?: ActionConfirm;
  /**
   * What must be done before the question is asked, such as saving what is typed so the question can name what was
   * saved. Answering false asks nothing and runs nothing: the step said why itself.
   */
  before?: () => Promise<boolean>;
  /** The question as it stands once `before` is done, when it quotes what `before` changed; else `confirm` is asked. */
  confirmNow?: () => ActionConfirm;
  /**
   * One character, pressed with no modifier at all. It is compared against what the keyboard PRODUCED, so the same
   * declaration works on AZERTY and QWERTY; `refuseReservedShortcut` rejects a key the browser already answers.
   */
  shortcut?: string;
}

/**
 * Whether what an action did can be taken back (docs/SPEC.md § 7, 2026-09-25 22:17 and 2026-10-13 17:01): `annulable`
 * is undone from its toast; `corrigeable` is not undone but corrected afterwards, by a counter-document such as a
 * credit note; `definitif` can be neither; `definitif_a_terme` can be taken back for a while, then can be neither, as an
 * account deleted or a company closed. The same word is said on the confirmation, in the menu and on the toast.
 */
export type ActionKind = 'annulable' | 'corrigeable' | 'definitif' | 'definitif_a_terme';

export const ACTION_KINDS: readonly ActionKind[] = [
  'annulable',
  'corrigeable',
  'definitif',
  'definitif_a_terme',
];

/** The kinds drawn as danger: what cannot be taken back, now or once its delay has run. */
export function isDanger(kind: ActionKind | undefined): boolean {
  return kind === 'definitif' || kind === 'definitif_a_terme';
}

/** The icon said beside a kind's word wherever it appears, so the three are told apart at a glance. */
export const ACTION_KIND_ICONS: Readonly<Record<ActionKind, IconName>> = {
  annulable: 'undo',
  corrigeable: 'edit_note',
  definitif: 'lock',
  definitif_a_terme: 'hourglass_top',
};

/** An action's kind, from its confirmation, or annulable when its toast takes it back; any other has none. */
export function kindOf(action: {
  confirm?: ActionConfirm;
  undoable?: boolean;
}): ActionKind | undefined {
  return action.confirm?.kind ?? (action.undoable === true ? 'annulable' : undefined);
}

/**
 * The kind a screen declared for one of its actions, read so the toast after it says the word its confirmation said:
 * one declaration, never a second literal beside the call.
 */
export function kindAmong(actions: readonly ScreenAction[], id: string): ActionKind | undefined {
  const action = actions.find((each) => each.id === id);
  return action === undefined ? undefined : kindOf(action);
}

export interface ActionConfirm {
  /** What the action does to the record, said beside the question with the matching icon. */
  kind: ActionKind;
  title: string;
  message: string;
  /**
   * What the message interpolates, so the question can NAME what is about to go: asked over a row, "Supprimer
   * Zone 1 ?" says which one where a bare "Supprimer ?" leaves a person counting rows (row 106).
   */
  messageParams?: Record<string, string>;
  /** What the action is taken on, named under the title, where the message does not name it. */
  subject?: DialogSubject;
  /** What the person may want to put right first, said apart from the question, which it never refuses. */
  warning?: { readonly message: string; readonly params?: Record<string, string> };
  confirmLabel: string;
  /** The word on the button that does nothing, which is the one a person reaches for by mistake. */
  keepLabel: string;
  /**
   * What must be typed before the confirming button answers, for the heaviest actions only (§ 7 2026-10-13 16:43):
   * a word, as a translation key so each language types its own, or a name as it is, such as the company's.
   */
  typed?: TypedConfirm;
  /**
   * A text the person may add, such as the reason a suspension's mail gives: the dialog then answers with what was
   * written, empty when nothing was, rather than with true.
   */
  note?: ConfirmNote;
}

/** A free text asked beside the question: its label, what becomes of it, and the most it holds. */
export interface ConfirmNote {
  readonly label: string;
  readonly hint: string;
  readonly maxLength: number;
}

export type TypedConfirm = { readonly word: string } | { readonly name: string };
