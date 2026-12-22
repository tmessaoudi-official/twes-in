<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockMap;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor\DrawStockDrawingProcessor;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor\EraseStockDrawingProcessor;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider\StockDrawingCollectionProvider;
use App\Shared\Infrastructure\ApiPlatform\Payload\RecordVersion;
use App\Venue\Domain\Model\VenueSpot;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One rectangle on a floor, in METRES from its top-left corner, and the stock location it is drawn for (docs/SPEC.md
 * row 83). Metres and not pixels because a plan is rescanned and recropped over a building's life while the building
 * does not move.
 *
 * A drawing always names a location: the rectangle itself knows nothing, so an unbound one would be unlabelled on
 * every screen and reachable from none. Drawing a location that is already drawn moves it — a rack is in one place.
 * Read with stock.read, drawn with stock.write; a measurement out of bounds and an unknown location answer 422
 * naming the field, erasing a rectangle leaves the location standing.
 */
#[ApiResource(
    shortName: 'StockDrawing',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/stock-floors/{floorId}/drawings',
            provider: StockDrawingCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/stock-floors/{floorId}/drawings',
            processor: DrawStockDrawingProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
        new Put(
            uriTemplate: '/companies/{companyId}/stock-drawings/{drawingId}',
            processor: DrawStockDrawingProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
            validationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
        ),
        new Delete(
            uriTemplate: '/companies/{companyId}/stock-drawings/{drawingId}',
            processor: EraseStockDrawingProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
        ),
    ],
)]
final class StockDrawingResource
{
    public const string READ = 'stock_drawing:read';
    public const string WRITE = 'stock_drawing:write';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    /** The floor it is drawn on. A rectangle never changes floor: goods do not climb, so that is another rectangle. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $floorId = null;

    /**
     * The place a rectangle is drawn for; left empty when the three `newLocation…` fields name a place to create, which the
     * processor reads, so an empty one is not refused here.
     */
    #[Assert\Uuid(groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public string $locationId = '';

    /** A place created with its rectangle, posed from the palette: its kind, its code and its name, all three or none. */
    #[ApiProperty(readable: false)]
    #[Groups([self::WRITE])]
    public ?string $newLocationKind = null;

    #[ApiProperty(readable: false)]
    #[Groups([self::WRITE])]
    public ?string $newLocationCode = null;

    #[ApiProperty(readable: false)]
    #[Groups([self::WRITE])]
    public ?string $newLocationName = null;

    /** What the screen writes on the rectangle; the venue's own rectangle knows none of it. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $locationCode = '';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $locationName = '';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $locationKind = '';

    /** Metres from the floor's left edge. */
    #[Groups([self::READ, self::WRITE])]
    public string $x = '0';

    /** Metres from the floor's top edge. */
    #[Groups([self::READ, self::WRITE])]
    public string $y = '0';

    #[Groups([self::READ, self::WRITE])]
    public string $width = '0';

    /** How deep it stands on the floor: the second side of the footprint, not a height. */
    #[Groups([self::READ, self::WRITE])]
    public string $depth = '0';

    /** Whole degrees clockwise, so a rack set against a wall at an angle keeps its footprint and not a bounding box. */
    #[Groups([self::READ, self::WRITE])]
    public int $rotation = 0;

    /** How tall it stands, for the 3D view; zero for a bay marked out on the floor. */
    #[Groups([self::READ, self::WRITE])]
    public string $height = '0';

    /** The version read; a move sends back the one it was opened at, and one saved since answers 409. */
    #[Assert\NotNull(groups: [RecordVersion::REVISE], payload: ['reason' => 'value_required'])]
    #[Assert\Positive(groups: [RecordVersion::REVISE])]
    #[Groups([self::READ, RecordVersion::REVISE])]
    public ?int $version = null;

    public static function of(VenueSpot $spot, StockLocation $location): self
    {
        $rect = $spot->getRect();
        $drawing = new self();
        $drawing->id = $spot->getId()->toRfc4122();
        $drawing->floorId = $spot->getArea()->getId()->toRfc4122();
        $drawing->locationId = $location->getId()->toRfc4122();
        $drawing->locationCode = $location->getCode();
        $drawing->locationName = $location->getName();
        $drawing->locationKind = $location->getKind()->value;
        $drawing->x = $rect->x;
        $drawing->y = $rect->y;
        $drawing->width = $rect->width;
        $drawing->depth = $rect->depth;
        $drawing->rotation = $rect->rotation;
        $drawing->height = $rect->height;
        $drawing->version = $spot->getVersion();

        return $drawing;
    }

    /** @throws \LogicException when the location is drawn nowhere, which this surface never returns */
    public static function ofDrawn(StockLocation $location): self
    {
        return self::of(
            $location->getSpot() ?? throw new \LogicException('A drawing was read for a location that is drawn nowhere.'),
            $location,
        );
    }
}
