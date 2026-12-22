// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { RoleKeyPipe, roleWords } from './role-key';

@Component({
  imports: [RoleKeyPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `{{ role() | roleKey }}`,
})
class Host {
  readonly role = input.required<string>();
}

class StaticLoader implements TranslateLoader {
  getTranslation() {
    // « import » is a branch of the texts, as it is in the application's own.
    return of({ roles: { owner: 'Owner' }, import: { title: 'Import' } });
  }
}

describe('a role’s name', () => {
  it.each(['owner', 'admin', 'member', 'clerk', 'accountant', 'support'])(
    'is translated for the shipped role %s',
    (name) => {
      expect(roleWords(name)).toEqual({ label: `roles.${name}` });
    },
  );

  it.each(['barista', 'Chef de rayon', 'vente.caisse'])(
    'is a company’s own words for its role %s',
    (name) => {
      expect(roleWords(name)).toEqual({ label: name, ownWords: true });
    },
  );

  it.each([
    ['owner', 'Owner'],
    ['Barista', 'Barista'],
    ['import', 'import'],
  ])('reads %s as « %s » in a template', async (role, read) => {
    TestBed.configureTestingModule({
      providers: [
        provideTranslateService({
          lang: 'en',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    });
    const fixture = TestBed.createComponent(Host);
    fixture.componentRef.setInput('role', role);
    await fixture.whenStable();

    expect((fixture.nativeElement as HTMLElement).textContent).toBe(read);
  });
});
