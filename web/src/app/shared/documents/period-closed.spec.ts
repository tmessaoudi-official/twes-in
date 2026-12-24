// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { isPeriodClosed } from './period-closed';

describe('isPeriodClosed', () => {
  const refusal = (status: number, reason: string, detail = 'x') =>
    new HttpErrorResponse({
      status,
      error: { detail, violations: [{ propertyPath: 'closedPeriod', payload: { reason } }] },
    });

  it('reads the closed books from the refusal’s reason, whatever the document or the sentence', () => {
    expect(isPeriodClosed(refusal(422, 'period_closed'))).toBe(true);
    expect(isPeriodClosed(refusal(422, 'after_today', 'closedPeriod: the books are closed'))).toBe(
      false,
    );
    expect(isPeriodClosed(refusal(409, 'period_closed'))).toBe(false);
    expect(isPeriodClosed(new HttpErrorResponse({ status: 422, error: null }))).toBe(false);
    expect(isPeriodClosed(new Error('closedPeriod:'))).toBe(false);
  });
});
