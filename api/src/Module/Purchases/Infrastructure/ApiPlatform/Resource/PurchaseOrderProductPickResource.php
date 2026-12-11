<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\Module\Purchases\Application\OrderProduct;
use App\Module\Purchases\Infrastructure\ApiPlatform\State\Provider\PurchaseOrderProductPickProvider;
use App\Module\Purchases\Infrastructure\ApiPlatform\State\Provider\PurchaseOrderUnofferedProductsProvider;
use App\Shared\Infrastructure\ApiPlatform\Output\UnofferedProducts;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The goods the order form offers while a person types a line, under the orders' own permission, a few at a time. What
 * a product costs today, the price a new line starts from, is told only to whoever may read costs.
 */
#[ApiResource(
    shortName: 'PurchaseOrderProductPick',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/purchase-order-options/products',
            name: self::PICK,
            provider: PurchaseOrderProductPickProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ], 'skip_null_values' => false],
            parameters: [
                'q' => new QueryParameter(
                    schema: ['type' => 'string', 'maxLength' => 100],
                    description: 'Words found in the reference or name, or one of its codes spelled whole, whatever their case and accents. Left out, the first few by reference. Only goods are offered.',
                ),
                'ids' => new QueryParameter(
                    schema: ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uuid']],
                    description: 'Resolves products an order already names, retired ones too. Given, `q` is ignored. Each is answered; more than the operator\'s `lookup.ids` list limit is refused (`selection_count`).',
                ),
            ],
        ),
        new Get(
            uriTemplate: '/companies/{companyId}/purchase-order-options/products/unoffered',
            name: self::UNOFFERED,
            openapi: new OpenApiOperation(summary: 'What the words find that the picker beside this does not offer.', description: 'Counts what the same words match and the picker leaves out (goods switched off, and services, which an order never offers), so an empty picker says why rather than that no product exists; a count is 0 where it hides nothing of that sort, and every count is 0 without words. Asks purchase.read, as the picker does.'),
            provider: PurchaseOrderUnofferedProductsProvider::class,
            security: 'is_granted("ROLE_USER")',
            output: UnofferedProducts::class,
            normalizationContext: ['groups' => [UnofferedProducts::READ]],
            parameters: [
                'q' => new QueryParameter(
                    schema: ['type' => 'string', 'maxLength' => 100],
                    description: 'The words typed in the picker, matched as the picker matches them.',
                ),
            ],
        ),
    ],
)]
final class PurchaseOrderProductPickResource
{
    public const string READ = 'purchase_order_product_pick:read';
    public const string UNOFFERED = 'purchase_order_unoffered_products';
    public const string PICK = 'purchase_order_product_pick';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public string $id = '';

    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public string $reference = '';

    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public string $name = '';

    /** The unit the product is counted in, which a line's quantity is counted in. */
    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public string $unitId = '';

    /** That unit as the company names it, so a line not yet saved says what its quantity counts. */
    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public string $unitName = '';

    /** How its stock is told apart: none, lot or serial; a receipt of a product kept by lot names the lot. */
    #[ApiProperty(required: true, schema: ['type' => 'string', 'enum' => ['none', 'lot', 'serial']])]
    #[Groups([self::READ])]
    public string $tracking = 'none';

    /** Whether it is goods: a product an order already names may since have become a service, which no new line takes. */
    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public bool $goods = true;

    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public bool $active = true;

    /** What one unit costs today; null when unknown, or withheld from whoever may not read costs. */
    #[ApiProperty(required: true, schema: ['type' => ['string', 'null']])]
    #[Groups([self::READ])]
    public ?string $costPrice = null;

    public static function of(OrderProduct $product, bool $seesCost): self
    {
        $resource = new self();
        $resource->id = $product->id->toRfc4122();
        $resource->reference = $product->reference;
        $resource->name = $product->name;
        $resource->unitId = $product->unitId->toRfc4122();
        $resource->unitName = $product->unitName;
        $resource->tracking = $product->tracking;
        $resource->goods = $product->goods;
        $resource->active = $product->active;
        $resource->costPrice = $seesCost ? $product->costPrice : null;

        return $resource;
    }
}
