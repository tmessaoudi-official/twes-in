// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject, Injector } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { firstWrongShown } from '../form/reveal-invalid';
import { onceDrawn } from './once-drawn';

@Component({
  selector: 'app-left',
  template: '<input class="ng-invalid" />',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
class Left {
  readonly injector = inject(Injector);
  readonly showFirst = firstWrongShown();
}

describe('onceDrawn', () => {
  it('runs once the next render is done', () => {
    const fixture = TestBed.createComponent(Left);
    const run = vi.fn();
    onceDrawn(fixture.componentInstance.injector, run);
    expect(run).not.toHaveBeenCalled();
    TestBed.tick();
    expect(run).toHaveBeenCalledOnce();
  });

  // A save answered after its page was left has no field to put the cursor in, and nothing to report as an error.
  it('does nothing for a page left meanwhile', () => {
    const fixture = TestBed.createComponent(Left);
    fixture.detectChanges();
    fixture.destroy();
    const run = vi.fn();
    expect(() => onceDrawn(fixture.componentInstance.injector, run)).not.toThrow();
    expect(() => fixture.componentInstance.showFirst()).not.toThrow();
    TestBed.tick();
    expect(run).not.toHaveBeenCalled();
  });
});
