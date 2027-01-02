<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\CustomFields\Infrastructure\ApiPlatform\Resource\CustomFieldResource;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\Model\CustomerGroup;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Customers\Infrastructure\ApiPlatform\Resource\ContactResource;
use App\Module\Customers\Infrastructure\ApiPlatform\Resource\CustomerGroupResource;
use App\Module\Customers\Infrastructure\ApiPlatform\Resource\CustomerOptionsResource;
use App\Module\Customers\Infrastructure\ApiPlatform\Resource\CustomerResource;
use App\ModuleRegistry\Domain\Model\ModuleState;
use App\ModuleRegistry\Infrastructure\ApiPlatform\Security\ModuleOwnership;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;

/**
 * The module registry through the API (docs/SPEC.md § 3 Modules). Customers, products, delivery notes and invoices are
 * the real modules, the last two needing the first two; the test environment also declares `fixture_ledger`, which needs
 * customers, so a dependency refusal is exercised on a module nothing else touches.
 */
final class ModulesTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
    }

    public function testAMemberSeesEveryModuleOnUntilTheCompanySwitchesOne(): void
    {
        $this->signedIn(['company.read']);

        $this->getJson($this->path());

        self::assertResponseIsSuccessful();
        self::assertSame([
            ['key' => 'accounting_export', 'labelKey' => 'modules.accounting_export', 'dependencies' => ['invoices'], 'permissions' => ['accounting.export'], 'enabled' => true],
            ['key' => 'customers', 'labelKey' => 'modules.customers', 'dependencies' => [], 'permissions' => ['customer.read', 'customer.write', 'customer.remove'], 'enabled' => true],
            ['key' => 'delivery_notes', 'labelKey' => 'modules.delivery_notes', 'dependencies' => ['customers', 'products'], 'permissions' => ['delivery_note.read', 'delivery_note.write', 'delivery_note.remove', 'delivery_note.validate'], 'enabled' => true],
            ['key' => 'expenses', 'labelKey' => 'modules.expenses', 'dependencies' => [], 'permissions' => ['expense.read', 'expense.write', 'expense.remove'], 'enabled' => true],
            ['key' => 'fixture_ledger', 'labelKey' => 'modules.fixture_ledger', 'dependencies' => ['customers'], 'permissions' => [], 'enabled' => true],
            ['key' => 'inventory', 'labelKey' => 'modules.inventory', 'dependencies' => ['products'], 'permissions' => ['stock.read', 'stock.write', 'stock.remove', 'stock.sell_short'], 'enabled' => true],
            ['key' => 'invoices', 'labelKey' => 'modules.invoices', 'dependencies' => ['customers', 'products'], 'permissions' => ['invoice.read', 'invoice.summary.read', 'invoice.write', 'invoice.remove', 'invoice.issue', 'payment.write', 'payment.remove', 'invoice.credit'], 'enabled' => true],
            ['key' => 'price_lists', 'labelKey' => 'modules.price_lists', 'dependencies' => ['customers', 'products'], 'permissions' => [], 'enabled' => true],
            ['key' => 'products', 'labelKey' => 'modules.products', 'dependencies' => [], 'permissions' => ['product.read', 'product.write', 'product.remove', 'product.cost.read'], 'enabled' => true],
            ['key' => 'purchases', 'labelKey' => 'modules.purchases', 'dependencies' => ['inventory', 'products', 'vendors'], 'permissions' => ['purchase.read', 'purchase.write', 'purchase.remove', 'purchase.receive'], 'enabled' => true],
            ['key' => 'quotes', 'labelKey' => 'modules.quotes', 'dependencies' => ['customers'], 'permissions' => ['quote.read', 'quote.write', 'quote.remove'], 'enabled' => true],
            ['key' => 'recurring', 'labelKey' => 'modules.recurring', 'dependencies' => ['invoices'], 'permissions' => [], 'enabled' => true],
            ['key' => 'recurring_expenses', 'labelKey' => 'modules.recurring_expenses', 'dependencies' => ['expenses'], 'permissions' => [], 'enabled' => true],
            ['key' => 'reports', 'labelKey' => 'modules.reports', 'dependencies' => [], 'permissions' => [], 'enabled' => true],
            ['key' => 'scanning', 'labelKey' => 'modules.scanning', 'dependencies' => ['products'], 'permissions' => [], 'enabled' => true],
            ['key' => 'vendors', 'labelKey' => 'modules.vendors', 'dependencies' => [], 'permissions' => ['vendor.read', 'vendor.write', 'vendor.remove'], 'enabled' => true],
        ], array_values(array_filter($this->jsonList(), static fn (array $row) => !isset($row['planned']))));
        $this->getJson('/api/auth/me');
        self::assertSame(['accounting_export', 'customers', 'delivery_notes', 'expenses', 'fixture_ledger', 'inventory', 'invoices', 'price_lists', 'products', 'purchases', 'quotes', 'recurring', 'recurring_expenses', 'reports', 'scanning', 'vendors'], $this->arrayAt($this->json(), 'modules'));
    }

    // docs/SPEC.md § 7, 2026-09-26 10:08 (row 150): the complete product shows, each module not built yet as planned,
    // never on, and a switch on it refused. `Me.modules` above is asserted as an exact set: a planned module read as on
    // there would light its navigation up.
    public function testThePlannedModulesAreListedOffAndCannotBeSwitched(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->getJson($this->path());

        $planned = array_values(array_filter($this->jsonList(), static fn (array $row) => isset($row['planned'])));
        self::assertSame([
            ['composites', 'later', ['products']],
            ['currencies', 'later', ['invoices']],
            ['declarations', 'v1', ['invoices']],
            ['einvoicing', 'v1', ['invoices']],
            ['guests', 'later', ['customers']],
            ['mailing', 'later', ['invoices']],
            ['menu', 'later', ['products']],
            ['portal', 'later', ['customers', 'invoices']],
            ['ratings', 'later', ['venue']],
            ['register', 'v1', ['invoices', 'products']],
            ['service', 'later', ['menu', 'register', 'venue']],
            ['venue', 'later', ['register']],
            ['whatsapp', 'v1', ['invoices']],
            ['works', 'v1', ['invoices', 'quotes']],
            ['zakat', 'later', []],
        ], \array_map(static fn (array $row) => [$row['key'], $row['planned'], $row['dependencies']], $planned));
        foreach ($planned as $row) {
            $key = $this->stringAt($row, 'key');
            self::assertSame(['modules.'.$key, [], false], [$row['labelKey'], $row['permissions'], $row['enabled']], $key);
        }

        foreach ([true, false] as $enabled) {
            $this->sendJson('PUT', $this->path('zakat'), ['enabled' => $enabled]);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertStringContainsString('zakat is not available yet', $this->stringAt($this->json(), 'detail'));
            self::assertSame(['not_available', []], $this->refusedWholeAs(), 'said apart from a module that waits on others');
        }
    }

    public function testSwitchingAModuleOffHidesItsResourcesAndKeepsItsData(): void
    {
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $group = CustomerGroup::create($this->company, 'Grossistes', null, self::heldNow());
        $this->em()->persist($group);
        $customer = Customer::create($this->company, 'CLI-0001', new CustomerProfile(CustomerKind::Individual, 'Amel'), $group, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();
        $this->signedIn(['company.read', 'company.settings', 'customer.read', 'customer.write']);
        $customerId = $customer->getId()->toRfc4122();
        $reads = [
            '/customers',
            '/customers/'.$customerId,
            '/customers/'.$customerId.'/contacts',
            '/customer-groups',
            '/customer-options',
            '/settings?chain=parties&customerGroupId='.$group->getId()->toRfc4122(),
            '/settings?chain=parties&customerId='.$customerId,
        ];
        foreach ($reads as $read) {
            $this->getJson($this->companyPath().$read);
            self::assertResponseIsSuccessful("$read before");
        }

        $this->sendJson('PUT', $this->path('delivery_notes'), ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path('accounting_export'), ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path('recurring'), ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path('invoices'), ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path('fixture_ledger'), ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path('price_lists'), ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path('quotes'), ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->path('customers'), ['enabled' => false]);

        self::assertResponseIsSuccessful();
        self::assertSame(['key' => 'customers', 'enabled' => false], array_intersect_key($this->json(), ['key' => 0, 'enabled' => 0]));
        foreach ($reads as $read) {
            $this->getJson($this->companyPath().$read);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, "$read after");
        }
        $this->postJson($this->companyPath().'/customer-groups', ['name' => 'Export', 'description' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson('/api/auth/me');
        self::assertSame(['expenses', 'inventory', 'products', 'purchases', 'recurring_expenses', 'reports', 'scanning', 'vendors'], $this->arrayAt($this->json(), 'modules'), 'products, inventory, the scanner, vendors, orders to them, the reports and expenses, recurring ones too, need no customers and stay on');
        self::assertSame(['module.disabled', 'module.disabled', 'module.disabled', 'module.disabled', 'module.disabled', 'module.disabled', 'module.disabled', 'module.disabled'], $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_type = 'module'"));

        $this->sendJson('PUT', $this->path('customers'), ['enabled' => true]);
        self::assertResponseIsSuccessful();
        $this->getJson($this->companyPath().'/customer-groups');
        self::assertResponseIsSuccessful();
        self::assertSame(['Grossistes'], array_column($this->jsonList(), 'name'), 'a module switched off keeps its data');
    }

    public function testAModuleAnEnabledModuleNeedsStaysOnAndComesBackOnlyAfterWhatItNeeds(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->sendJson('PUT', $this->path('customers'), ['enabled' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['still_needed', []], $this->refusedWholeAs());
        self::assertStringContainsString('fixture_ledger', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('delivery_notes', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('invoices', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('quotes', (string) $this->client->getResponse()->getContent());

        $this->sendJson('PUT', $this->path('fixture_ledger'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('delivery_notes'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('accounting_export'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('recurring'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('invoices'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('price_lists'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('quotes'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('customers'), ['enabled' => false]);
        self::assertResponseIsSuccessful();

        $this->sendJson('PUT', $this->path('fixture_ledger'), ['enabled' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['needs_modules', []], $this->refusedWholeAs());
        self::assertStringContainsString('needs these modules on first: customers', (string) $this->client->getResponse()->getContent());

        $this->sendJson('PUT', $this->path('customers'), ['enabled' => true]);
        $this->sendJson('PUT', $this->path('fixture_ledger'), ['enabled' => true]);
        self::assertResponseIsSuccessful();
    }

    public function testOnlyWhoMayChangeTheCompanysSettingsSwitchesAModule(): void
    {
        $this->signedIn(['company.read', 'customer.read']);

        $this->sendJson('PUT', $this->path('fixture_ledger'), ['enabled' => false]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM module_state'));
    }

    public function testAnotherCompanysModulesAreNotFound(): void
    {
        $globex = $this->createCompany('Globex');
        $this->signedIn(['*']);
        $theirs = '/api/companies/'.$globex->getId()->toRfc4122().'/modules';

        $this->getJson($theirs);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('PUT', $theirs.'/fixture_ledger', ['enabled' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnUndeclaredModuleIsNotFoundAndASwitchSaysOnOrOff(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->sendJson('PUT', $this->path('payroll'), ['enabled' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->sendJson('PUT', $this->path('fixture_ledger'), ['enabled' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('enabled', (string) $this->client->getResponse()->getContent());
        $this->sendJson('PUT', $this->path('fixture_ledger'), ['enabled' => 'no']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('enabled', (string) $this->client->getResponse()->getContent());
    }

    public function testAnAnonymousCallerIsAskedToSignInWhateverTheCompanysModules(): void
    {
        $this->em()->persist(ModuleState::of($this->company, 'customers', false, self::heldNow()));
        $this->em()->flush();

        $this->getJson($this->companyPath().'/customers');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->sendJson('PUT', $this->path('customers'), ['enabled' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testEveryResourceUnderAModuleDirectoryBelongsToThatModule(): void
    {
        $ownership = static::getContainer()->get(ModuleOwnership::class);

        foreach ([CustomerResource::class, CustomerGroupResource::class, ContactResource::class, CustomerOptionsResource::class] as $resource) {
            self::assertSame('customers', $ownership->ownerOf($resource), $resource);
        }
        foreach ([
            \App\Module\Products\Infrastructure\ApiPlatform\Resource\ProductResource::class,
            \App\Module\Products\Infrastructure\ApiPlatform\Resource\ProductCategoryResource::class,
            \App\Module\Products\Infrastructure\ApiPlatform\Resource\ProductOptionsResource::class,
        ] as $resource) {
            self::assertSame('products', $ownership->ownerOf($resource), $resource);
        }
        self::assertNull($ownership->ownerOf(CustomFieldResource::class), 'the core belongs to no module');
        $directories = glob(\dirname(__DIR__, 2).'/src/Module/*', \GLOB_ONLYDIR) ?: [];
        self::assertNotEmpty($directories);
        foreach ($directories as $directory) {
            self::assertNotNull($ownership->ownerOf('App\\Module\\'.basename($directory).'\\Infrastructure\\ApiPlatform\\SomeResource'), basename($directory).' declares its module');
        }
    }

    public function testSwitchingProductsOffHidesProductsCategoriesAndTheirOptions(): void
    {
        $this->signedIn(['company.read', 'company.settings', 'product.read', 'product.write']);
        $this->postJson($this->companyPath().'/product-categories', ['name' => 'Matériel']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $categorySettings = '/settings?chain=articles&productCategoryId='.$this->stringAt($this->json(), 'id');
        $this->getJson($this->companyPath().$categorySettings);
        self::assertResponseIsSuccessful();

        $this->sendJson('PUT', $this->path('products'), ['enabled' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'delivery notes need products');
        $this->sendJson('PUT', $this->path('delivery_notes'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('accounting_export'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('recurring'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('invoices'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('products'), ['enabled' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'inventory needs products');
        $this->sendJson('PUT', $this->path('inventory'), ['enabled' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'orders to vendors need the stock');
        $this->sendJson('PUT', $this->path('purchases'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('inventory'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('price_lists'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('products'), ['enabled' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'the scanner needs products');
        $this->sendJson('PUT', $this->path('scanning'), ['enabled' => false]);
        $this->sendJson('PUT', $this->path('products'), ['enabled' => false]);
        self::assertResponseIsSuccessful();

        foreach (['/products', '/product-categories', '/product-options', $categorySettings] as $hidden) {
            $this->getJson($this->companyPath().$hidden);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $hidden);
        }
        $this->postJson($this->companyPath().'/product-categories', ['name' => 'Logiciel']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson('/api/auth/me');
        self::assertSame(['customers', 'expenses', 'fixture_ledger', 'quotes', 'recurring_expenses', 'reports', 'vendors'], $this->arrayAt($this->json(), 'modules'), 'quotes need no products: a line may be written by hand');

        $this->sendJson('PUT', $this->path('products'), ['enabled' => true]);
        $this->getJson($this->companyPath().'/product-categories');
        self::assertSame(['Matériel'], array_column($this->jsonList(), 'name'), 'the data was kept');
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function path(?string $key = null): string
    {
        return $this->companyPath().'/modules'.(null === $key ? '' : '/'.$key);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('admin@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('admin@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }
}
