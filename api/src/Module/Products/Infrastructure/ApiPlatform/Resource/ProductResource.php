<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use App\Module\Products\Application\Check\ProductCheckInput;
use App\Module\Products\Application\ProductInput;
use App\Module\Products\Domain\Exception\InvalidProduct;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\Margin;
use App\Module\Products\Domain\ValueObject\MarginKept;
use App\Module\Products\Domain\ValueObject\ProductCheckReason;
use App\Module\Products\Domain\ValueObject\ProductCheckScope;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Products\Infrastructure\ApiPlatform\Output\ProductBarcodeRow;
use App\Module\Products\Infrastructure\ApiPlatform\State\Processor\CreateProductProcessor;
use App\Module\Products\Infrastructure\ApiPlatform\State\Processor\ReviseProductProcessor;
use App\Module\Products\Infrastructure\ApiPlatform\State\Provider\ProductCollectionProvider;
use App\Module\Products\Infrastructure\ApiPlatform\State\Provider\ProductItemProvider;
use App\Shared\Application\ListLimits;
use App\Shared\Domain\ValueObject\CheckMark;
use App\Shared\Infrastructure\ApiPlatform\Payload\RecordVersion;
use App\Shared\Infrastructure\Validation\Identifier;
use App\Shared\Infrastructure\Validation\ListLimit;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A company's products (docs/SPEC.md § 4 product). Read with product.read, added and revised with product.write;
 * deactivated, or deleted through the records engine while nothing names it. The shape is checked here, the company's
 * units, categories and taxes by the use case. Prices are decimal strings answered at four decimals.
 */
#[ApiResource(
    shortName: 'Product',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/products',
            outputFormats: ['jsonld' => ['application/ld+json']],
            provider: ProductCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: self::NORMALIZATION,
            parameters: [
                'q' => new QueryParameter(schema: ['type' => 'string', 'maxLength' => 100], description: 'Words found in the reference or name, or one of its codes spelled whole, whatever their case and accents; under three characters, the exact reference only.'),
                'kind[]' => new QueryParameter(schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['goods', 'service']]], description: 'Several kinds, OR\'d; a single `kind=goods` still works.', constraints: []),
                'isActive' => new QueryParameter(schema: ['type' => 'boolean']),
                'toCheck' => new QueryParameter(schema: ['type' => 'boolean'], description: '« À vérifier »: marked by a person or lacking any reason said to this reader; false, neither.'),
                'checkReason[]' => new QueryParameter(schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::CHECK_REASONS]], description: 'Several reasons, OR\'d; a reason not said to this reader (the cost without product.cost.read, the count without stock kept, the VAT where none is charged) is refused.', constraints: []),
                'tracking[]' => new QueryParameter(schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['none', 'lot', 'serial']]], description: 'Several ways of telling stock apart, OR\'d; a single `tracking=lot` still works.', constraints: []),
                'categoryId[]' => new QueryParameter(schema: ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uuid']], description: 'Several categories, OR\'d, each with every category under it.', constraints: []),
                'unitPriceNet[min]' => new QueryParameter(schema: self::AMOUNT, description: 'A selling price before tax of at least this, a decimal string.'),
                'unitPriceNet[max]' => new QueryParameter(schema: self::AMOUNT, description: 'A selling price before tax of at most this, a decimal string.'),
                'order[reference]' => new QueryParameter(schema: self::DIRECTION),
                'order[name]' => new QueryParameter(schema: self::DIRECTION),
                'order[kind]' => new QueryParameter(schema: self::DIRECTION),
                'order[category]' => new QueryParameter(schema: self::DIRECTION, description: 'By the name of the product\'s own category; products without one come last.'),
                'order[isActive]' => new QueryParameter(schema: self::DIRECTION),
            ],
        ),
        new Get(
            uriTemplate: '/companies/{companyId}/products/{productId}',
            provider: ProductItemProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: self::NORMALIZATION,
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/products',
            processor: CreateProductProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
        new Put(
            uriTemplate: '/companies/{companyId}/products/{productId}',
            processor: ReviseProductProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: self::NORMALIZATION,
            denormalizationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
            validationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
        ),
    ],
)]
final class ProductResource
{
    /** `ProductCheckReason`'s values, which an attribute cannot read from the enum; `ProductCheckTest` holds them equal. */
    public const array CHECK_REASONS = ['price_missing', 'price_not_reached', 'vendor_missing', 'vat_missing', 'cost_missing', 'barcode_missing', 'category_missing', 'unit_to_confirm', 'to_count'];

    private const array DIRECTION = ['type' => 'string', 'enum' => ['asc', 'desc']];
    /** A decimal string, as every amount is: a float would round it. */
    private const array AMOUNT = ['type' => 'string', 'pattern' => '^(0|[1-9][0-9]{0,10})(\\.[0-9]{1,4})?$'];
    public const string READ = 'product:read';
    public const string WRITE = 'product:write';
    /** Nulls are answered: an absent description and a product without a category read alike. */
    public const array NORMALIZATION = [
        'groups' => [self::READ],
        AbstractObjectNormalizer::SKIP_NULL_VALUES => false,
        AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true,
        AbstractNormalizer::CALLBACKS => ['customFields' => [self::class, 'asObject']],
    ];
    private const string PRICE_SCHEMA_PATTERN = '^(0|[1-9][0-9]{0,9})(\.[0-9]{1,4})?$';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    /** The version read; a revision sends back the one it was opened at, and one saved since answers 409. */
    #[Assert\NotNull(groups: [RecordVersion::REVISE], payload: ['reason' => 'value_required'])]
    #[Assert\Positive(groups: [RecordVersion::REVISE])]
    #[Groups([self::READ, RecordVersion::REVISE])]
    public ?int $version = null;

    /**
     * Letters, digits and . _ / -, up to 32 characters, unique in the company. Left empty on a new product, it is given
     * the next free one of the company's format (GET .../product-reference-preview says which); a product keeps one.
     */
    #[Groups([self::READ, self::WRITE])]
    public string $reference = '';

    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Length(max: ProductDetails::NAME_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => ProductDetails::NAME_MAX]])]
    #[Groups([self::READ, self::WRITE])]
    public string $name = '';

    #[Assert\Length(max: ProductDetails::DESCRIPTION_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => ProductDetails::DESCRIPTION_MAX]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $description = null;

    #[ApiProperty(schema: ['type' => 'string', 'enum' => ['goods', 'service']])]
    #[Assert\Choice(choices: ['goods', 'service'], groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::READ, self::WRITE])]
    public string $kind = 'goods';

    /**
     * How its stock is told apart (docs/SPEC.md § 7, 2026-09-23 02:40): chosen before its first stock movement, `none`
     * for a service. Left out of a write, it is kept.
     */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'enum' => ['none', 'lot', 'serial', null]])]
    #[Assert\Choice(choices: ['none', 'lot', 'serial'], groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $tracking = null;

    /** One of the company's units (GET .../units); a retired one stays with the products that have it. */
    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Uuid(groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::READ, self::WRITE])]
    public string $unitId = '';

    /** What that unit is called: one switched off since is in no list of units, and the product's form still offers it. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $unitName = '';

    /** The net price of one unit, a decimal string with at most four decimals. */
    #[ApiProperty(schema: ['type' => 'string', 'pattern' => self::PRICE_SCHEMA_PATTERN, 'example' => '1250.5000'])]
    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Groups([self::READ, self::WRITE])]
    public string $unitPriceNet = '';

    /**
     * What one unit costs the company, a decimal string with at most four decimals; never printed. Null, and ignored
     * on a write, for a caller without product.cost.read.
     */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'pattern' => self::PRICE_SCHEMA_PATTERN])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $costPrice = null;

    /**
     * What one unit sells for, taxes included: one line of a document at the net price with the line taxes the product
     * starts a line with, counted by the invoices' calculator at the currency's decimals. Null when its taxes cannot be
     * counted together.
     */
    #[ApiProperty(writable: false, schema: ['type' => ['string', 'null']])]
    #[Groups([self::READ])]
    public ?string $unitPriceGross = null;

    /** The net price less the cost, at four decimals; null without a cost, and for a caller without product.cost.read. */
    #[ApiProperty(writable: false, schema: ['type' => ['string', 'null']])]
    #[Groups([self::READ])]
    public ?string $margin = null;

    /** The margin as a percentage of the net price, to one decimal; null also for a price of nothing. */
    #[ApiProperty(writable: false, schema: ['type' => ['string', 'null']])]
    #[Groups([self::READ])]
    public ?string $marginPercent = null;

    /** The margin as a percentage of the cost (the markup), to one decimal; null also for a cost of nothing. */
    #[ApiProperty(writable: false, schema: ['type' => ['string', 'null']])]
    #[Groups([self::READ])]
    public ?string $markupPercent = null;

    /**
     * The margin a receipt's cost moved under the price: the cost the price was set against, the cost now, the price, the
     * price that keeps the margin, at the currency's decimals, and the margin before and now as percentages of the price and of the cost (null for a cost of nothing). Null when nothing moved it, and for a caller without
     * product.cost.read. Settled at POST .../price-review.
     *
     * @var array{previousCost: string, cost: string, price: string, suggestedPrice: string, previousMargin: string, margin: string, previousMarkup: ?string, markup: ?string}|null
     */
    #[ApiProperty(writable: false, schema: ['anyOf' => [['type' => 'object', 'required' => ['previousCost', 'cost', 'price', 'suggestedPrice', 'previousMargin', 'margin', 'previousMarkup', 'markup'], 'properties' => ['previousCost' => ['type' => 'string'], 'cost' => ['type' => 'string'], 'price' => ['type' => 'string'], 'suggestedPrice' => ['type' => 'string'], 'previousMargin' => ['type' => 'string'], 'margin' => ['type' => 'string'], 'previousMarkup' => ['type' => ['string', 'null']], 'markup' => ['type' => ['string', 'null']]]], ['type' => 'null']]])]
    #[Groups([self::READ])]
    public ?array $priceReview = null;

    #[Identifier(groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $categoryId = null;

    /**
     * The group of products that replace one another, as its name; the other members are this one's substitutes
     * (GET .../substitutes). Null for none.
     */
    #[Assert\Length(max: ProductDetails::GROUP_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => ProductDetails::GROUP_MAX]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $substitutionGroup = null;

    /**
     * The codes it answers to (docs/SPEC.md § 7, 2026-09-22 11:05), written on their own: PUT .../barcodes. A
     * supplier's codes are left out for a caller without product.cost.read.
     *
     * @var list<ProductBarcodeRow>
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public array $barcodes = [];

    /** @var list<string> the ids of the company's line taxes a new line for this product starts with */
    #[Assert\Type('list', groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Assert\All([new Identifier(payload: ['reason' => 'invalid_value'], nullable: false)], groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    #[ListLimit(ListLimits::RECORD_TAXES, groups: [self::WRITE])]
    public array $defaultTaxComponentIds = [];

    /**
     * The vendors it is bought from, by number; whoever reads the product reads them, whoever writes it names them,
     * only their codes stay with costs. Written, it is exactly these, each supplier code's vendor among them; left out,
     * it keeps them.
     *
     * @var list<string>|null
     */
    #[ApiProperty(schema: ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'format' => 'uuid']])]
    #[Assert\Type('list', groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Assert\All([new Identifier(payload: ['reason' => 'invalid_value'], nullable: false)], groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    #[ListLimit(ListLimits::PRODUCT_VENDORS, groups: [self::WRITE])]
    public ?array $vendorIds = null;

    /**
     * The same vendors as they are named, by number, so a screen shows them without reading the vendor book.
     *
     * @var list<array{id: string, number: string, name: string}>
     */
    #[ApiProperty(writable: false, schema: ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'number', 'name'], 'properties' => ['id' => ['type' => 'string', 'format' => 'uuid'], 'number' => ['type' => 'string'], 'name' => ['type' => 'string']]]])]
    #[Groups([self::READ])]
    public array $vendors = [];

    /** @var array<string, string|int|float|bool> values by the company's custom field keys (GET .../custom-fields?entity=product) */
    #[ApiProperty(schema: ['type' => 'object', 'additionalProperties' => ['oneOf' => [['type' => 'string'], ['type' => 'number'], ['type' => 'boolean']]]])]
    #[Groups([self::READ, self::WRITE])]
    #[ListLimit(ListLimits::RECORD_CUSTOM_FIELDS, groups: [self::WRITE])]
    public array $customFields = [];

    #[Groups([self::READ, self::WRITE])]
    public bool $isActive = true;

    /** « À vérifier » as a person set it, on the form or through a file's row. */
    #[Groups([self::READ, self::WRITE])]
    public bool $toCheck = false;

    /** What to look at, kept while the mark is on; dropped when it is taken off. */
    #[Assert\Length(max: CheckMark::NOTE_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => CheckMark::NOTE_MAX]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $checkNote = null;

    /** A price of nothing meant rather than missing; forgotten once the price is no longer nothing. */
    #[Groups([self::READ, self::WRITE])]
    public bool $zeroPriceIntended = false;

    /**
     * What the product lacks, each clearing itself once fixed, in the order a screen lists them; the cost only for a
     * caller with product.cost.read, the count only while the company keeps stock.
     *
     * @var list<string>
     */
    #[ApiProperty(writable: false, schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::CHECK_REASONS]])]
    #[Groups([self::READ])]
    public array $checkReasons = [];

    /** The photo shown wherever the product is picked or seen (…/photos/{id}/content), or null when it has none. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $mainPhotoId = null;

    /**
     * The product kept when this one was merged away: lists and pickers show that one wherever this one is named.
     *
     * @var array{id: string, reference: string, name: string}|null
     */
    #[ApiProperty(schema: ['anyOf' => [['type' => 'object', 'required' => ['id', 'reference', 'name'], 'properties' => ['id' => ['type' => 'string', 'format' => 'uuid'], 'reference' => ['type' => 'string'], 'name' => ['type' => 'string']]], ['type' => 'null']]])]
    #[Groups([self::READ])]
    public ?array $mergedInto = null;

    /**
     * @param ProductCheckScope $scope          what the caller may be told: the cost only with product.cost.read
     * @param int               $priceScale     the decimals of the company's currency, which a suggested price is given at
     * @param MarginKept        $kept           what a suggested price keeps of the margin (article.price_follow_keeps)
     * @param string|null       $unitPriceGross what one unit sells for taxes included (CustomerPrice), when counted
     */
    public static function of(Product $product, ProductCheckScope $scope, int $priceScale, MarginKept $kept, ?string $mainPhotoId = null, ?string $unitPriceGross = null): self
    {
        $withCosts = $scope->seesCosts;
        $details = $product->getDetails();
        $resource = new self();
        $resource->id = $product->getId()->toRfc4122();
        $resource->version = $product->getVersion();
        $resource->reference = $product->getReference();
        $resource->name = $details->name;
        $resource->description = $details->description;
        $resource->kind = $details->kind->value;
        $resource->tracking = $product->getTracking()->value;
        $resource->unitId = $product->getUnit()->getId()->toRfc4122();
        $resource->unitName = $product->getUnit()->getName();
        $resource->unitPriceNet = $details->unitPriceNet;
        $resource->costPrice = $withCosts ? $details->costPrice : null;
        $resource->unitPriceGross = $unitPriceGross;
        $margin = $withCosts ? Margin::of($details->unitPriceNet, $details->costPrice) : null;
        $resource->margin = $margin?->amount;
        $resource->marginPercent = $margin?->percent;
        $resource->markupPercent = $margin?->markup;
        $review = $withCosts ? $product->priceReview() : null;
        $resource->priceReview = null === $review ? null : ['previousCost' => $review->previousCost, 'cost' => $review->cost, 'price' => $review->price, 'suggestedPrice' => $review->suggestedPrice($priceScale, $kept), 'previousMargin' => $review->previousMargin(), 'margin' => $review->margin(), 'previousMarkup' => $review->previousMarkup(), 'markup' => $review->markup()];
        $resource->categoryId = $product->getCategory()?->getId()->toRfc4122();
        $resource->substitutionGroup = $details->substitutionGroup;
        $resource->barcodes = ProductBarcodeRow::listOf($product, $withCosts);
        $resource->defaultTaxComponentIds = $product->getDefaultTaxComponentIds();
        $resource->vendors = array_map(static fn ($vendor): array => ['id' => $vendor->getId()->toRfc4122(), 'number' => $vendor->getNumber(), 'name' => $vendor->getProfile()->name], $product->getVendors());
        $resource->vendorIds = array_column($resource->vendors, 'id');
        $resource->customFields = $product->getCustomFields();
        $resource->isActive = $product->isActive();
        $resource->mainPhotoId = $mainPhotoId;
        $mark = $product->getCheckMark();
        $resource->toCheck = $mark->marked;
        $resource->checkNote = $mark->note;
        $resource->zeroPriceIntended = $product->isZeroPriceIntended();
        $resource->checkReasons = array_map(static fn (ProductCheckReason $reason): string => $reason->value, $product->checkReasons($scope));
        $kept = $product->getMergedInto();
        $resource->mergedInto = null === $kept ? null : ['id' => $kept->getId()->toRfc4122(), 'reference' => $kept->getReference(), 'name' => $kept->getDetails()->name];

        return $resource;
    }

    /** @throws InvalidProduct */
    public function input(bool $seesCosts): ProductInput
    {
        return new ProductInput(
            $this->reference,
            new ProductDetails($this->name, $this->description, ProductKind::from($this->kind), $this->unitPriceNet, $seesCosts ? $this->costPrice : null, $this->substitutionGroup),
            Uuid::fromString($this->unitId),
            null === $this->categoryId ? null : Uuid::fromString($this->categoryId),
            array_map(static fn (string $id): Uuid => Uuid::fromString($id), $this->defaultTaxComponentIds),
            $this->isActive,
            $this->customFields,
            tracking: null === $this->tracking ? null : ProductTracking::from($this->tracking),
            seesCosts: $seesCosts,
            check: new ProductCheckInput(new CheckMark($this->toCheck, $this->checkNote), $this->zeroPriceIntended),
            vendorIds: null === $this->vendorIds ? null : array_map(static fn (string $id): Uuid => Uuid::fromString($id), $this->vendorIds),
            unitNamed: true,
        );
    }

    /**
     * An object even when empty, never a JSON list (`preserve_empty_objects`).
     *
     * @param array<string, mixed> $values
     *
     * @return \ArrayObject<string, mixed>
     */
    public static function asObject(array $values): \ArrayObject
    {
        return new \ArrayObject($values);
    }
}
