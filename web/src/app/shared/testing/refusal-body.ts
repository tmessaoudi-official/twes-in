// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The body the API refuses with, on a field or on the whole request (`''`): the violation a reader reads, beside a
 * sentence in no words it could mistake for one.
 */
export function refusalBody(field: string, reason: string | null = null) {
  return {
    detail: 'Refused.',
    violations: [{ propertyPath: field, message: 'Refused.', payload: reason && { reason } }],
  };
}
