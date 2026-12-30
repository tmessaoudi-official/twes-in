// SPDX-License-Identifier: AGPL-3.0-or-later

import { FormControl } from '@angular/forms';
import { EMAIL_PATTERN, emailRule, emailTaken, emailTypo } from './email-rule';
import vectors from './email-vectors.json';

describe('the e-mail rule', () => {
  // The API's ContactRules::email reads the same list (EmailRuleTest): an address the screen takes, the API takes.
  it('is the API’s pattern, and takes and refuses the same addresses', () => {
    expect(EMAIL_PATTERN).toBe(vectors.pattern);
    for (const address of vectors.taken) expect(emailTaken(address), address).toBe(true);
    for (const address of vectors.refused) expect(emailTaken(address), address).toBe(false);
  });

  it('refuses an address whose domain has no dot, which Angular’s own validator takes', () => {
    expect(emailRule(new FormControl('compta@exemple'))).toEqual({ email: true });
    expect(emailRule(new FormControl('  compta@exemple.tn '))).toBeNull();
    expect(emailRule(new FormControl(''))).toBeNull();
  });
});

describe('emailTypo', () => {
  it('offers the common domain a slip of a key most likely meant', () => {
    expect(emailTypo('ali@gmial.com')).toBe('ali@gmail.com');
    expect(emailTypo('ali@gmail.con')).toBe('ali@gmail.com');
    expect(emailTypo('ali@hotmial.fr')).toBe('ali@hotmail.fr');
    expect(emailTypo('ali@topnet.com')).toBeNull();
    expect(emailTypo('Ali.Ben@Yahooo.fr')).toBe('Ali.Ben@yahoo.fr');
  });

  it('leaves a provider of another country alone, whose ending no slip of a key writes', () => {
    expect(emailTypo('ali@orange.tn')).toBeNull();
    expect(emailTypo('ali@hotmail.it')).toBeNull();
    expect(emailTypo('ali@outlook.es')).toBeNull();
    for (const domain of [
      'yahoo.ca',
      'yahoo.ro',
      'hotmail.ch',
      'hotmail.no',
      'outlook.cl',
      'outlook.cz',
      'icloud.ch',
    ])
      expect(emailTypo(`ali@${domain}`), domain).toBeNull();
    // Its letters swapped, or one of them wrong, is the slip it was.
    expect(emailTypo('ali@hotmail.rf')).toBe('ali@hotmail.fr');
    expect(emailTypo('ali@outlook.ft')).toBe('ali@outlook.fr');
    expect(emailTypo('ali@ornage.tn')).toBe('ali@orange.tn');
  });

  it('still reads a « .com » one letter short as the slip it is', () => {
    expect(emailTypo('ali@yahoo.co')).toBe('ali@yahoo.com');
    expect(emailTypo('ali@hotmail.cm')).toBe('ali@hotmail.com');
    expect(emailTypo('ali@outlook.om')).toBe('ali@outlook.com');
  });

  it('leaves alone a provider that exists one or two letters away from a common one', () => {
    for (const domain of ['tunet.tn', 'mail.com', 'email.com', 'ymail.com'])
      expect(emailTypo(`ali@${domain}`), domain).toBeNull();
  });

  it('offers nothing for a common domain, another domain, or what is no address yet', () => {
    expect(emailTypo('ali@gmail.com')).toBeNull();
    expect(emailTypo('compta@quincaillerie-sfax.tn')).toBeNull();
    expect(emailTypo('ali@gmial')).toBeNull();
    expect(emailTypo('gmial.com')).toBeNull();
  });
});
