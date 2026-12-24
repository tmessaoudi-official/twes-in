// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { DocumentDesignApi, PreviewRefused } from './document-design-api';

describe('DocumentDesignApi', () => {
  let api: DocumentDesignApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    api = TestBed.inject(DocumentDesignApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('asks for the design as the query says it and hands back the picture as data the page may show', async () => {
    const pending = api.preview('c1', {
      layout: 'modern',
      accent: '#1f6feb',
      logoWidth: 60,
      logoHeight: 25,
      logoKeepsProportions: false,
      watermarkIntensity: 'marked',
      watermarkCopies: '6',
      watermarkSpread: 'spread',
      watermarkTurn: '45',
    });
    const request = http.expectOne((req) => req.url === '/api/companies/c1/invoice-design-preview');
    const params = request.request.params;
    expect(
      [
        'layout',
        'accent',
        'logoWidth',
        'logoHeight',
        'logoProportions',
        'watermarkIntensity',
        'watermarkCopies',
        'watermarkSpread',
        'watermarkTurn',
      ].map((name) => params.get(name)),
    ).toEqual(['modern', '#1f6feb', '60', '25', 'free', 'marked', '6', 'spread', '45']);
    expect(request.request.responseType).toBe('blob');
    request.flush(new Blob(['PNG'], { type: 'image/png' }));

    expect(await pending).toBe(`data:image/png;base64,${btoa('PNG')}`);
  });

  it('names why there is no picture: no invoice yet, invoices not readable, an answer by its code, no server', async () => {
    const cases: readonly (readonly [number, PreviewRefused['state'], unknown?])[] = [
      [404, 'nothing'],
      [403, 'forbidden'],
      [422, 'failed'],
      [500, { unknown: '500' }],
      // A 503 naming nothing is a gateway's for an API restarting: the network's rule.
      [503, 'network'],
      [0, 'network'],
      // The API's own 503 naming its renderer: the preview could not be prepared, never the server out of reach.
      [
        503,
        'failed',
        { violations: [{ propertyPath: '', payload: { reason: 'renderer_unavailable' } }] },
      ],
    ];
    for (const [status, state, body] of cases) {
      const pending = api.preview('c1', {
        layout: 'classic',
        accent: '#1f2328',
        logoWidth: null,
        logoHeight: null,
        logoKeepsProportions: true,
        watermarkIntensity: 'normal',
        watermarkCopies: '1',
        watermarkSpread: 'grouped',
        watermarkTurn: '30',
      });
      http
        // A room not read yet is left to the API, which takes the company's own.
        .expectOne(
          (req) =>
            req.url === '/api/companies/c1/invoice-design-preview' &&
            !req.params.has('logoWidth') &&
            !req.params.has('logoHeight'),
        )
        .flush(new Blob(body === undefined ? [] : [JSON.stringify(body)]), {
          status,
          statusText: 'Refused',
        });
      await expect(pending).rejects.toEqual(new PreviewRefused(state));
    }
  });

  it("reads the logo's own proportions, width over height, and says null when there is no logo", async () => {
    vi.stubGlobal(
      'createImageBitmap',
      vi.fn(async () => ({ width: 900, height: 300, close: vi.fn() })),
    );
    const read = api.logoRatio('c1');
    http.expectOne('/api/companies/c1/logo').flush(new Blob(['PNG'], { type: 'image/png' }));
    expect(await read).toBe(3);

    const none = api.logoRatio('c1');
    http
      .expectOne('/api/companies/c1/logo')
      .flush(new Blob([]), { status: 404, statusText: 'Not Found' });
    expect(await none).toBeNull();
    vi.unstubAllGlobals();
  });

  it('tells a logo the network kept from us from a company with none', async () => {
    const lost = api.logoRatio('c1');
    http.expectOne('/api/companies/c1/logo').error(new ProgressEvent('error'));
    await expect(lost).rejects.toBeInstanceOf(HttpErrorResponse);
  });
});
