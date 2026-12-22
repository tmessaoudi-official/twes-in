<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\ValueObject\ReceiptDocument;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor\RecordStockReceiptProcessor;
use App\Shared\Application\ListLimits;
use App\Shared\Infrastructure\Submissions\Submissions;
use App\Shared\Infrastructure\Validation\Day;
use App\Shared\Infrastructure\Validation\Identifier;
use App\Shared\Infrastructure\Validation\ListLimit;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One delivery shared out over several places, written with stock.write: a receipt per place, all stored or none, so
 * the stock at the places is always the sum of the movements and never part of a delivery. A place may appear once;
 * the same lot, cost and cost choice apply to every part, as they do to one receipt. A refusal answers 422 naming the
 * field. What one place receives alone still goes through the stock movements.
 */
#[ApiResource(
    shortName: 'StockReceipt',
    operations: [
        new Post(
            uriTemplate: '/companies/{companyId}/stock-receipts',
            defaults: [Submissions::ROUTE_DEFAULT => true],
            processor: RecordStockReceiptProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
    ],
)]
final class StockReceiptResource
{
    public const string READ = 'stock_receipt:read';
    public const string WRITE = 'stock_receipt:write';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Uuid(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Groups([self::READ, self::WRITE])]
    public string $productId = '';

    /**
     * Where the delivery goes and how much of it, in the order the person gave them: the first is the main place.
     *
     * @var list<array{locationId: string, quantity: string}>
     */
    #[ApiProperty(schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['locationId', 'quantity'],
            'properties' => ['locationId' => ['type' => 'string', 'format' => 'uuid'], 'quantity' => ['type' => 'string']],
        ],
    ])]
    #[Assert\Type('list', groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Assert\Count(min: 1, groups: [self::WRITE], payload: ['reason' => 'places_required'])]
    #[Assert\All([new Assert\Collection(
        fields: ['locationId' => [new Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required']), new Assert\Uuid(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])], 'quantity' => [new Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required']), new Assert\Type('string', groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]],
        groups: [self::WRITE],
    )], groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    #[ListLimit(ListLimits::PRODUCT_PLACES, groups: [self::WRITE])]
    public array $parts = [];

    #[ApiProperty(schema: ['type' => ['string', 'null'], 'maxLength' => StockLot::CODE_MAX])]
    #[Groups([self::WRITE])]
    public ?string $lotCode = null;

    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    #[Day(groups: [self::WRITE], payload: ['reason' => 'not_a_date'])]
    #[Groups([self::WRITE])]
    public ?string $lotExpiresOn = null;

    /** The same vendor, supplier reference and day for every part, as for one receipt; all optional. */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'uuid'])]
    #[Identifier(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $vendorId = null;

    #[ApiProperty(schema: ['type' => ['string', 'null'], 'maxLength' => ReceiptDocument::REFERENCE_MAX])]
    #[Assert\Length(max: ReceiptDocument::REFERENCE_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => ReceiptDocument::REFERENCE_MAX]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $supplierReference = null;

    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    #[Day(groups: [self::WRITE], payload: ['reason' => 'not_a_date'])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $receivedOn = null;

    #[ApiProperty(readable: false, schema: ['type' => ['string', 'null'], 'enum' => ['average', 'last', null]])]
    #[Assert\Choice(choices: ['average', 'last'], groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::WRITE])]
    public ?string $applyCost = null;

    #[ApiProperty(readable: false, schema: ['type' => ['string', 'null'], 'maxLength' => 16])]
    #[Groups([self::WRITE])]
    public ?string $unitCost = null;

    /**
     * The movements written, one per part and in the same order. Read only.
     *
     * @var list<string>
     */
    #[ApiProperty(writable: false, schema: ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uuid']])]
    #[Groups([self::READ])]
    public array $movementIds = [];
}
