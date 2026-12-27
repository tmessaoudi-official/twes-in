<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Tenancy\Application\Permission\KnownPermissions;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * What a member may write is decided by the permission each write route asks the company guard, a constant in its
 * processor or controller: the wrong one compiles, passes every test of a member who holds everything, and lets a
 * reader write. The sweep walks the router as a member of the company holding every permission but one, and each write
 * route asking that one must answer as for a company that does not exist. The same member holding them all then gets
 * past the guard on every route, or the refusal read would be some other one.
 *
 * It holds what a route asks before it reads anything, a second right some ask because their act reads or writes another
 * record too included, whose refusal names it. What a route asks once it has read its record (a quote made an
 * invoice, a setting of one level, a restore from the bin) is its own test's to hold.
 */
final class WritePermissionSweepTest extends ApiTestCase
{
    use GuardSweep;

    private const string UNDER_A_COMPANY = '/api/companies/{companyId}';

    /**
     * Each permission and the write routes that ask it, below `/api/companies/{companyId}`; a route asking two is named
     * under each. Written out here and not read from the code: which right opens a write is a decision, and this is
     * where changing one is seen.
     */
    private const array ASKED = [
        'company.read' => [
            'POST /import-runs/{runId}/undo-job',
        ],
        'company.settings' => [
            'POST /close-down',
            'PUT /closing',
            'POST /custom-fields',
            'PUT /custom-fields/{fieldId}',
            'POST /data-erasures',
            'POST /data-erasures/{erasureId}/undo',
            'POST /establishments',
            'PUT /establishments/{establishmentId}',
            'DELETE /logo',
            'POST /logo',
            'POST /logo/{attachmentId}/restore',
            'PUT /modules/{moduleKey}',
            'PUT /modules/{moduleKey}/interest',
            'PUT /numbering-series/{seriesId}',
            'PUT /profile',
            'POST /reopen',
            'POST /roles',
            'DELETE /roles/{roleId}',
            'PUT /roles/{roleId}',
            'PUT /security',
            'DELETE /support-access',
            'POST /support-access',
        ],
        'company.texts' => [
            'DELETE /texts/{language}/{domain}/{key}',
            'PUT /texts/{language}/{domain}/{key}',
        ],
        'customer.read' => [
            'POST /exports/{subject}.{format}',
            'POST /invoices/{invoiceId}/overpayments',
        ],
        'customer.remove' => [
            'POST /record-merges',
            'POST /record-removals',
        ],
        'customer.write' => [
            'POST /customer-groups',
            'PUT /customer-groups/{groupId}',
            'POST /customers',
            'PUT /customers/{customerId}',
            'POST /customers/{customerId}/contacts',
            'PUT /customers/{customerId}/contacts/{contactId}',
            'POST /import-jobs/{subject}',
        ],
        'delivery_note.validate' => [
            'POST /delivery-notes/{deliveryNoteId}/cancel',
            'POST /delivery-notes/{deliveryNoteId}/validate',
            'POST /delivery-notes/{deliveryNoteId}/validate-and-deliver',
        ],
        'delivery_note.write' => [
            'POST /delivery-notes',
            'POST /delivery-notes/preview',
            'PUT /delivery-notes/{deliveryNoteId}',
            'POST /delivery-notes/{deliveryNoteId}/deliver',
            'POST /delivery-notes/{deliveryNoteId}/duplicate',
            'POST /delivery-notes/{deliveryNoteId}/preview',
            'POST /delivery-notes/{deliveryNoteId}/receiver',
            'POST /delivery-notes/{deliveryNoteId}/validate-and-deliver',
            'POST /invoices/{invoiceId}/deliveries',
            'POST /quotes/{quoteId}/delivery-notes',
        ],
        'expense.write' => [
            'POST /expense-categories',
            'PUT /expense-categories/{categoryId}',
            'POST /expenses',
            'PUT /expenses/{expenseId}',
            'POST /expenses/{expenseId}/attachments',
            'DELETE /expenses/{expenseId}/attachments/{attachmentId}',
            'POST /expenses/{expenseId}/attachments/{attachmentId}/restore',
            'POST /expenses/{expenseId}/duplicate',
            'POST /expenses/{expenseId}/pay',
            'POST /expenses/{expenseId}/record',
            'POST /expenses/{expenseId}/vendor',
            'POST /expenses/{expenseId}/withholding-operation',
            'POST /recurring-expenses',
            'PUT /recurring-expenses/{recurringExpenseId}',
        ],
        'fiscal.write' => [
            'POST /tax-components',
            'PUT /tax-components/{componentId}',
            'POST /units',
            'PUT /units/{unitId}',
        ],
        'invoice.credit' => [
            'POST /invoices/{invoiceId}/credit-notes',
        ],
        'invoice.issue' => [
            'POST /invoices/{invoiceId}/issue',
        ],
        'invoice.read' => [
            'POST /invoices/bulk-check',
        ],
        'invoice.write' => [
            'POST /invoices',
            'POST /invoices/from-delivery-notes',
            'POST /invoices/from-delivery-notes/check',
            'POST /invoices/from-delivery-notes/each',
            'POST /invoices/preview',
            'PUT /invoices/{invoiceId}',
            'POST /invoices/{invoiceId}/cancel',
            'POST /invoices/{invoiceId}/delivery-notes',
            'POST /invoices/{invoiceId}/duplicate',
            'POST /invoices/{invoiceId}/preview',
            'POST /invoices/{invoiceId}/receiver',
            'POST /recurring-invoices',
            'PUT /recurring-invoices/{recurringInvoiceId}',
        ],
        'payment.write' => [
            'POST /invoices/bulk-payments',
            'POST /invoices/{invoiceId}/apply-credit',
            'POST /invoices/{invoiceId}/instruments',
            'POST /invoices/{invoiceId}/instruments/{instrumentId}/cash',
            'POST /invoices/{invoiceId}/instruments/{instrumentId}/deposit',
            'POST /invoices/{invoiceId}/instruments/{instrumentId}/unpaid',
            'POST /invoices/{invoiceId}/overpayments',
            'POST /invoices/{invoiceId}/payments',
            'DELETE /invoices/{invoiceId}/payments/{paymentId}',
        ],
        'product.cost.read' => [
            'POST /stock-movements/{movementId}/cost',
            'PUT /stock-movements/{movementId}/cost',
        ],
        'product.read' => [
            'POST /customer-screen/lock',
            'POST /price-preview',
            'POST /scan-pairings',
            'DELETE /scan-pairings/{id}',
            'POST /scan-pairings/{id}/echo',
            'POST /scan-pairings/{id}/heartbeat',
            'POST /scan-pairings/{id}/photos/{photoId}/take',
        ],
        'product.write' => [
            'POST /price-lists',
            'PUT /price-lists/{priceListId}',
            'POST /product-categories',
            'PUT /product-categories/{categoryId}',
            'POST /product-reference-reservations',
            'POST /products',
            'PUT /products/{productId}',
            'PUT /products/{productId}/barcodes',
            'PUT /products/{productId}/home-locations',
            'DELETE /products/{productId}/home-locations/{establishmentId}',
            'PUT /products/{productId}/home-locations/{establishmentId}',
            'POST /products/{productId}/photos',
            'POST /products/{productId}/photos/order',
            'DELETE /products/{productId}/photos/{photoId}',
            'POST /products/{productId}/photos/{photoId}/main',
            'POST /products/{productId}/photos/{photoId}/restore',
            'POST /products/{productId}/price-review',
            'DELETE /products/{productId}/reorder-points/{establishmentId}',
            'PUT /products/{productId}/reorder-points/{establishmentId}',
        ],
        'purchase.receive' => [
            'POST /purchase-orders/{purchaseOrderId}/receipts',
            'POST /purchase-orders/{purchaseOrderId}/receipts/{receiptId}/cancel',
            'POST /purchase-orders/{purchaseOrderId}/receipts/{receiptId}/receiver',
        ],
        'purchase.write' => [
            'POST /purchase-orders',
            'PUT /purchase-orders/{purchaseOrderId}',
            'POST /purchase-orders/{purchaseOrderId}/cancel',
            'POST /purchase-orders/{purchaseOrderId}/close',
            'POST /purchase-orders/{purchaseOrderId}/duplicate',
            'POST /purchase-orders/{purchaseOrderId}/send',
        ],
        'quote.write' => [
            'POST /quotes',
            'POST /quotes/preview',
            'PUT /quotes/{quoteId}',
            'POST /quotes/{quoteId}/accept',
            'POST /quotes/{quoteId}/attachments',
            'DELETE /quotes/{quoteId}/attachments/{attachmentId}',
            'POST /quotes/{quoteId}/attachments/{attachmentId}/restore',
            'POST /quotes/{quoteId}/cancel',
            'POST /quotes/{quoteId}/take-answer-back',
            'POST /quotes/{quoteId}/deposit-invoices',
            'POST /quotes/{quoteId}/duplicate',
            'POST /quotes/{quoteId}/invoice',
            'POST /quotes/{quoteId}/invoices/{invoiceId}',
            'POST /quotes/{quoteId}/preview',
            'POST /quotes/{quoteId}/receiver',
            'POST /quotes/{quoteId}/refuse',
            'POST /quotes/{quoteId}/send',
        ],
        'stock.write' => [
            'POST /stock-counts',
            'DELETE /stock-drawings/{drawingId}',
            'PUT /stock-drawings/{drawingId}',
            'POST /stock-drawings/{drawingId}/repeat',
            'POST /stock-floors',
            'PUT /stock-floors/{floorId}',
            'POST /stock-floors/{floorId}/drawing-changes',
            'POST /stock-floors/{floorId}/drawings',
            'POST /stock-floors/{floorId}/structures',
            'POST /stock-locations',
            'PUT /stock-locations/{locationId}',
            'POST /stock-lots/{lotId}/release',
            'PUT /stock-lots/{lotId}/use-by',
            'DELETE /stock-move-failures/{failureId}',
            'POST /stock-move-failures/{failureId}/replay',
            'POST /stock-movements',
            'POST /stock-movements/{movementId}/attachments',
            'DELETE /stock-movements/{movementId}/attachments/{attachmentId}',
            'POST /stock-movements/{movementId}/attachments/{attachmentId}/restore',
            'POST /stock-movements/{movementId}/cost',
            'PUT /stock-movements/{movementId}/cost',
            'POST /stock-movements/{movementId}/reversal',
            'POST /stock-receipts',
            'DELETE /stock-structures/{structureId}',
            'PUT /stock-structures/{structureId}',
        ],
        'subscription.pay' => [
            'POST /subscription/payments',
            'POST /subscription/payments/{declarationId}/withdraw',
        ],
        'user.write' => [
            'DELETE /invitations/{invitationId}',
            'POST /members',
            'DELETE /members/{userId}',
            'PUT /members/{userId}/role',
            'DELETE /members/{userId}/sessions',
            'DELETE /members/{userId}/sessions/{sessionId}',
            'POST /members/{userId}/unlock',
        ],
        'vendor.write' => [
            'POST /vendors',
            'PUT /vendors/{vendorId}',
        ],
    ];

    /**
     * The right a route asks beside the one it is named under above, since its act reads or drafts a record of another
     * kind too. A member the company knows is told which one is missing, never that the company does not exist.
     */
    private const array ASKED_BESIDE = [
        'delivery_note.read' => [
            'POST /invoices/from-delivery-notes',
            'POST /invoices/from-delivery-notes/check',
            'POST /invoices/from-delivery-notes/each',
            'POST /invoices/{invoiceId}/delivery-notes',
        ],
        'invoice.read' => [
            'POST /invoices/{invoiceId}/deliveries',
        ],
        'invoice.write' => [
            'POST /quotes/{quoteId}/deposit-invoices',
            'POST /quotes/{quoteId}/invoice',
            'POST /quotes/{quoteId}/invoices/{invoiceId}',
        ],
        'quote.read' => [
            'POST /quotes/{quoteId}/delivery-notes',
        ],
    ];

    /** The routes any one write permission opens, which then ask the one their record needs: refused to who only reads. */
    private const array ASKED_ANY_WRITE = [
        'POST /record-removals/{removalId}/restore',
        'POST /record-removals/{removalId}/restore-job',
    ];

    /** The routes that ask no permission, each with why. */
    private const array ASKED_NONE = [
        'PUT /settings' => 'one\'s own choices are every member\'s; a value shared with others asks the right of its level',
        'DELETE /settings/{key}' => 'the same, one of them reset',
        'PUT /settings/{key}' => 'the same, one of them',
        'POST /proof' => 'a member proves who they are before any right of theirs is read',
        'POST /proof/passkey' => 'the same, with a passkey',
        'POST /proof/passkey/options' => 'the same, before the passkey answers',
    ];

    /** Leaves the session on the customer's screen, which refuses everything after it. */
    private const string LAST = 'POST /customer-screen/lock';

    public function testEveryWriteRouteIsRefusedToAMemberHoldingEveryPermissionButItsOwn(): void
    {
        $company = $this->createCompany('Ours');
        static::getContainer()->get(ProvisionCompany::class)->handle($company);
        // Beside what a company's own role may be granted, what its owner alone holds.
        $every = ['subscription.pay'];
        foreach (static::getContainer()->get(KnownPermissions::class)->groups() as $group) {
            $every = [...$every, ...$group->permissions];
        }
        self::assertSame([], array_values(array_diff(array_keys(self::ASKED), $every)), 'a permission no role holds: every member would be refused without it');
        $this->createUser('member@example.test', 'member-password', $company, $every, 'swept');
        $this->login('member@example.test', 'member-password');
        self::assertResponseIsSuccessful();
        $this->stepUp('member-password');

        $routes = $this->writeRoutes($company->getId()->toRfc4122());
        $stated = array_unique([...array_merge(...array_values(self::ASKED)), ...self::ASKED_ANY_WRITE, ...array_keys(self::ASKED_NONE)]);
        self::assertSame([], array_values(array_diff(array_keys($routes), $stated)), 'write routes this test names no permission for: add each under the one it asks');
        self::assertSame([], array_values(array_diff($stated, array_keys($routes))), 'routes named here that the router does not have');

        $reached = [];
        foreach (self::ASKED as $permission => $writes) {
            $this->hold(array_values(array_diff($every, [$permission])));
            foreach ($writes as $write) {
                if (!$this->refuses($routes[$write])) {
                    $reached[] = "$write without $permission";
                }
            }
        }
        $this->hold(array_values(array_filter($every, static fn (string $permission): bool => str_ends_with($permission, '.read'))));
        foreach (self::ASKED_ANY_WRITE as $write) {
            if (!$this->refuses($routes[$write])) {
                $reached[] = "$write without any write permission";
            }
        }
        foreach (self::ASKED_BESIDE as $permission => $writes) {
            $this->hold(array_values(array_diff($every, [$permission])));
            foreach ($writes as $write) {
                if (!$this->names($permission, $routes[$write])) {
                    $reached[] = "$write without $permission beside its own";
                }
            }
        }
        self::assertSame([], $reached, 'these writes are open to a member of the company who was not given the right');

        $this->hold($every);
        $refused = [];
        foreach (self::ASKED_BESIDE as $permission => $writes) {
            foreach ($writes as $write) {
                if ($this->names($permission, $routes[$write])) {
                    $refused[] = $write;
                }
            }
        }
        foreach ([...array_diff(array_keys($routes), array_keys(self::ASKED_NONE), [self::LAST]), self::LAST] as $write) {
            if ($this->refuses($routes[$write])) {
                $refused[] = $write;
            }
        }
        self::assertSame([], $refused, 'refused to a member holding every permission, so their refusal above proves nothing');
    }

    /** @return array<string, array{string, Route, string}> the method, the route and the path to call, by method and route path below the company's */
    private function writeRoutes(string $companyId): array
    {
        $router = static::getContainer()->get(RouterInterface::class);
        $routes = [];
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            if (!str_starts_with($route->getPath(), self::UNDER_A_COMPANY.'/')) {
                continue;
            }
            foreach (array_diff(self::methodsOf($route), ['GET']) as $method) {
                $routes[$method.' '.substr($route->getPath(), \strlen(self::UNDER_A_COMPANY))] = [$method, $route, self::pathOf($router, $name, $route, ['companyId' => $companyId])];
            }
        }

        return $routes;
    }

    /** @param list<string> $permissions */
    private function hold(array $permissions): void
    {
        $changed = $this->em()->getConnection()->executeStatement("UPDATE role SET permissions = :held WHERE name = 'swept'", ['held' => json_encode($permissions, \JSON_THROW_ON_ERROR)]);
        self::assertSame(1, $changed, 'the member\'s role was found');
    }

    /** @param array{string, Route, string} $write */
    private function refuses(array $write): bool
    {
        $this->reachTheGuard(...$write);
        $response = $this->client->getResponse();

        return Response::HTTP_NOT_FOUND === $response->getStatusCode() && str_contains((string) $response->getContent(), self::NO_SUCH_COMPANY);
    }

    /**
     * Whether the write is refused for want of that right, and says so.
     *
     * @param array{string, Route, string} $write
     */
    private function names(string $permission, array $write): bool
    {
        $this->reachTheGuard(...$write);
        $response = $this->client->getResponse();

        return Response::HTTP_FORBIDDEN === $response->getStatusCode() && str_contains((string) $response->getContent(), "$permission is needed as well.");
    }
}
