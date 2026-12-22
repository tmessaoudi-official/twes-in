// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import type { ProviderToken, Signal, Type } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { AuthFacade } from './auth/auth-facade';
import { CompanyApi } from './company/company-api';
import { CustomFieldsFacade } from './company/custom-fields-facade';
import { EstablishmentsFacade } from './company/establishments-facade';
import { MembersFacade } from './company/members-facade';
import { ModulesApi } from './company/modules-api';
import { ModulesFacade } from './company/modules-facade';
import { RolesApi } from './company/roles-api';
import { RolesFacade } from './company/roles-facade';
import { CustomersApi } from './customers/customers-api';
import { CustomersFacade } from './customers/customers-facade';
import { PartySettings } from './customers/party-settings-facade';
import { ExpensesApi } from './expenses/expenses-api';
import { ExpensesFacade } from './expenses/expenses-facade';
import { FiscalApi } from './fiscal/fiscal-api';
import { FiscalFacade } from './fiscal/fiscal-facade';
import { InventoryApi } from './inventory/inventory-api';
import { InventoryFacade } from './inventory/inventory-facade';
import { InstrumentsApi } from './invoices/instruments/instruments-api';
import { InstrumentsFacade } from './invoices/instruments/instruments-facade';
import { InvoicesApi } from './invoices/invoices-api';
import { InvoicesFacade } from './invoices/invoices-facade';
import { SubscriptionApi } from './licensing/subscription-api';
import { SubscriptionFacade } from './licensing/subscription-facade';
import { PlatformApi } from './platform/platform-api';
import { PlatformFacade } from './platform/platform-facade';
import { PlatformLegalApi } from './platform/platform-legal-api';
import { PlatformLegalFacade } from './platform/platform-legal-facade';
import { PriceListsApi } from './price-lists/price-lists-api';
import { PriceListsFacade } from './price-lists/price-lists-facade';
import { ArticleSettings } from './products/articles/article-settings-facade';
import { ProductHomes } from './products/homes/product-homes-facade';
import { ProductReorderPoints } from './products/homes/product-reorder-points-facade';
import { ProductPhotosApi } from './products/photos/product-photos-api';
import { ProductPhotos } from './products/photos/product-photos-facade';
import { ProductsApi } from './products/products-api';
import { ProductsFacade } from './products/products-facade';
import { QuotesApi } from './quotes/quotes-api';
import { QuotesFacade } from './quotes/quotes-facade';
import { CompanySettings } from './settings/company-settings-facade';
import { CustomFieldsApi } from './shared/custom-fields/custom-fields-api';
import { Feedback } from './shared/feedback/feedback';
import { Session } from './shared/session/session';
import { SettingsApi } from './shared/settings/settings-api';
import { SettingsFacade } from './shared/settings/settings-facade';

/**
 * A write ends at the write (`RequestState`): once the API kept it, it is said kept, whatever the read that follows it
 * answers, and that read's failure is said as a read's, which « Réessayer » answers. Said as refused instead, a payment
 * already recorded, a file already attached or a contact already added is sent a second time by whoever believes it.
 */

/** What any facade says of its requests, under whichever name it says a failed read. */
interface Says {
  readonly busy: Signal<boolean>;
  readonly readFailed?: Signal<boolean>;
  readonly failed?: Signal<unknown>;
}

interface Kept<F> {
  readonly name: string;
  readonly facade: Type<F>;
  /** The adapters it talks through: each write named here is kept, and every other call finds no server. */
  readonly api: readonly ProviderToken<unknown>[];
  readonly keeps: Readonly<Record<string, unknown>>;
  readonly write: (facade: F) => Promise<unknown>;
}

const kept = <F extends Says>(one: Kept<F>): Kept<Says> => one as unknown as Kept<Says>;
const lost = () => Promise.reject(new HttpErrorResponse({ status: 0 }));

/** An adapter whose named writes are kept, and whose every other call finds no server. */
function adapter(keeps: Readonly<Record<string, unknown>>): object {
  return new Proxy(
    {},
    {
      get: (_, name) => {
        // What a promise or the injector asks of any object is not one of the adapter's calls.
        if (typeof name !== 'string' || name === 'then' || name.startsWith('ng')) return undefined;
        return name in keeps ? () => Promise.resolve(keeps[name]) : lost;
      },
    },
  );
}

/** An input only the double receives: what it holds is not what these cases ask about. */
const any = {} as never;
const file = new File(['x'], 'signed.pdf');

const WRITES: readonly Kept<Says>[] = [
  kept({
    name: 'an invitation',
    facade: MembersFacade,
    api: [CompanyApi],
    keeps: { addMember: { id: 'm1' } },
    write: (facade) => facade.add('c1', 'a@b.tn', 'member'),
  }),
  kept({
    name: 'a member’s role',
    facade: MembersFacade,
    api: [CompanyApi],
    keeps: { changeMemberRole: undefined },
    write: (facade) => facade.changeRole('c1', 'u1', 'member'),
  }),
  kept({
    name: 'an establishment',
    facade: EstablishmentsFacade,
    api: [CompanyApi],
    keeps: { createEstablishment: any },
    write: (facade) => facade.createEstablishment('c1', any),
  }),
  kept({
    name: 'a numbering series',
    facade: EstablishmentsFacade,
    api: [CompanyApi],
    keeps: { reviseNumberingSeries: any },
    write: (facade) => facade.reviseSeries('c1', 's1', any, 1),
  }),
  kept({
    name: 'a custom field',
    facade: CustomFieldsFacade,
    api: [CustomFieldsApi],
    keeps: { create: any },
    write: (facade) => facade.create('c1', any),
  }),
  kept({
    name: 'a module switched',
    facade: ModulesFacade,
    api: [ModulesApi],
    keeps: { switch: undefined },
    write: (facade) => facade.switch('c1', 'quotes', true),
  }),
  kept({
    name: 'a role',
    facade: RolesFacade,
    api: [RolesApi],
    keeps: { create: undefined },
    write: (facade) => facade.create('c1', 'Vendeur', []),
  }),
  kept({
    name: 'a company’s settings',
    facade: CompanySettings,
    api: [SettingsApi],
    keeps: { changeAll: undefined },
    write: (facade) => facade.save('c1', []),
  }),
  kept({
    name: 'a customer’s settings',
    facade: PartySettings,
    api: [SettingsApi],
    keeps: { changeAll: undefined },
    write: (facade) => facade.save('c1', { customerId: 'k1' }, []),
  }),
  kept({
    name: 'a product’s settings',
    facade: ArticleSettings,
    api: [SettingsApi],
    keeps: { changeAll: undefined },
    write: (facade) => facade.save('c1', { productId: 'p1' }, []),
  }),
  kept({
    name: 'a customer group',
    facade: CustomersFacade,
    api: [CustomersApi, CustomFieldsApi],
    keeps: { createGroup: any },
    write: (facade) => facade.createGroup('c1', any),
  }),
  kept({
    name: 'a contact',
    facade: CustomersFacade,
    api: [CustomersApi, CustomFieldsApi],
    keeps: { addContact: any },
    write: (facade) => facade.addContact('c1', 'k1', any),
  }),
  kept({
    name: 'a tax',
    facade: FiscalFacade,
    api: [FiscalApi],
    keeps: { createTaxComponent: any },
    write: (facade) => facade.createTax('c1', any),
  }),
  kept({
    name: 'a unit',
    facade: FiscalFacade,
    api: [FiscalApi],
    keeps: { reviseUnit: any },
    write: (facade) => facade.reviseUnit('c1', 'u1', any, 1),
  }),
  kept({
    name: 'a price list',
    facade: PriceListsFacade,
    api: [PriceListsApi, ProductsApi, CustomersApi],
    keeps: { create: any },
    write: (facade) => facade.create('c1', any),
  }),
  kept({
    name: 'a product category',
    facade: ProductsFacade,
    api: [ProductsApi, CustomFieldsApi, SettingsApi],
    keeps: { createCategory: any },
    write: (facade) => facade.createCategory('c1', any),
  }),
  kept({
    name: 'a product’s homes',
    facade: ProductHomes,
    api: [ProductsApi, InventoryApi, CustomFieldsApi, SettingsApi],
    keeps: { replaceHomes: 2 },
    write: async (facade) =>
      (await facade.remove('c1', 'p1', { establishmentId: 'e1', locationId: 'l1' } as never, 1)) ===
      'saved',
  }),
  kept({
    name: 'a reorder point',
    facade: ProductReorderPoints,
    api: [ProductsApi, CustomFieldsApi, SettingsApi],
    keeps: { setReorderPoint: 2 },
    write: async (facade) => (await facade.set('c1', 'p1', 'e1', '5', 1)) === 'saved',
  }),
  kept({
    name: 'a product’s photo',
    facade: ProductPhotos,
    api: [ProductPhotosApi],
    keeps: { add: any },
    write: (facade) => facade.add('c1', 'p1', file),
  }),
  kept({
    name: 'an expense’s file',
    facade: ExpensesFacade,
    api: [ExpensesApi],
    keeps: { attach: undefined },
    write: (facade) => facade.attach('c1', 'e1', file),
  }),
  kept({
    name: 'an expense’s file taken off',
    facade: ExpensesFacade,
    api: [ExpensesApi],
    keeps: { detach: undefined },
    write: (facade) => facade.detach('c1', 'e1', 'a1'),
  }),
  kept({
    name: 'an expense category',
    facade: ExpensesFacade,
    api: [ExpensesApi],
    keeps: { createCategory: any },
    write: (facade) => facade.createCategory('c1', any),
  }),
  kept({
    name: 'a quote’s file',
    facade: QuotesFacade,
    api: [QuotesApi],
    keeps: { attach: undefined },
    write: (facade) => facade.attach('c1', 'q1', file),
  }),
  kept({
    name: 'a quote’s file taken off',
    facade: QuotesFacade,
    api: [QuotesApi],
    keeps: { detach: undefined },
    write: (facade) => facade.detach('c1', 'q1', 'a1'),
  }),
  kept({
    name: 'a payment',
    facade: InvoicesFacade,
    api: [InvoicesApi],
    keeps: { recordPayment: undefined },
    write: async (facade) => 'kept' in ((await facade.recordPayment('c1', 'i1', any)) ?? {}),
  }),
  kept({
    name: 'an overpayment',
    facade: InvoicesFacade,
    api: [InvoicesApi],
    keeps: { overpay: undefined },
    write: async (facade) => 'kept' in ((await facade.overpay('c1', 'i1', any)) ?? {}),
  }),
  kept({
    name: 'a customer’s credit applied',
    facade: InvoicesFacade,
    api: [InvoicesApi],
    keeps: { applyCredit: undefined },
    write: (facade) => facade.applyCredit('c1', 'i1'),
  }),
  kept({
    name: 'a payment taken off',
    facade: InvoicesFacade,
    api: [InvoicesApi],
    keeps: { deletePayment: undefined },
    write: (facade) => facade.deletePayment('c1', 'i1', 'p1'),
  }),
  kept({
    name: 'a cheque received',
    facade: InstrumentsFacade,
    api: [InstrumentsApi],
    keeps: { receive: any },
    write: async (facade) => 'kept' in ((await facade.receive('c1', 'i1', any)) ?? {}),
  }),
  kept({
    name: 'a cheque cashed',
    facade: InstrumentsFacade,
    api: [InstrumentsApi],
    keeps: { advance: any },
    write: (facade) => facade.advance('c1', 'i1', 'n1', 'cash'),
  }),
  kept({
    name: 'a subscription payment declared',
    facade: SubscriptionFacade,
    api: [SubscriptionApi],
    keeps: { declare: undefined },
    write: (facade) => facade.declare('c1', any),
  }),
  kept({
    name: 'a subscription payment confirmed',
    facade: SubscriptionFacade,
    api: [SubscriptionApi],
    keeps: { confirm: undefined },
    write: (facade) => facade.confirm('d1', 1, null),
  }),
  kept({
    name: 'the platform’s settings',
    facade: PlatformFacade,
    api: [PlatformApi],
    keeps: { saveSettings: undefined },
    write: (facade) => facade.saveDelays({}),
  }),
  kept({
    name: 'an owner invited by the platform',
    facade: PlatformFacade,
    api: [PlatformApi],
    keeps: { inviteOwner: undefined },
    write: (facade) => facade.inviteOwner('c1', 'a@b.tn'),
  }),
  kept({
    name: 'a company approved',
    facade: PlatformFacade,
    api: [PlatformApi],
    keeps: { approve: undefined },
    write: (facade) => facade.approve('c1'),
  }),
  kept({
    name: 'the publisher’s identity',
    facade: PlatformLegalFacade,
    api: [PlatformLegalApi],
    keeps: { saveIdentity: 'saved' },
    write: async (facade) => (await facade.saveIdentity({})) === 'saved',
  }),
  kept({
    name: 'a legal text published',
    facade: PlatformLegalFacade,
    api: [PlatformLegalApi],
    keeps: { write: undefined },
    write: async (facade) => {
      await facade.open('mentions', 'fr');
      return facade.write('…');
    },
  }),
  kept({
    name: 'a legal text validated',
    facade: PlatformLegalFacade,
    api: [PlatformLegalApi],
    keeps: { validate: 'validated' },
    write: async (facade) => {
      await facade.open('mentions', 'fr');
      return (await facade.validate('v1')) === 'validated';
    },
  }),
  kept({
    name: 'a stock place',
    facade: InventoryFacade,
    api: [InventoryApi],
    keeps: { createLocation: any },
    write: (facade) => facade.createLocation('c1', any),
  }),
  kept({
    name: 'a floor',
    facade: InventoryFacade,
    api: [InventoryApi],
    keeps: { createFloor: any },
    write: (facade) => facade.createFloor('c1', any),
  }),
  kept({
    name: 'a floor’s plan',
    facade: InventoryFacade,
    api: [InventoryApi],
    keeps: { changePlan: { places: [] } },
    write: (facade) => facade.changePlan('c1', 'f1', { newPlaces: [] } as never),
  }),
  kept({
    name: 'a rectangle repeated',
    facade: InventoryFacade,
    api: [InventoryApi],
    keeps: { repeatDrawing: any },
    write: (facade) => facade.repeatDrawing('c1', 'f1', 'd1', any),
  }),
];

describe('a write the API kept', () => {
  it.each(WRITES)(
    '$name is said kept, and the read after it that fails is said as a read',
    async ({ facade: type, api, keeps, write }) => {
      TestBed.configureTestingModule({
        providers: [
          type,
          ...api.map((token) => ({ provide: token, useValue: adapter(keeps) })),
          {
            provide: AuthFacade,
            useValue: { refresh: async () => undefined, hasPermission: () => true },
          },
          { provide: Session, useExisting: AuthFacade },
          { provide: SettingsFacade, useValue: { refresh: () => undefined } },
          { provide: Feedback, useValue: {} },
        ],
      });
      const facade = TestBed.inject(type);

      expect(await write(facade)).toBeTruthy();

      expect((facade.readFailed ?? facade.failed)?.()).toBeTruthy();
      expect(facade.busy()).toBe(false);
    },
  );
});
