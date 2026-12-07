// SPDX-License-Identifier: AGPL-3.0-or-later

import { buildFormGroup } from '../shared/form/form-builder';
import type { PlatformSupportRules } from './platform-types';
import { supportForm } from './support-form';

/**
 * The rules the API sends with each channel: a phone and the status page's address carry no pattern, as the API judges
 * them when they change (its numbering plans, an https address), the one rule of every phone and address a setting holds.
 */
const rules: PlatformSupportRules = {
  phone: { pattern: null, patternReason: null, maxLength: null },
  whatsapp: { pattern: null, patternReason: null, maxLength: null },
  email: { pattern: null, patternReason: null, maxLength: 254 },
  status_url: { pattern: null, patternReason: null, maxLength: null },
};

describe('« Contact du support »', () => {
  // The phone field says itself what it asks for, the local number with an example of the country picked (row 252):
  // a hint of the form's own would say again the country code the picker beside it gives.
  it('leaves the phone and WhatsApp hints to the phone field, and keeps the others', () => {
    const fields = supportForm(rules).sections[0]!.fields;
    const hint = (id: string) => fields.find((field) => field.id === id)?.hint;
    expect(hint('phone')).toBeUndefined();
    expect(hint('whatsapp')).toBeUndefined();
    expect(hint('email')).toBe('platform.support.email_hint');
    expect(hint('status_url')).toBe('platform.support.status_url_hint');
  });

  // No pattern of its own: a channel is held to the rule every phone field shares, as the API's numbering plans hold
  // it, a copied example with its marks and no-break spaces taken, signs alone refused.
  it.each(['phone', 'whatsapp'] as const)('holds the %s to the one phone rule', (channel) => {
    const control = buildFormGroup(supportForm(rules)).controls[channel]!;
    control.setValue('\u200f+216\u202f20\u202f123\u202f456');
    expect(control.errors).toBeNull();
    control.setValue('------');
    expect(control.errors?.['phone']).toEqual({ key: 'import.rejections.invalid_phone' });
  });
});
