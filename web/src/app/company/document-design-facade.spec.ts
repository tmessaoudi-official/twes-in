// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { SessionData } from '../shared/session/session-data';
import { SessionLeft } from '../shared/session/session-left';
import { DocumentDesignApi, PreviewRefused } from './document-design-api';
import { DocumentDesignFacade } from './document-design-facade';
import type { DocumentDesign } from './document-design-types';

const DESIGN: DocumentDesign = {
  layout: 'classic',
  accent: '#1f2328',
  logoWidth: null,
  logoHeight: null,
  logoKeepsProportions: true,
  watermarkIntensity: 'normal',
  watermarkCopies: '1',
  watermarkSpread: 'grouped',
  watermarkTurn: '30',
};

describe('DocumentDesignFacade', () => {
  const answers: {
    design: DocumentDesign;
    settle: (picture: string) => void;
    refuse: (e: unknown) => void;
  }[] = [];
  const api = {
    preview: vi.fn(
      (_companyId: string, design: DocumentDesign) =>
        new Promise<string>((settle, refuse) => answers.push({ design, settle, refuse })),
    ),
    logoRatio: vi.fn(async (): Promise<number | null> => 3),
  };
  let facade: DocumentDesignFacade;

  beforeEach(() => {
    answers.length = 0;
    TestBed.configureTestingModule({ providers: [{ provide: DocumentDesignApi, useValue: api }] });
    facade = TestBed.inject(DocumentDesignFacade);
  });

  it('shows the picture of the design asked for last, whatever order the answers come in', async () => {
    const first = facade.preview('c1', DESIGN);
    const second = facade.preview('c1', {
      layout: 'modern',
      accent: '#1f6feb',
      logoWidth: null,
      logoHeight: null,
      logoKeepsProportions: true,
      watermarkIntensity: 'normal',
      watermarkCopies: '1',
      watermarkSpread: 'grouped',
      watermarkTurn: '30',
    });
    expect(facade.state()).toBe('loading');

    answers[1]!.settle('data:modern');
    await second;
    answers[0]!.settle('data:classic');
    await first;

    expect([facade.picture(), facade.state()]).toEqual(['data:modern', 'ready']);
  });

  it('says why there is no picture, and keeps none from an earlier design', async () => {
    const shown = facade.preview('c1', DESIGN);
    answers[0]!.settle('data:classic');
    await shown;

    const refused = facade.preview('c1', {
      layout: 'modern',
      accent: '#1f6feb',
      logoWidth: null,
      logoHeight: null,
      logoKeepsProportions: true,
      watermarkIntensity: 'normal',
      watermarkCopies: '1',
      watermarkSpread: 'grouped',
      watermarkTurn: '30',
    });
    expect(facade.picture()).toBe('data:classic');
    answers[1]!.refuse(new PreviewRefused('nothing'));
    await refused;

    expect([facade.picture(), facade.state()]).toEqual([null, 'nothing']);
  });

  it('keeps the proportions last read when they cannot be read again, and forgets those of a logo taken off', async () => {
    await facade.loadLogoRatio('c1');
    expect(facade.logoRatio()).toBe(3);

    api.logoRatio.mockRejectedValueOnce(new Error('network'));
    await facade.loadLogoRatio('c1');
    expect(facade.logoRatio()).toBe(3);

    api.logoRatio.mockResolvedValueOnce(null);
    await facade.loadLogoRatio('c1');
    expect(facade.logoRatio()).toBeNull();
  });

  it('says why there is nothing to ask for, and an answer still on its way does not undo it', async () => {
    const late = facade.preview('c1', DESIGN);
    facade.without('failed');
    answers[0]!.settle('data:classic');
    await late;

    expect([facade.picture(), facade.state()]).toEqual([null, 'failed']);
  });

  it("keeps the logo's proportions once read, and none when the company has no logo", async () => {
    await facade.loadLogoRatio('c1');
    expect(api.logoRatio).toHaveBeenCalledWith('c1');
    expect(facade.logoRatio()).toBe(3);

    api.logoRatio.mockResolvedValueOnce(null as unknown as number);
    await facade.loadLogoRatio('c1');
    expect(facade.logoRatio()).toBeNull();
  });

  it('says nothing of a preview refused because the session moved', async () => {
    const asked = facade.preview('c1', DESIGN);
    answers[0]!.refuse(new SessionLeft('/api/companies/c1/document-design/preview'));
    await asked;

    expect(facade.state()).toBe('loading');
  });

  it('forgets the picture and the logo of a company the session leaves', async () => {
    const session = TestBed.inject(SessionData);
    session.heard({ user: { id: 'u1' }, company: { id: 'c1' } });
    await facade.loadLogoRatio('c1');
    const asked = facade.preview('c1', DESIGN);
    answers[0]!.settle('data:classic');
    await asked;
    expect([facade.picture(), facade.logoRatio()]).toEqual(['data:classic', 3]);

    session.heard({ user: { id: 'u1' }, company: { id: 'c2' } });

    expect([facade.picture(), facade.state(), facade.logoRatio()]).toEqual([null, 'loading', null]);
  });
});
