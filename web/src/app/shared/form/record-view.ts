// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { TranslatePipe } from '@ngx-translate/core';
import { AmountPipe, DayPipe } from '../i18n/format-pipes';
import { fieldApplies } from './form-visibility';
import { type Words, WordsPipe } from '../i18n/words/words';
import type { FieldKind, FieldOption, FormDescriptor, FormValues } from './form-types';

interface ShownField {
  id: string;
  label: string;
  labelParams?: Record<string, string>;
  ownWords?: boolean;
  /** How to read it: the kind decides, and the pipes already tested do the reading. */
  kind: FieldKind;
  value: string;
  /** What a choice or a multiselect's choices are called. */
  parts: readonly Words[];
  span: 1 | 2;
}

/** A value only the screen knows, read first inside one section: an issued invoice's customer, by name. */
export interface RecordLead {
  /** The id of the section it opens. */
  section: string;
  /** A translation key. */
  label: string;
  value: string;
  /** Names the value; its label is `<testId>-label`. */
  testId: string;
}

interface ShownSection {
  id: string;
  title: string;
  fields: ShownField[];
}

/**
 * A locked document read rather than filled in (docs/SPEC.md § 7, 2026-09-19 23:17, design review finding 3). An
 * issued invoice was a form with every control disabled, which reads as "you may not change this" where what is
 * true is "this no longer changes" — and it kept a row of empty boxes for every field nobody filled in. This shows
 * what the document says and leaves out what it does not say.
 */
@Component({
  selector: 'app-record-view',
  imports: [TranslatePipe, AmountPipe, DayPipe, WordsPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  styleUrl: './record-view.scss',
  template: `
    <div class="flex flex-col gap-6" [attr.data-testid]="testId()">
      @for (section of sections(); track section.id) {
        <div class="flex flex-col gap-2" [attr.data-section]="section.id">
          <h2 class="text-section">{{ section.title | translate }}</h2>
          <dl class="twes-record-pairs grid gap-x-6 gap-y-2">
            @if (lead(); as lead) {
              @if (lead.section === section.id) {
                <div class="twes-record-pair-wide">
                  <dt
                    class="text-sm text-on-surface-variant"
                    [attr.data-testid]="lead.testId + '-label'"
                  >
                    {{ lead.label | translate }}
                  </dt>
                  <dd class="break-words" [attr.data-testid]="lead.testId">
                    <bdi>{{ lead.value }}</bdi>
                  </dd>
                </div>
              }
            }
            @for (field of section.fields; track field.id) {
              <div [class.twes-record-pair-wide]="field.span === 2">
                <dt
                  class="text-sm text-on-surface-variant"
                  [attr.data-testid]="'view-label-' + field.id"
                >
                  <bdi>{{ field | words }}</bdi>
                </dt>
                <dd class="whitespace-pre-line break-words" [attr.data-testid]="'view-' + field.id">
                  @switch (field.kind) {
                    @case ('date') {
                      {{ field.value | day }}
                    }
                    @case ('decimal') {
                      {{ field.value | amount: null }}
                    }
                    @case ('multiselect') {
                      @for (part of field.parts; track part; let last = $last) {
                        <bdi>{{ part | words }}</bdi>{{ last ? '' : ',' }}
                      }
                    }
                    @case ('checkbox') {
                      {{ field.value | translate }}
                    }
                    @case ('select') {
                      @for (part of field.parts; track part) {
                        <bdi>{{ part | words }}</bdi>
                      }
                    }
                    @default {
                      <bdi>{{ field.value }}</bdi>
                    }
                  }
                </dd>
              </div>
            }
          </dl>
        </div>
      } @empty {
        <p class="text-on-surface-variant" [attr.data-testid]="testId() + '-empty'">
          {{ emptyKey() | translate }}
        </p>
      }
    </div>
  `,
})
export class RecordView {
  readonly descriptor = input.required<FormDescriptor>();
  readonly values = input.required<FormValues>();
  readonly testId = input('record-view');
  /** What to say when the document filled none of these fields in; a translation key. */
  readonly emptyKey = input('form.nothing_filled');
  /** How a `pick` field's chosen record reads, which only the screen knows: a customer's name, not its id. */
  readonly picked = input<Record<string, string>>({});
  /** What the screen reads first inside one of the sections, kept even where that section says nothing else. */
  readonly lead = input<RecordLead | null>(null);

  /** Only what the document says: a section whose every field is empty is left out with them. */
  protected readonly sections = computed<ShownSection[]>(() => {
    const values = this.values();
    return this.descriptor()
      .sections.map((section) => ({
        id: section.id,
        title: section.title,
        fields: section.fields
          .filter((field) => fieldApplies(field, values))
          .map((field) => ({
            id: field.id,
            label: field.label,
            labelParams: field.labelParams,
            ownWords: field.ownWords,
            kind: field.kind,
            value: this.shown(field.id, field.kind, values[field.id], field.options),
            parts: this.chosen(field.kind, values[field.id], field.options),
            span: field.span ?? 1,
          }))
          .filter((field) => field.value !== ''),
      }))
      .filter((section) => section.fields.length > 0 || section.id === this.lead()?.section);
  });

  /** The option of a choice, or those of a multiselect in the order the field offers them; none for another kind. */
  private chosen(
    kind: FieldKind,
    value: unknown,
    options: readonly FieldOption[] = [],
  ): readonly Words[] {
    if (kind === 'select') {
      const option = options.find((each) => each.value === String(value));
      return option === undefined ? [{ label: String(value), ownWords: true }] : [option];
    }
    if (kind !== 'multiselect' || !Array.isArray(value)) return [];
    const held = new Set(value.map(String));
    return options.filter((option) => held.has(option.value));
  }

  /** The text to read, or '' for what the document does not say; a tick's is a translation key. */
  private shown(
    id: string,
    kind: FieldKind,
    value: unknown,
    options?: readonly FieldOption[],
  ): string {
    // A box left unticked is an answer, not a blank — but a field this document has no value for at all is.
    if (kind === 'checkbox' && typeof value === 'boolean') return value ? 'form.yes' : 'form.no';
    if (value === null || value === undefined || value === '') return '';
    if (kind === 'multiselect') {
      return this.chosen(kind, value, options)
        .map((option) => option.label)
        .join(',');
    }
    if (kind === 'pick') return this.picked()[id] ?? String(value);
    return String(value);
  }
}
