<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

/**
 * An empty string sent where a record's id is optional is refused on its field, on every resource alike: it names no
 * record, and reading it as an id would end in a server error. The invoices' own are in InvoicesTest.
 */
final class EmptyIdentifiersTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->createUser('writer@twes.local', 'password-1234', $this->company, ['customer.write', 'quote.write', 'delivery_note.write', 'expense.write', 'product.write', 'price_list.write', 'vendor.write', 'purchase_order.write', 'stock.write', 'invoice.read'], 'writer');
        $this->login('writer@twes.local', 'password-1234');
    }

    /** @param array<string, mixed> $body */
    #[TestWith(['customers', ['name' => 'Garage Martin', 'customerGroupId' => ''], 'customerGroupId'])]
    #[TestWith(['customers', ['name' => 'Garage Martin', 'defaultTaxComponentIds' => ['']], 'defaultTaxComponentIds[0]'])]
    #[TestWith(['quotes', ['lines' => [], 'establishmentId' => ''], 'establishmentId'])]
    #[TestWith(['quotes', ['lines' => [['description' => 'Pose', 'quantity' => '1', 'unitId' => '']]], 'lines[0][unitId]'])]
    #[TestWith(['delivery-notes', ['lines' => [], 'establishmentId' => ''], 'establishmentId'])]
    #[TestWith(['delivery-notes', ['lines' => [['description' => 'Pose', 'quantity' => '1', 'taxComponentIds' => ['']]]], 'lines[0][taxComponentIds][0]'])]
    #[TestWith(['expenses', ['vendorId' => ''], 'vendorId'])]
    #[TestWith(['expense-categories', ['name' => 'Loyer', 'parentId' => ''], 'parentId'])]
    #[TestWith(['products', ['name' => 'Vis', 'categoryId' => ''], 'categoryId'])]
    #[TestWith(['products', ['name' => 'Vis', 'vendorIds' => ['']], 'vendorIds[0]'])]
    #[TestWith(['product-categories', ['name' => 'Visserie', 'parentId' => ''], 'parentId'])]
    #[TestWith(['price-lists', ['name' => 'Grossistes', 'customerId' => ''], 'customerId'])]
    #[TestWith(['vendors', ['name' => 'Quincaillerie', 'defaultExpenseCategoryId' => ''], 'defaultExpenseCategoryId'])]
    #[TestWith(['purchase-orders', ['lines' => [], 'establishmentId' => ''], 'establishmentId'])]
    #[TestWith(['stock-locations', ['name' => 'Rayon', 'parentId' => ''], 'parentId'])]
    public function testAnEmptyIdIsRefusedOnItsField(string $collection, array $body, string $field): void
    {
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/'.$collection, $body);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertContains($field, array_column($this->refusals(), 'propertyPath'));
        self::assertContains($this->refusalOf($field)[0], ['unknown_choice', 'invalid_value'], 'the field is refused by name, whichever word its resource gives it');
    }

    /**
     * A list of ids holding no id at all is refused as one holding an empty one.
     *
     * @param array<string, mixed> $body
     */
    #[TestWith(['customers', ['name' => 'Garage Martin', 'defaultTaxComponentIds' => [null]]])]
    #[TestWith(['quotes', ['lines' => [['description' => 'Pose', 'quantity' => '1', 'taxComponentIds' => [null]]]]])]
    #[TestWith(['delivery-notes', ['lines' => [['description' => 'Pose', 'quantity' => '1', 'taxComponentIds' => [null]]]]])]
    #[TestWith(['expenses', ['lines' => [['description' => 'Pose', 'amount' => '1', 'taxComponentIds' => [null]]]]])]
    #[TestWith(['products', ['name' => 'Vis', 'vendorIds' => [null]]])]
    #[TestWith(['invoices/bulk-check', ['action' => 'export', 'ids' => [null]]])]
    public function testAListHoldingNoIdIsRefused(string $collection, array $body): void
    {
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/'.$collection, $body);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertMatchesRegularExpression('/[iI]ds\]?\[0\]$/m', implode("\n", \array_map(fn (array $refusal): string => $this->stringAt($refusal, 'propertyPath'), $this->refusals())));
    }
}
