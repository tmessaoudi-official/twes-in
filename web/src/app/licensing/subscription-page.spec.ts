// SPDX-License-Identifier: AGPL-3.0-or-later

import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MatDialog } from '@angular/material/dialog';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Feedback } from '../shared/feedback/feedback';
import { provideQuietFeedback, RecordedFeedback } from '../shared/testing/feedback';
import { LiveChanges } from '../shared/realtime/live-changes';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { ConfirmDialog } from '../shared/ui/confirm-dialog';
import { SubscriptionFacade } from './subscription-facade';
import { SubscriptionPage } from './subscription-page';
import type { PaymentRow, SubscriptionError, SubscriptionView } from './subscription-types';
import type { FieldRefusal } from '../shared/form/field-refusals';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      licensing: {
        title: 'Abonnement',
        unmanaged: 'Aucun abonnement à régler.',
        covered_until: 'Couvert jusqu’au',
        paid_through: 'Payé jusqu’au',
        price: 'Prix',
        days_left: '{{days}} jour(s) restant(s)',
        stages: { unpaid: 'Impayé', held: 'Règlement en attente', paid: 'À jour' },
        periods: { month: '{{count}} mois' },
        errors: { already_declared: 'Un règlement est déjà en attente.' },
        payment: {
          declare: 'Déclarer un règlement',
          declared: 'Règlement déclaré.',
          waiting: 'Règlement de {{amount}} {{currency}} en attente.',
          history: 'Règlements déclarés',
          none: 'Aucun règlement déclaré.',
          section: 'Règlement',
          submit: 'Déclarer',
          cancel: 'Annuler',
          methods: { cash: 'Espèces' },
          statuses: { declared: 'En attente', confirmed: 'Confirmé', rejected: 'Refusé' },
          decision_note: 'Réponse de la plateforme\u00a0:',
          periods_covered: 'Périodes couvertes\u00a0: {{count}}',
          fields: {
            amount: 'Montant',
            method: 'Moyen',
            paidOn: 'Date',
            reference: 'Référence',
            note: 'Précision',
          },
        },
      },
      form: { optional: 'facultatif' },
      import: {
        rejections: {
          invalid_amount: 'Attendu : un montant d’au plus {{decimals}} décimales.',
          payment_already_decided: 'Ce règlement a déjà été décidé.',
        },
      },
    });
  }
}

const confirmed: PaymentRow = {
  id: 'p0',
  amount: '600.000',
  currency: 'TND',
  method: 'cash',
  paidOn: '2026-08-16',
  reference: null,
  note: null,
  status: 'confirmed',
  declaredAt: '2026-08-16T10:00:00+00:00',
  decidedAt: '2026-08-17T10:00:00+00:00',
  decisionNote: null,
  periodsCovered: null,
};

const unpaid: SubscriptionView = {
  companyId: 'c1',
  stage: 'unpaid',
  access: 'read_only',
  coveredUntil: '2026-08-18T23:59:59+01:00',
  graceEndsAt: '2026-08-25T23:59:59+01:00',
  daysLeft: null,
  trialEndsOn: null,
  paidThrough: '2026-08-18',
  periodCount: 1,
  periodUnit: 'month',
  price: '600.000',
  currency: 'TND',
  openPayment: null,
  payments: [confirmed],
  canDeclare: true,
  canWithdraw: false,
};

describe('SubscriptionPage', () => {
  const subscription = signal<SubscriptionView | null>(unpaid);
  const managed = signal(true);
  const error = signal<SubscriptionError | null>(null);
  const readFailed = signal(false);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const facade = {
    subscription: subscription.asReadonly(),
    managed: managed.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    load: vi.fn(),
    refresh: vi.fn(async () => undefined),
    declare: vi.fn(),
    withdraw: vi.fn(),
  };
  const auth = {
    me: () => ({
      user: { id: 'u1' },
      company: { id: 'c1', name: 'Acme', currency: 'TND', timezone: 'Africa/Tunis' },
    }),
  };
  const dialog = { open: vi.fn() };
  const live = { reloadOn: vi.fn(), onReconnected: vi.fn() };
  let fixture: ComponentFixture<SubscriptionPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function open(): Promise<void> {
    fixture = TestBed.createComponent(SubscriptionPage);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  function fill(field: string, value: string): void {
    const input = q(`field-${field}`) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  }

  beforeEach(async () => {
    readFailed.set(false);
    subscription.set(unpaid);
    managed.set(true);
    error.set(null);
    refusals.set([]);
    facade.load.mockReset().mockResolvedValue(undefined);
    facade.declare.mockReset().mockResolvedValue(true);
    facade.withdraw.mockReset().mockResolvedValue(true);
    dialog.open.mockReset().mockReturnValue({ afterClosed: () => of(true) });
    live.reloadOn.mockReset();
    await TestBed.configureTestingModule({
      imports: [SubscriptionPage],
      providers: [
        ...provideQuietFeedback(),
        { provide: SubscriptionFacade, useValue: facade },
        { provide: MatDialog, useValue: dialog },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: LiveChanges, useValue: live },
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
      ],
    }).compileComponents();
  });

  it('shows where the company stands and what it declared before', async () => {
    await open();

    expect(facade.load).toHaveBeenCalledWith('c1');
    expect(q('subscription-stage')?.textContent).toContain('Impayé');
    expect(q('subscription-paid-through')).not.toBeNull();
    expect(q('subscription-payments')?.textContent).toContain('Confirmé');
  });

  // docs/SPEC.md § 7, 2026-09-25 11:54 (hardcoded walkthrough item 16): the page wrote its dates with Angular's own
  // 'mediumDate' and its amounts as the API sent them, where every other screen writes both as the locale does.
  it('writes its days and amounts as every other screen does', async () => {
    await open();

    expect(q('subscription-covered-until')?.textContent?.trim()).toBe('18/08/2026');
    expect(q('subscription-paid-through')?.textContent?.trim()).toBe('18/08/2026');
    expect(q('subscription-price')?.textContent).toContain('600,000 TND');
    expect(q('subscription-payments')?.textContent).toContain('600,000 TND');
    expect(q('subscription-payments')?.textContent).toContain('16/08/2026');
  });

  // The operator's answer was said only in a mail: whoever missed it, or reads the page later, never learnt why.
  it('says what the operator answered beside the payment it answers, and nothing beside the others', async () => {
    const refused: PaymentRow = {
      ...confirmed,
      id: 'p1',
      status: 'rejected',
      decisionNote: 'Rien reçu sur le compte',
    };
    subscription.set({ ...unpaid, payments: [refused, confirmed] });
    await open();

    expect(q('payment-note-p1')?.textContent).toContain('Réponse de la plateforme');
    expect(q('payment-note-p1')?.textContent).toContain('Rien reçu sur le compte');
    expect(q('payment-note-p0')).toBeNull();
  });

  it('says how many periods a confirmed payment covered, and nothing of one that covered none', async () => {
    const taken: PaymentRow = { ...confirmed, id: 'p2', periodsCovered: 6 };
    subscription.set({ ...unpaid, payments: [taken, confirmed] });
    await open();

    expect(q('payment-periods-p2')?.textContent?.trim()).toBe('Périodes couvertes\u00a0: 6');
    expect(q('payment-periods-p0')).toBeNull();
  });

  it('declares a payment in the subscription’s own currency, never one that was typed', async () => {
    await open();

    q('subscription-declare')!.click();
    fixture.detectChanges();
    fill('amount', '600.000');
    fill('paidOn', '2026-09-16');
    // A payment typed and not declared holds the page until it is.
    expect(TestBed.inject(UnsavedChanges).count()).toBe(2);
    q('payment-submit')!.click();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);

    expect(facade.declare).toHaveBeenCalledWith('c1', {
      amount: '600.000',
      currency: 'TND',
      method: 'cash',
      paidOn: '2026-09-16',
      reference: null,
      note: null,
    });
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
      { kind: 'success', key: 'licensing.payment.declared', params: undefined },
    ]);
  });

  it('keeps what is typed while a payment is on its way, unsaved, once it is declared', async () => {
    let answered: (taken: boolean) => void = () => undefined;
    facade.declare.mockImplementation(() => new Promise<boolean>((done) => (answered = done)));
    await open();
    q('subscription-declare')!.click();
    fixture.detectChanges();
    fill('amount', '600.000');
    q('payment-submit')!.click();
    await vi.waitFor(() => expect(facade.declare).toHaveBeenCalledOnce());
    fill('amount', '700.000');

    answered(true);
    await fixture.whenStable();
    fixture.detectChanges();

    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
      { kind: 'success', key: 'licensing.payment.declared', params: undefined },
    ]);
    expect(fixture.nativeElement.querySelector('[id$="amount"], input')).not.toBeNull();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(1);
  });

  // A declaration the API refused on a field said only « ne peut pas être enregistré tel quel » above the form.
  it('says a refused field under it and keeps the form open with what was typed', async () => {
    facade.declare.mockImplementation(async () => {
      error.set('invalid');
      refusals.set([{ field: 'amount', reason: 'invalid_amount', params: { decimals: 3 } }]);
      return false;
    });
    await open();

    q('subscription-declare')!.click();
    fixture.detectChanges();
    fill('amount', '600.000');
    q('payment-submit')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(q('field-error-amount')?.textContent).toContain('au plus 3 décimales');
    expect((q('field-amount') as HTMLInputElement).value).toBe('600.000');
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);
  });

  it('offers no form while a payment waits, and says one does', async () => {
    subscription.set({
      ...unpaid,
      stage: 'held',
      access: 'full',
      openPayment: { ...confirmed, id: 'p1', status: 'declared' },
      canDeclare: false,
    });

    await open();

    expect(q('subscription-withdraw')).toBeNull();

    expect(q('subscription-declare')).toBeNull();
    expect(q('subscription-waiting')?.textContent).toContain('600,000 TND');
  });

  describe('withdrawing the payment that waits', () => {
    beforeEach(() =>
      subscription.set({
        ...unpaid,
        stage: 'held',
        access: 'full',
        openPayment: { ...confirmed, id: 'p1', status: 'declared' },
        canDeclare: false,
        canWithdraw: true,
      }),
    );

    async function withdraw(): Promise<void> {
      await open();
      q('subscription-withdraw')?.click();
      await fixture.whenStable();
    }

    it('asks first, naming the payment, then takes it back and says so', async () => {
      await withdraw();

      expect(dialog.open).toHaveBeenCalledWith(ConfirmDialog, {
        data: expect.objectContaining({
          kind: 'corrigeable',
          message: 'licensing.payment.withdraw_message',
          messageParams: { amount: '600,000', currency: 'TND' },
        }),
      });
      expect(facade.withdraw).toHaveBeenCalledWith('c1', 'p1');
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
        expect.objectContaining({ key: 'licensing.payment.withdrawn' }),
      ]);
    });

    it('sends nothing when it is kept', async () => {
      dialog.open.mockReturnValueOnce({ afterClosed: () => of(undefined) });
      await withdraw();
      expect(facade.withdraw).not.toHaveBeenCalled();
    });

    it('says nothing done when it is refused', async () => {
      facade.withdraw.mockResolvedValue(false);
      await withdraw();
      expect(facade.withdraw).toHaveBeenCalledOnce();
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);
    });

    it('says a payment decided meanwhile was, and reads the subscription again', async () => {
      await open();
      facade.load.mockClear();
      facade.withdraw.mockResolvedValue(false);
      refusals.set([{ field: '', reason: 'payment_already_decided', params: {} }]);
      q('subscription-withdraw')?.click();
      await fixture.whenStable();

      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
        expect.objectContaining({
          kind: 'failure',
          key: 'import.rejections.payment_already_decided',
        }),
      ]);
      expect(facade.load).toHaveBeenCalledExactlyOnceWith('c1');
    });
  });

  it('says a company licensing does not manage owes nothing', async () => {
    managed.set(false);
    subscription.set(null);

    await open();

    expect(q('subscription-unmanaged')?.textContent).toContain('Aucun abonnement à régler.');
    expect(q('subscription-standing')).toBeNull();
  });

  it('names a refusal', async () => {
    error.set('already_declared');

    await open();

    expect(q('subscription-error')?.textContent).toContain('déjà en attente');
  });

  it('offers « Réessayer » only after a read failed, never under a refused save, and reads again as on opening', async () => {
    await open();
    error.set('network');
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(q('subscription-error')).not.toBeNull();
    expect(q('subscription-retry')).toBeNull();

    readFailed.set(true);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    const before = facade.load.mock.calls.length;
    q('subscription-retry')!.click();

    expect(facade.load).toHaveBeenCalledTimes(before + 1);
  });
});
