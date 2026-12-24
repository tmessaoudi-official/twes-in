// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { DialogSubjectLine, documentSubject, wordsOf, type DialogSubject } from './dialog-subject';

describe('DialogSubjectLine', () => {
  function drawn(of: DialogSubject): HTMLElement {
    const fixture = TestBed.createComponent(DialogSubjectLine);
    fixture.componentRef.setInput('of', of);
    fixture.detectChanges();
    return fixture.nativeElement;
  }

  it('names the document, each word in its own direction', () => {
    const line = drawn(['FAC-1', 'Carthage Conseil']);

    expect(line.textContent?.replace(/\s+/g, ' ').trim()).toBe('FAC-1 · Carthage Conseil');
    expect([...line.querySelectorAll('bdi')].map((word) => word.textContent)).toEqual([
      'FAC-1',
      'Carthage Conseil',
    ]);
  });

  it('draws nothing where there is nothing to name', () => {
    expect(drawn([]).textContent?.trim()).toBe('');
  });

  it('names a document by the customer it recorded, and a draft by the customer alone', () => {
    const row = { number: 'FAC-1', recordedCustomerName: 'Ancien nom', customerName: 'Nouveau' };

    expect(documentSubject(row)).toEqual(['FAC-1', 'Ancien nom']);
    expect(documentSubject({ ...row, number: null, recordedCustomerName: null })).toEqual([
      'Nouveau',
    ]);
    expect(documentSubject(null)).toEqual([]);
    expect(wordsOf('', null, undefined, 'B')).toEqual(['B']);
  });
});
