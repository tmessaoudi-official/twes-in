<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Provider\DeliveryNoteProductPickProvider;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Provider\DeliveryNoteUnofferedProductsProvider;
use App\Shared\Infrastructure\ApiPlatform\Output\UnofferedProducts;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The products the delivery note form offers while a person types a line.
 * The same shape `DeliveryNoteOptionsResource::$products` carried, asked for a few at a time: a catalogue of twenty
 * thousand is a payload nobody waits for and a dropdown nobody scrolls.
 *
 * Same placement rule as the customer picker beside it: the delivery note's own permission here, the search in the
 * Products module (`PickProducts`), no total and no page.
 */
#[ApiResource(
    shortName: 'DeliveryNoteProductPick',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/delivery-note-options/products',
            name: self::PICK,
            provider: DeliveryNoteProductPickProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ], 'skip_null_values' => false],
            parameters: [
                'q' => new QueryParameter(
                    schema: ['type' => 'string', 'maxLength' => 100],
                    description: 'Words found in the reference or name, or one of its codes spelled whole (which is then offered first), whatever their case and accents; under three characters, the exact reference only. Left out, the first few by reference.',
                ),
                'ids' => new QueryParameter(
                    schema: ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uuid']],
                    description: 'Resolves records a document already names, rather than searching: what a form needs to show what is on it. Unlike a search, this answers a record that has since been deactivated, because a document written last year still names it. Given, `q` is ignored. Each is answered; more than the operator\'s `lookup.ids` list limit is refused (`selection_count`).',
                ),
            ],
        ),
        new Get(
            uriTemplate: '/companies/{companyId}/delivery-note-options/products/unoffered',
            name: self::UNOFFERED,
            openapi: new OpenApiOperation(summary: 'What the words find that the picker beside this does not offer.', description: 'Counts what the same words match and the picker leaves out (products switched off), so an empty picker says why rather than that no product exists; a count is 0 where it hides nothing of that sort, and every count is 0 without words. Asks delivery_note.read, as the picker does.'),
            provider: DeliveryNoteUnofferedProductsProvider::class,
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
final class DeliveryNoteProductPickResource
{
    public const string READ = 'delivery_note_product_pick:read';
    public const string UNOFFERED = 'delivery_note_unoffered_products';
    public const string PICK = 'delivery_note_product_pick';

    // No identifier: reached only through the uriTemplate above.
    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public string $id = '';

    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public string $reference = '';

    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public string $name = '';

    /** The unit the product is sold in, which a line's quantity is counted in. */
    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public string $unitId = '';

    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public string $unitPriceNet = '';

    /** @var list<string> */
    #[ApiProperty(required: true, schema: ['type' => 'array', 'items' => ['type' => 'string']])]
    #[Groups([self::READ])]
    public array $defaultTaxComponentIds = [];

    /** How its stock is told apart: none, lot or serial; a line of a tracked product may name the one handed over. */
    #[ApiProperty(required: true, schema: ['type' => 'string', 'enum' => ['none', 'lot', 'serial']])]
    #[Groups([self::READ])]
    public string $tracking = 'none';

    /** Whether a new line may name it: a product switched off is answered by id alone, for the documents that name it. */
    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public bool $active = true;

    /** The product's main photo, which the picker shows beside its words; null when it has none. */
    #[ApiProperty(required: true, schema: ['type' => ['string', 'null']])]
    #[Groups([self::READ])]
    public ?string $mainPhotoId = null;

    /** @param array{id: string, reference: string, name: string, unitId: string, unitPriceNet: string, defaultTaxComponentIds: list<string>, tracking: string, active: bool, mainPhotoId: string|null} $pick */
    public static function of(array $pick): self
    {
        $resource = new self();
        $resource->id = $pick['id'];
        $resource->reference = $pick['reference'];
        $resource->name = $pick['name'];
        $resource->unitId = $pick['unitId'];
        $resource->unitPriceNet = $pick['unitPriceNet'];
        $resource->defaultTaxComponentIds = $pick['defaultTaxComponentIds'];
        $resource->tracking = $pick['tracking'];
        $resource->active = $pick['active'];
        $resource->mainPhotoId = $pick['mainPhotoId'];

        return $resource;
    }
}
