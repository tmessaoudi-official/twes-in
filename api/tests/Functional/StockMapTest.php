<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Files\Domain\Model\StoredFile;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Records\Infrastructure\Scheduler\EndRemovalsEveryQuarterHour;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * The drawn map's own surface (docs/SPEC.md row 83; § 7, 2026-09-14 and 2026-09-21): floors, and the rectangles on
 * them. The rectangles belong to the venue and the binding to the inventory, so this surface always draws a LOCATION —
 * a rectangle bound to nothing would be unreachable from here and unlabelled on any screen.
 */
final class StockMapTest extends ApiTestCase
{
    private Company $company;
    private string $establishmentId;
    private string $siteId;
    private string $rackId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->establishmentId = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0]->getId()->toRfc4122();
    }

    public function testAFloorIsDrawnOncePerLevelAndItsRectanglesNameTheirLocations(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->locations();

        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $ground = $this->stringAt($this->json(), 'id');
        self::assertSame(['Rez-de-chaussée', 0, null, 0], [$this->json()['name'], $this->json()['level'], $this->json()['imageFileId'], $this->json()['drawingCount']]);

        // One floor per level: a second plan of the same storey is two truths about one place.
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Doublon', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'level', 'reason' => 'level_taken', 'params' => ['level' => 0]]], $this->refusals(), 'said on the level, where the floor form says it');

        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Étage 1', 'level' => 1, 'widthMetres' => '24', 'depthMetres' => '15']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->path('stock-floors'));
        self::assertSame(['Rez-de-chaussée', 'Étage 1'], array_column($this->jsonList(), 'name'), 'from the ground up');

        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing(['locationId' => $this->rackId]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $drawing = $this->stringAt($this->json(), 'id');
        $version = $this->intAt($this->json(), 'version');
        self::assertSame(['2.500', '4.000', '3.900', '0.600', 0, '2.100'], [
            $this->json()['x'], $this->json()['y'], $this->json()['width'], $this->json()['depth'], $this->json()['rotation'], $this->json()['height'],
        ]);
        // The rectangle carries what the screen labels it with; the venue itself knows none of this.
        self::assertSame([$this->rackId, 'R1', 'Rayonnage 1', 'rack'], [
            $this->json()['locationId'], $this->json()['locationCode'], $this->json()['locationName'], $this->json()['locationKind'],
        ]);

        $this->getJson($this->path('stock-floors', $ground).'/drawings');
        self::assertSame([$this->rackId], array_column($this->jsonList(), 'locationId'));
        $this->getJson($this->path('stock-floors'));
        self::assertSame([1, 0], array_column($this->jsonList(), 'drawingCount'));

        $this->sendJson('PUT', $this->path('stock-drawings', $drawing), $this->drawing(['locationId' => $this->rackId, 'y' => '5.4', 'rotation' => 90, 'version' => $version]));
        self::assertResponseIsSuccessful();
        self::assertSame(['5.400', 90], [$this->json()['y'], $this->json()['rotation']]);

        // Undrawing a rectangle leaves the location itself alone: it keeps its code, its tree and its stock.
        $this->sendJson('DELETE', $this->path('stock-drawings', $drawing));
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->path('stock-floors', $ground).'/drawings');
        self::assertSame([], $this->jsonList());
        $this->getJson($this->path('stock-locations'));
        self::assertContains('R1', array_column($this->jsonList(), 'code'));
    }

    /** A floor is asked its size (docs/SPEC.md § 7, 2026-09-22, findings E and H) and answers with it. */
    public function testAFloorIsAddedWithItsSizeAndRefusedWithoutIt(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);

        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('widthMetres', (string) $this->client->getResponse()->getContent());

        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '0']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('depthMetres', (string) $this->client->getResponse()->getContent());

        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15.5']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['24.000', '15.500'], [$this->json()['widthMetres'], $this->json()['depthMetres']]);
        $ground = $this->stringAt($this->json(), 'id');
        $read = $this->intAt($this->json(), 'version');

        $this->sendJson('PUT', $this->path('stock-floors', $ground), ['name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '30', 'depthMetres' => '15.5', 'imageFileId' => null, 'imageMetresWide' => null, 'imageOpacity' => 35, 'version' => $read]);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path('stock-floors'));
        self::assertSame('30.000', $this->jsonList()[0]['widthMetres']);
    }

    public function testAPlanBehindTheDrawingIsPlacedWithItsWidthInMetres(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'stock.remove']);
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        $ground = $this->stringAt($this->json(), 'id');
        $read = $this->intAt($this->json(), 'version');
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $other = $this->createCompany('Voisin');
        [$picture, $theirs, $receipt] = [new StoredFile($company, 'plan.png', 'image/png', 'plan', null, self::heldNow()), new StoredFile($other, 'plan.png', 'image/png', 'plan', null, self::heldNow()), new StoredFile($company, 'recu.pdf', 'application/pdf', 'recu', null, self::heldNow())];
        \array_map($this->em()->persist(...), [$picture, $theirs, $receipt]);
        $this->em()->flush();
        $file = $picture->getId()->toRfc4122();
        foreach (['no file at all' => Uuid::v7(), 'another company\'s' => $theirs->getId(), 'no picture' => $receipt->getId()] as $what => $wrong) {
            $this->sendJson('PUT', $this->path('stock-floors', $ground), ['name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15', 'imageFileId' => $wrong->toRfc4122(), 'imageMetresWide' => '24', 'imageOpacity' => 40, 'version' => $read]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $what);
            self::assertSame([['imageFileId', 'plan_not_a_picture']], \array_map(static fn (array $one): array => [$one['propertyPath'], $one['reason']], $this->refusals()), $what);
        }

        $this->sendJson('PUT', $this->path('stock-floors', $ground), ['name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15', 'imageFileId' => $file, 'imageMetresWide' => '24', 'imageOpacity' => 40, 'version' => $read]);

        self::assertResponseIsSuccessful();
        self::assertSame([$file, '24.000', 40], [$this->json()['imageFileId'], $this->json()['imageMetresWide'], $this->json()['imageOpacity']]);

        // An image with no scale cannot sit under rectangles measured in metres, so the two travel together.
        $this->sendJson('PUT', $this->path('stock-floors', $ground), ['name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15', 'imageFileId' => $file, 'imageMetresWide' => null, 'imageOpacity' => 40, 'version' => $this->intAt($this->json(), 'version')]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('imageMetresWide', (string) $this->client->getResponse()->getContent());

        // The floor gone for good, its picture serves nothing: it goes with it, and no other file does.
        $this->postJson($this->path('record-removals'), ['subject' => 'venue_area', 'ids' => [$ground]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->moveClock('+25 hours');
        try {
            static::getContainer()->get(EndRemovalsEveryQuarterHour::class)();
            self::assertEqualsCanonicalizing([$theirs->getId()->toRfc4122(), $receipt->getId()->toRfc4122()], $this->em()->getConnection()->fetchFirstColumn('SELECT id::text FROM file'));
        } finally {
            $this->clockBack();
        }
    }

    /**
     * A floor leaves as every record does, through the records' one delete, asking nothing, and waits in « Récemment
     * supprimés »: its rectangles and its walls go with it, the locations drawn on it stay standing, undrawn, and putting
     * it back draws them again where nothing was drawn for them since.
     */
    public function testAFloorGoesToTheBinWithItsDrawingsAndComesBackDrawn(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'stock.remove']);
        $this->locations();
        $ground = $this->floor();
        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing(['locationId' => $this->rackId]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path('stock-floors', $ground).'/structures', $this->piece([]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Mezzanine', 'level' => 1, 'widthMetres' => '24', 'depthMetres' => '15']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $upstairs = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-floors', $upstairs).'/structures', $this->piece([]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path('stock-locations'), ['establishmentId' => $this->establishmentId, 'parentId' => $this->siteId, 'kind' => 'rack', 'code' => 'R2', 'name' => 'Rayonnage 2']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $upstairsRack = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-floors', $upstairs).'/drawings', $this->drawing(['locationId' => $upstairsRack]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $upstairsSpot = $this->spotOf($upstairsRack);
        self::assertNotNull($upstairsSpot);

        $this->sendJson('DELETE', $this->path('stock-floors', $ground));
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED, 'its own delete is retired');

        $this->postJson($this->path('record-removals'), ['subject' => 'venue_area', 'ids' => [$ground]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');
        $this->getJson($this->path('stock-floors'));
        self::assertSame(['Mezzanine'], array_column($this->jsonList(), 'name'));
        $this->getJson($this->path('stock-floors', $upstairs).'/structures');
        self::assertSame(['wall'], array_column($this->jsonList(), 'kind'), 'another floor keeps its building');
        $this->getJson($this->path('stock-locations'));
        self::assertContains('R1', array_column($this->jsonList(), 'code'), 'a location that is no longer drawn is still a location');
        self::assertNull($this->spotOf($this->rackId), 'undrawn while its floor is in the bin');
        self::assertSame(['R2' => $upstairs], array_column($this->jsonList(), 'drawnOnFloorId', 'code'), 'each place drawn says its floor');
        self::assertSame($upstairsSpot, $this->spotOf($upstairsRack), 'a location drawn on another floor stays drawn there');

        $this->postJson($this->path("record-removals/$removal/restore"), null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->path('stock-floors'));
        self::assertSame(['Rez-de-chaussée', 'Mezzanine'], array_column($this->jsonList(), 'name'));
        $this->getJson($this->path('stock-floors', $ground).'/drawings');
        self::assertSame([$this->rackId], array_column($this->jsonList(), 'locationId'), 'the rectangle came back');
        self::assertNotNull($this->spotOf($this->rackId), 'and the location is drawn on it again');
        $this->getJson($this->path('stock-floors', $ground).'/structures');
        self::assertSame(['wall'], array_column($this->jsonList(), 'kind'), 'the wall came back');
        self::assertSame($upstairsSpot, $this->spotOf($upstairsRack), 'and the other floor\'s location was never moved');

        $actions = $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_type = 'venue_area' ORDER BY action");
        self::assertContains('venue_area.deleted', $actions);
        self::assertContains('venue_area.restored', $actions);
    }

    /**
     * A location drawn on another floor while its own was in the bin stays where it was drawn since: the floor comes
     * back without it, and the restore says so in its own words, never as a link it could not write back.
     */
    public function testAFloorPutBackLeavesALocationDrawnElsewhereSinceWhereItIs(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'stock.remove']);
        $this->locations();
        $ground = $this->floor();
        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing(['locationId' => $this->rackId]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->postJson($this->path('record-removals'), ['subject' => 'venue_area', 'ids' => [$ground]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');
        self::assertSame([], $this->effects('records.links_cleared'), 'a location taken off the plan is no link the company chose to empty');
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Mezzanine', 'level' => 1, 'widthMetres' => '24', 'depthMetres' => '15']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $upstairs = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-floors', $upstairs).'/drawings', $this->drawing(['locationId' => $this->rackId]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $spot = $this->spotOf($this->rackId);

        $this->postJson($this->path("record-removals/$removal/restore"), null);
        self::assertResponseIsSuccessful();
        self::assertSame([['kind' => 'records.placed_not_restored', 'id' => $removal, 'params' => ['table' => 'stock_location', 'column' => 'spot_id', 'count' => 1]]], $this->effects('records.placed_not_restored'));
        self::assertSame([], $this->effects('records.links_not_restored'));
        self::assertSame($spot, $this->spotOf($this->rackId), 'still drawn upstairs');
        $this->getJson($this->path('stock-floors', $ground).'/drawings');
        self::assertSame([], $this->jsonList(), 'nothing of it drawn on the floor put back');
    }

    /** What each place holds and where it is drawn is read once for the list: more places, drawn too, ask nothing more. */
    public function testTheLocationsListAsksNoMoreForMorePlaces(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->locations();
        $ground = $this->floor();
        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing(['locationId' => $this->rackId]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->path('stock-locations'));
        $few = $this->tablesRead();
        foreach (range(10, 15) as $at) {
            $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing($this->newPlace('rack', 'R'.$at, 'Rayonnage '.$at)));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }

        $this->getJson($this->path('stock-locations'));

        self::assertSame(array_fill(0, 7, $ground), array_values(array_filter(array_column($this->jsonList(), 'drawnOnFloorId'))));
        self::assertSame($few, $this->tablesRead());
    }

    /** A floor put back on a level another floor has taken since is refused, and stays in the bin. */
    public function testAFloorPutBackOnALevelTakenSinceIsRefused(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'stock.remove']);
        $ground = $this->floor();
        $this->postJson($this->path('record-removals'), ['subject' => 'venue_area', 'ids' => [$ground]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->stringAt($this->json(), 'id');
        $this->floor();

        $this->postJson($this->path("record-removals/$removal/restore"), null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->getJson($this->path('stock-floors'));
        self::assertCount(1, $this->jsonList(), 'the floor in its place stays the only one');
    }

    /** Deleting a floor asks the permission that removes stock records; writing them is not enough. */
    public function testAFloorIsDeletedOnlyByWhoeverRemovesStockRecords(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();
        $this->postJson($this->path('record-removals'), ['subject' => 'venue_area', 'ids' => [$ground]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->getJson($this->path('stock-floors'));
        self::assertCount(1, $this->jsonList());
    }

    public function testWhatIsRefusedOnTheSurfaceIsRefusedWithItsField(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->locations();
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        $ground = $this->stringAt($this->json(), 'id');

        foreach ([
            ['width', ['locationId' => $this->rackId, 'width' => '0']],
            ['x', ['locationId' => $this->rackId, 'x' => '-1']],
            ['rotation', ['locationId' => $this->rackId, 'rotation' => 400]],
            ['locationId', ['locationId' => Uuid::v7()->toRfc4122()]],
        ] as [$field, $changes]) {
            $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing($changes));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertStringContainsString($field, (string) $this->client->getResponse()->getContent(), $field);
        }

        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing(['locationId' => Uuid::v7()->toRfc4122()]));
        self::assertSame([['propertyPath' => 'locationId', 'reason' => 'location_gone', 'params' => []]], $this->refusals(), 'a place removed since it was chosen: choose another');
    }

    /**
     * The floor's edge is the body the plan shows: a 6 m wall standing at 90° stands flush with the left edge at
     * x = -2.9, which the API and the database both keep, and 1 mm further is refused by its field.
     */
    public function testATurnedWallIsDrawnFlushWithTheLeftEdge(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->locations();
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        $ground = $this->stringAt($this->json(), 'id');
        $wall = ['locationId' => $this->rackId, 'x' => '-2.9', 'y' => '2.9', 'width' => '6', 'depth' => '0.2', 'rotation' => 90];

        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing([...$wall, 'x' => '-2.901']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('left side', (string) $this->client->getResponse()->getContent());

        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing($wall));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->getJson($this->path('stock-floors', $ground).'/drawings');
        self::assertSame([['-2.900', '2.900', 90]], \array_map(static fn (array $row): array => [$row['x'] ?? null, $row['y'] ?? null, $row['rotation'] ?? null], $this->jsonList()));

        // The building's own walls follow the same edge: the 6,9 m wall laid across the top, turned, and flush with it.
        $this->postJson($this->path('stock-floors', $ground).'/structures', $this->piece(['x' => '4', 'y' => '-3.35', 'width' => '0.2', 'depth' => '6.9', 'rotation' => 270]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['4.000', '-3.350'], [$this->json()['x'], $this->json()['y']]);
    }

    public function testAReaderDrawsNothingAndAnotherCompanysPlansAreNotThere(): void
    {
        $this->signedIn(['stock.read']);

        // Not 403: a permission the caller does not hold answers as a company they are not in does, so what a
        // company draws cannot be probed for from outside it.
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->getJson($this->path('stock-floors'));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->jsonList());

        $stranger = $this->createCompany('Voisine');
        $this->getJson('/api/companies/'.$stranger->getId()->toRfc4122().'/stock-floors');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * Repeating a rack down an aisle (the approved canvas's Repeat board): one call makes the copies AND the stock
     * locations they are, because a rack that is drawn and does not exist is a picture rather than a place.
     *
     * The three refusals are checked on the surface and not only in the use case, because each names a different box
     * of the same four-box form and a person given a bare "invalid" has to guess which one to change.
     */
    public function testARackIsRepeatedDownTheAisleAsLocationsAndRectanglesAtOnce(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->locations();
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        $ground = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing(['locationId' => $this->rackId]));
        $drawing = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path('stock-drawings', $drawing).'/repeat', $this->repeat([]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $made = $this->arrayAt($this->json(), 'drawings');
        self::assertSame(['R2', 'R3', 'R4'], array_column($made, 'locationCode'));
        // Down the floor by the rack's own depth plus the free floor between two of them: 0,6 + 0,6.
        self::assertSame(['5.200', '6.400', '7.600'], array_column($made, 'y'));
        self::assertSame(['2.500', '2.500', '2.500'], array_column($made, 'x'));

        // Each copy is a stock location of its own, under the same parent, ready for goods.
        $this->getJson($this->path('stock-locations'));
        self::assertSame(['R2', 'R3', 'R4'], array_values(array_filter(
            array_column($this->jsonList(), 'code'),
            static fn (mixed $code): bool => \in_array($code, ['R2', 'R3', 'R4'], true),
        )));

        // Four rectangles on the floor now: the one repeated and the three made from it.
        $this->getJson($this->path('stock-floors', $ground).'/drawings');
        self::assertCount(4, $this->jsonList());

        // A code already taken stops the whole run and says WHICH one, so the person knows what to change.
        $this->postJson($this->path('stock-drawings', $drawing).'/repeat', $this->repeat(['firstCode' => 'R3']));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'firstCode', 'reason' => 'code_taken', 'params' => ['code' => 'R3']]], $this->refusals());

        // A copy stepping off the floor is refused BEFORE anything is written, naming the side it left by.
        $this->postJson($this->path('stock-drawings', $drawing).'/repeat', $this->repeat(['way' => 'up', 'count' => 9, 'firstCode' => 'R9']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('y', (string) $this->client->getResponse()->getContent());

        $this->postJson($this->path('stock-drawings', $drawing).'/repeat', $this->repeat(['firstCode' => 'RAYONNAGE', 'count' => 1]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // Nothing of any of the three refusals reached the floor.
        $this->getJson($this->path('stock-floors', $ground).'/drawings');
        self::assertCount(4, $this->jsonList());
    }

    /** The plan takes a repeat back from its answer alone: each copy undrawn on the version answered, its place deleted. */
    public function testARepeatIsTakenBackFromWhatItAnswered(): void
    {
        $this->signedIn(['stock.read', 'stock.write', 'stock.remove']);
        $this->locations();
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        $ground = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing(['locationId' => $this->rackId]));
        $drawing = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-drawings', $drawing).'/repeat', $this->repeat([]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $made = $this->arrayAt($this->json(), 'drawings');
        self::assertCount(3, $made);

        $this->postJson($this->path('stock-floors', $ground).'/drawing-changes', ['erasures' => \array_map(
            static fn (mixed $copy): array => \is_array($copy) ? ['drawingId' => $copy['id'] ?? null, 'version' => $copy['version'] ?? null] : [],
            $made,
        )]);
        self::assertResponseIsSuccessful();
        foreach (array_column($made, 'locationId') as $place) {
            self::assertIsString($place);
            $this->postJson($this->path('record-removals'), ['subject' => 'stock_location', 'ids' => [$place]]);
            self::assertResponseIsSuccessful();
        }

        $this->getJson($this->path('stock-floors', $ground).'/drawings');
        self::assertSame([$drawing], array_column($this->jsonList(), 'id'));
        $this->getJson($this->path('stock-locations'));
        $codes = array_column($this->jsonList(), 'code');
        self::assertContains('R1', $codes);
        foreach (['R2', 'R3', 'R4'] as $code) {
            self::assertNotContains($code, $codes);
        }
    }

    /** A bin is kept in its rack, never drawn: a place on the plan is taken off it before it becomes one. */
    public function testAPlaceDrawnOnThePlanDoesNotBecomeABinUntilItIsTakenOff(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->locations();
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        $this->postJson($this->path('stock-floors', $this->stringAt($this->json(), 'id')).'/drawings', $this->drawing(['locationId' => $this->rackId]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $drawing = $this->stringAt($this->json(), 'id');
        $asBin = function (): void {
            $this->getJson($this->path('stock-locations'));
            $rack = array_values(array_filter($this->jsonList(), fn (array $row): bool => $row['id'] === $this->rackId))[0];
            $this->sendJson('PUT', $this->path('stock-locations', $this->rackId), ['establishmentId' => $this->establishmentId, 'parentId' => $rack['parentId'], 'kind' => 'bin', 'code' => $rack['code'], 'name' => $rack['name'], 'version' => $rack['version']]);
        };

        $asBin();
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'kind', 'reason' => 'drawn_not_bin', 'params' => []]], $this->refusals());

        $this->sendJson('DELETE', $this->path('stock-drawings', $drawing));
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $asBin();
        self::assertResponseIsSuccessful();
    }

    public function testRepeatingNeedsTheWritePermissionAndARectangleOfThisCompany(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->locations();
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        $ground = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing(['locationId' => $this->rackId]));
        $drawing = $this->stringAt($this->json(), 'id');

        // A rectangle of nobody: not found rather than an empty repeat that reads as success.
        $this->postJson($this->path('stock-drawings', Uuid::v7()->toRfc4122()).'/repeat', $this->repeat([]));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // Re-found, never reused: the test client reboots the kernel between requests, so the company held since
        // setUp is detached by the time a second member is created for it.
        $mineNow = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($mineNow);
        $this->createUser('reader@twes.local', 'password-1234', $mineNow, ['stock.read'], 'lecteur');
        $this->login('reader@twes.local', 'password-1234');
        $this->postJson($this->path('stock-drawings', $drawing).'/repeat', $this->repeat(['firstCode' => 'R8']));
        // 404 and not 403, as every other company-scoped surface here: a member without the permission is told the
        // company is not theirs to act for rather than that it exists and is closed to them.
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function repeat(array $changes): array
    {
        return [...['count' => 3, 'spacing' => '0.6', 'way' => 'down', 'firstCode' => 'R2'], ...$changes];
    }

    /** The default site and a rack under it, so a rectangle has something real to name. */
    private function locations(): void
    {
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();
        $this->siteId = $this->stringAt($this->jsonList()[0], 'id');
        $this->postJson($this->path('stock-locations'), [
            'establishmentId' => $this->establishmentId,
            'parentId' => $this->siteId,
            'kind' => 'rack',
            'code' => 'R1',
            'name' => 'Rayonnage 1',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->rackId = $this->stringAt($this->json(), 'id');
    }

    /**
     * A rack or a zone posed from the palette creates its location along with its rectangle (docs/SPEC.md § 7, the
     * stock map brief § 5.3, parked finding D): drawing a rack that does not exist yet was a box nobody could save.
     */
    public function testAPlacePosedFromThePaletteIsCreatedWithItsRectangle(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();
        $drawings = $this->path('stock-floors', $ground).'/drawings';

        $this->postJson($drawings, $this->drawing($this->newPlace('rack', 'R9', 'Rayonnage 9')));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['R9', 'Rayonnage 9', 'rack'], [$this->json()['locationCode'], $this->json()['locationName'], $this->json()['locationKind']]);
        $made = $this->stringAt($this->json(), 'locationId');

        // A location of the floor's establishment like any other, under its default place when it stands in no zone.
        $this->getJson($this->path('stock-locations'));
        $site = $this->jsonList()[0];
        $created = array_values(array_filter($this->jsonList(), static fn (array $one): bool => $made === $one['id']));
        self::assertCount(1, $created);
        self::assertSame([$this->establishmentId, $site['id']], [$created[0]['establishmentId'], $created[0]['parentId']]);

        // A code already taken is a conflict, and nothing is drawn for it.
        $this->postJson($drawings, $this->drawing($this->newPlace('rack', 'R9', 'Doublon')));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'newLocationCode', 'reason' => 'code_taken', 'params' => ['code' => 'R9']]], $this->refusals());
        $this->getJson($drawings);
        self::assertCount(1, $this->jsonList());

        // A rectangle names a place one way: an existing one or a new one, never both and never neither.
        $kinds = implode(', ', \array_map(static fn (StockLocationKind $each): string => $each->value, StockLocationKind::cases()));
        foreach ([
            'locationId' => [$this->drawing([]), ['value_required', []]],
            'newLocationCode' => [$this->drawing(['locationId' => $made, ...$this->newPlace('rack', 'R10', 'Rayonnage 10')]), ['invalid_value', []]],
            'newLocationKind' => [$this->drawing($this->newPlace('moat', 'M10', 'Douve 10')), ['not_one_of', ['choices' => $kinds]]],
        ] as $field => [$sent, $refusal]) {
            $this->postJson($drawings, $sent);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertSame($refusal, $this->refusalOf($field), $field);
        }

        // Moving a rectangle never creates a place: that is drawing a new one.
        $this->getJson($drawings);
        $drawing = $this->stringAt($this->jsonList()[0], 'id');
        $this->sendJson('PUT', $this->path('stock-drawings', $drawing), $this->drawing(['locationId' => $made, ...$this->newPlace('rack', 'R11', 'Rayonnage 11'), 'version' => 1]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['invalid_value', []], $this->refusalOf('newLocationCode'));
    }

    /**
     * The new place is put in the zone it is drawn in: the innermost drawn zone holding its centre, as the zone
     * stands, turned or not. A rack drawn in « Zone A » is a place of zone A without anybody saying so twice.
     */
    public function testANewPlaceIsPutInTheZoneItIsDrawnIn(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();
        $drawings = $this->path('stock-floors', $ground).'/drawings';

        // A 10 × 2 m zone turned a quarter turn about its centre (7, 7): it covers x 6 to 8 and y 2 to 12.
        $this->postJson($drawings, $this->drawing(['x' => '2', 'y' => '6', 'width' => '10', 'depth' => '2', 'rotation' => 90, ...$this->newPlace('zone', 'ZA', 'Zone A')]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $zoneA = $this->stringAt($this->json(), 'locationId');
        // And a smaller one inside it, around (7, 4).
        $this->postJson($drawings, $this->drawing(['x' => '6.5', 'y' => '3', 'width' => '1', 'depth' => '2', ...$this->newPlace('zone', 'ZB', 'Zone B')]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $zoneB = $this->stringAt($this->json(), 'locationId');

        foreach ([
            // Centre (7, 4): inside both, so the inner zone.
            ['R1', ['x' => '6.75', 'y' => '3.75', 'width' => '0.5', 'depth' => '0.5'], $zoneB],
            // Centre (7, 10): inside the turned zone only, where the unturned one would not reach.
            ['R2', ['x' => '6.75', 'y' => '9.75', 'width' => '0.5', 'depth' => '0.5'], $zoneA],
            // Centre (3, 7): inside the unturned zone's box, outside the turned one, so no zone at all.
            ['R3', ['x' => '2.75', 'y' => '6.75', 'width' => '0.5', 'depth' => '0.5'], null],
        ] as [$code, $at, $parent]) {
            $this->postJson($drawings, $this->drawing([...$at, ...$this->newPlace('rack', $code, 'Rayonnage')]));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $code);
            $made = $this->stringAt($this->json(), 'locationId');
            $this->getJson($this->path('stock-locations'));
            $site = $this->stringAt($this->jsonList()[0], 'id');
            $created = array_values(array_filter($this->jsonList(), static fn (array $one): bool => $made === $one['id']));
            self::assertSame($parent ?? $site, $created[0]['parentId'], $code);
        }
    }

    /**
     * A zone turns clockwise, as the screen draws it. A quarter turn reads the same either way, so an eighth turn is
     * what tells them apart: a 4 × 2 m zone turned 45° about (10, 10) reaches down and to the right along its length.
     */
    public function testAZoneTurnedAnEighthTurnHoldsWhatItCoversClockwise(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();
        $drawings = $this->path('stock-floors', $ground).'/drawings';

        $this->postJson($drawings, $this->drawing(['x' => '8', 'y' => '9', 'width' => '4', 'depth' => '2', 'rotation' => 45, ...$this->newPlace('zone', 'ZT', 'Zone tournée')]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $turned = $this->stringAt($this->json(), 'locationId');

        foreach ([
            // Centre (11.06, 11.06): 1.5 m along the zone's length, clockwise. Counter-clockwise it would lie outside.
            ['RT1', ['x' => '10.81', 'y' => '10.81'], $turned],
            // Centre (8.94, 11.06): where a counter-clockwise turn would reach, and the zone does not.
            ['RT2', ['x' => '8.69', 'y' => '10.81'], null],
        ] as [$code, $at, $parent]) {
            $this->postJson($drawings, $this->drawing([...$at, 'width' => '0.5', 'depth' => '0.5', ...$this->newPlace('rack', $code, 'Rayonnage')]));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $code);
            $made = $this->stringAt($this->json(), 'locationId');
            $this->getJson($this->path('stock-locations'));
            $site = $this->stringAt($this->jsonList()[0], 'id');
            $created = array_values(array_filter($this->jsonList(), static fn (array $one): bool => $made === $one['id']));
            self::assertSame($parent ?? $site, $created[0]['parentId'], $code);
        }
    }

    /**
     * The place and its rectangle are one unit of work: a new place refused at its drawing leaves no location
     * behind. A bin is the refusal the drawing makes and the creation does not — a bin is placed in its rack.
     */
    public function testANewPlaceRefusedAtItsDrawingLeavesNoLocationBehind(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();

        $this->postJson($this->path('stock-floors', $ground).'/drawings', $this->drawing($this->newPlace('bin', 'B9', 'Casier 9')));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['bin_in_rack', []], $this->refusalOf('newLocationKind'));

        $this->getJson($this->path('stock-locations'));
        self::assertNotContains('B9', array_column($this->jsonList(), 'code'));
    }

    public function testTheBuildingIsDrawnBesideTheStockAndIsNoneOfIt(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->locations();
        $ground = $this->floor();

        // The helper sends no `name` key at all, which is the common case: most walls are just walls.
        $this->postJson($this->path('stock-floors', $ground).'/structures', $this->piece([]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $wall = $this->stringAt($this->json(), 'id');
        self::assertSame('', $this->json()['name'], 'a piece nobody named is named nothing, not null');
        self::assertSame(['wall', '0.000', '0.000', '6.900', '0.200', 0, '3.000'], [
            $this->json()['kind'], $this->json()['x'], $this->json()['y'],
            $this->json()['width'], $this->json()['depth'], $this->json()['rotation'], $this->json()['height'],
        ]);
        self::assertSame($ground, $this->json()['floorId']);

        // The whole reason it is its own layer: a wall is not a place, so nothing of it reaches the stock at all.
        $this->getJson($this->path('stock-locations'));
        self::assertNotContains('wall', array_column($this->jsonList(), 'kind'));
        $this->getJson($this->path('stock-floors', $ground).'/drawings');
        self::assertSame([], $this->jsonList(), 'the building is on no stock drawing');

        // Traced with the wall tool and really the doorway: the rectangle is right, only the kind is wrong.
        // The store already calls it something, and that is written down with the correction, trimmed.
        $this->sendJson('PUT', $this->path('stock-structures', $wall), $this->piece(['kind' => 'door', 'width' => '0.9', 'height' => '2.1', 'name' => '  Porte du quai 2  ', 'version' => 1]));
        self::assertResponseIsSuccessful();
        self::assertSame(['door', '0.900', '2.100'], [$this->json()['kind'], $this->json()['width'], $this->json()['height']]);
        self::assertSame('Porte du quai 2', $this->json()['name']);

        $this->getJson($this->path('stock-floors', $ground).'/structures');
        self::assertSame(['door'], array_column($this->jsonList(), 'kind'));
        self::assertSame(['Porte du quai 2'], array_column($this->jsonList(), 'name'), 'the name is read back with the plan');

        $this->sendJson('DELETE', $this->path('stock-structures', $wall));
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->getJson($this->path('stock-floors', $ground).'/structures');
        self::assertSame([], $this->jsonList());
    }

    /** A floor's form and a piece's revision name the version they were opened at; one saved since answers 409. */
    public function testAFloorOrAPieceRevisedOverAVersionSavedSinceIsRefusedAndOneWithoutAVersionToo(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();
        $floor = ['name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15', 'imageFileId' => null, 'imageMetresWide' => null, 'imageOpacity' => 35];
        $this->getJson($this->path('stock-floors'));
        $read = $this->intAt($this->jsonList()[0], 'version');

        $this->sendJson('PUT', $this->path('stock-floors', $ground), [...$floor, 'version' => $read]);
        self::assertResponseIsSuccessful();
        self::assertSame($read, $this->json()['version'], 'a floor saved as it stood is not another version');
        $this->sendJson('PUT', $this->path('stock-floors', $ground), [...$floor, 'name' => 'Quai', 'widthMetres' => '30', 'version' => $read]);
        self::assertResponseIsSuccessful();
        $saved = $this->intAt($this->json(), 'version');
        self::assertGreaterThan($read, $saved);

        $this->sendJson('PUT', $this->path('stock-floors', $ground), [...$floor, 'name' => 'Réserve', 'version' => $read]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->sendJson('PUT', $this->path('stock-floors', $ground), [...$floor, 'name' => 'Réserve']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('version', (string) $this->client->getResponse()->getContent());
        $this->getJson($this->path('stock-floors'));
        self::assertSame(['Quai', '30.000', $saved], [$this->jsonList()[0]['name'], $this->jsonList()[0]['widthMetres'], $this->jsonList()[0]['version']]);

        $this->postJson($this->path('stock-floors', $ground).'/structures', $this->piece([]));
        $wall = $this->stringAt($this->json(), 'id');
        self::assertSame(1, $this->json()['version']);
        $this->sendJson('PUT', $this->path('stock-structures', $wall), $this->piece(['name' => 'Mur nord', 'version' => 1]));
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['version']);
        $this->sendJson('PUT', $this->path('stock-structures', $wall), $this->piece(['kind' => 'door', 'version' => 1]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->sendJson('PUT', $this->path('stock-structures', $wall), $this->piece(['kind' => 'door']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->getJson($this->path('stock-floors', $ground).'/structures');
        self::assertSame([['wall', 'Mur nord', 2]], \array_map(static fn (array $piece): array => [$piece['kind'], $piece['name'], $piece['version']], $this->jsonList()));
    }

    public function testAPieceOfStructureIsRefusedWithItsFieldAndNeedsTheWritePermission(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $this->locations();
        $ground = $this->floor();

        // A tool the board has not got, and a piece with no surface: both name what is wrong rather than 500.
        $this->postJson($this->path('stock-floors', $ground).'/structures', $this->piece(['kind' => 'moat']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->postJson($this->path('stock-floors', $ground).'/structures', $this->piece(['depth' => '0']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('depth', (string) $this->client->getResponse()->getContent());

        // Longer than the column holds: refused at the door rather than cut to fit and read back as a different name.
        $this->postJson($this->path('stock-floors', $ground).'/structures', $this->piece(['name' => str_repeat('m', 121)]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // A wall thinner than any rack the palette would pose is still a wall, and is accepted as measured.
        $this->postJson($this->path('stock-floors', $ground).'/structures', $this->piece(['depth' => '0.05']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $thin = $this->stringAt($this->json(), 'id');

        // A reader sees the building and builds none of it, and a piece of another company's is not found at all.
        // The company is re-found: the test client reboots the kernel between requests, so the instance this case
        // opened with is detached by now and persisting a membership through it would insert a second company.
        $mineNow = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');
        $this->createUser('reader@twes.local', 'password-1234', $mineNow, ['stock.read'], 'lecteur');
        $this->login('reader@twes.local', 'password-1234');
        $this->getJson($this->path('stock-floors', $ground).'/structures');
        self::assertSame(['wall'], array_column($this->jsonList(), 'kind'));
        $this->sendJson('DELETE', $this->path('stock-structures', $thin));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('PUT', $this->path('stock-structures', Uuid::v7()->toRfc4122()), $this->piece(['version' => 1]));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * A group chosen on the plan is moved, turned and undrawn as one step: one request, all of it or none of it, and
     * the inverse of that step is a request of the same shape, which is what one « Annuler » sends.
     */
    public function testAGroupIsMovedAndUndrawnInOneRequestAndPutBackByAnother(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();
        $drawings = $this->path('stock-floors', $ground).'/drawings';
        $this->postJson($drawings, $this->drawing($this->newPlace('rack', 'R1', 'Rayonnage 1')));
        $rack = $this->stringAt($this->json(), 'id');
        $this->postJson($drawings, $this->drawing([...$this->newPlace('zone', 'Z1', 'Visserie'), 'x' => '10', 'y' => '8', 'width' => '4', 'depth' => '2']));
        $zone = $this->stringAt($this->json(), 'id');
        $zoneLocation = $this->stringAt($this->json(), 'locationId');
        $changes = $this->path('stock-floors', $ground).'/drawing-changes';
        $chosen = $this->versions($drawings);

        $this->postJson($changes, [
            'moves' => [['drawingId' => $rack, ...$this->drawing(['x' => '5', 'y' => '6', 'rotation' => 90]), 'version' => $chosen[$rack]]],
            'erasures' => [['drawingId' => $zone, 'version' => $chosen[$zone]]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        // The answer is the floor as the step left it, so the screen needs no second read to show it.
        $after = $this->arrayAt($this->json(), 'drawings');
        self::assertSame(
            [['R1'], ['5.000'], ['6.000'], [90]],
            [array_column($after, 'locationCode'), array_column($after, 'x'), array_column($after, 'y'), array_column($after, 'rotation')],
        );
        self::assertSame([$rack], array_column($after, 'id'), 'moved, not drawn again');
        // Each rectangle carries the version the step left it at, which is what « Annuler » sends back.
        $moved = array_column($after, 'version', 'id')[$rack] ?? null;
        self::assertIsInt($moved);
        self::assertGreaterThan($chosen[$rack], $moved);
        // Undrawn, the zone is still a place.
        $this->getJson($this->path('stock-locations'));
        self::assertContains('Z1', array_column($this->jsonList(), 'code'));

        // « Annuler »: the rack back where it stood, the zone drawn again for the same place.
        $this->postJson($changes, [
            'draws' => [['locationId' => $zoneLocation, ...$this->drawing(['x' => '10', 'y' => '8', 'width' => '4', 'depth' => '2'])]],
            'moves' => [['drawingId' => $rack, ...$this->drawing([]), 'version' => $moved]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->getJson($drawings);
        $now = \array_map(
            static fn (array $one): array => [$one['locationCode'], $one['x'], $one['y'], $one['width'], $one['rotation']],
            $this->jsonList(),
        );
        sort($now);
        self::assertSame([['R1', '2.500', '4.000', '3.900', 0], ['Z1', '10.000', '8.000', '4.000', 0]], $now);
    }

    /**
     * Everything a group step names is resolved before anything is written, so a refusal anywhere leaves the floor as
     * it was, and says WHICH entry it refuses: a group of twelve answered with a bare "x" leaves a person guessing.
     */
    public function testAGroupStepIsRefusedWholeNamingTheEntryItRefuses(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();
        $drawings = $this->path('stock-floors', $ground).'/drawings';
        $this->postJson($drawings, $this->drawing($this->newPlace('rack', 'R1', 'Rayonnage 1')));
        $rack = $this->stringAt($this->json(), 'id');
        $rackLocation = $this->stringAt($this->json(), 'locationId');
        $this->postJson($drawings, $this->drawing([...$this->newPlace('rack', 'R2', 'Rayonnage 2'), 'y' => '6']));
        $other = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Étage 1', 'level' => 1, 'widthMetres' => '24', 'depthMetres' => '15']);
        $upstairs = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-floors', $upstairs).'/drawings', $this->drawing($this->newPlace('rack', 'R3', 'Rayonnage 3')));
        $elsewhere = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('stock-locations'), ['establishmentId' => $this->establishmentId, 'parentId' => null, 'kind' => 'rack', 'code' => 'R9', 'name' => 'Rayonnage 9']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $loose = $this->stringAt($this->json(), 'id');
        $changes = $this->path('stock-floors', $ground).'/drawing-changes';

        foreach ([
            ['moves[1].x', ['moves' => [$this->moved($rack), $this->moved($other, ['x' => '-1'])]]],
            ['moves[1].drawingId', ['moves' => [$this->moved($rack), $this->moved(Uuid::v7()->toRfc4122())]]],
            ['moves[0].drawingId', ['moves' => [$this->moved($elsewhere)]]],
            ['erasures[0].drawingId', ['moves' => [$this->moved($rack)], 'erasures' => [$this->erased($rack)]]],
            ['erasures[1].drawingId', ['erasures' => [$this->erased($other), $this->erased($elsewhere)]]],
            ['erasures[0].drawingId', ['erasures' => [$rack]]],
            ['erasures[0].version', ['erasures' => [['drawingId' => $rack]]]],
            ['moves[0].version', ['moves' => [['drawingId' => $rack, ...$this->drawing([])]]]],
            ['moves[1].version', ['moves' => [$this->moved($rack), $this->moved($other, ['version' => 0])]]],
            ['draws[0].locationId', ['moves' => [$this->moved($rack)], 'draws' => [['locationId' => Uuid::v7()->toRfc4122(), ...$this->drawing([])]]]],
            ['draws[0].locationId', ['draws' => [['locationId' => $rackLocation, ...$this->drawing([])]]]],
            ['draws[1].locationId', ['draws' => [['locationId' => $loose, ...$this->drawing([])], ['locationId' => $loose, ...$this->drawing([])]]]],
            ['moves', ['moves' => ['first' => $this->moved($rack)]]],
            ['moves[0].y', ['moves' => [['drawingId' => $rack, 'x' => '7']]]],
        ] as [$field, $body]) {
            $this->postJson($changes, $body);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertStringContainsString($field.':', (string) $this->client->getResponse()->getContent(), $field);
        }

        // A drawing the domain refuses names its field as a violation, which the screen reads under it; the shapes above
        // that only a crafted request sends stay a plain answer.
        $this->postJson($changes, ['moves' => [$this->moved($rack), $this->moved($other, ['x' => '-1'])]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['moves[1].x'], array_column($this->refusals(), 'propertyPath'));

        // Nothing of any of them reached the floor.
        $this->getJson($drawings);
        $now = \array_map(static fn (array $one): array => [$one['locationCode'], $one['x'], $one['y']], $this->jsonList());
        sort($now);
        self::assertSame([['R1', '2.500', '4.000'], ['R2', '2.500', '6.000']], $now);

        // And it is written by whoever may arrange stock, and only on a floor of this company.
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/stock-floors/'.Uuid::v7()->toRfc4122().'/drawing-changes', ['moves' => [$this->moved($rack)]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $mineNow = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($mineNow);
        $this->createUser('reader@twes.local', 'password-1234', $mineNow, ['stock.read'], 'lecteur');
        $this->login('reader@twes.local', 'password-1234');
        $this->postJson($changes, ['moves' => [$this->moved($rack)]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * A rectangle moved or undrawn by a group stands on the version it was chosen at: one changed since refuses the
     * whole step, the floor is read again, and the move is made on what is there rather than over someone's change.
     */
    public function testAGroupStepOverARectangleChangedSinceIsRefusedWhole(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();
        $drawings = $this->path('stock-floors', $ground).'/drawings';
        $this->postJson($drawings, $this->drawing($this->newPlace('rack', 'R1', 'Rayonnage 1')));
        $rack = $this->stringAt($this->json(), 'id');
        $this->postJson($drawings, $this->drawing([...$this->newPlace('rack', 'R2', 'Rayonnage 2'), 'y' => '6']));
        $other = $this->stringAt($this->json(), 'id');
        $otherLocation = $this->stringAt($this->json(), 'locationId');
        $chosen = $this->versions($drawings);
        $changes = $this->path('stock-floors', $ground).'/drawing-changes';

        // Someone else moves R2 while the group is chosen.
        $this->sendJson('PUT', $this->path('stock-drawings', $other), $this->drawing(['locationId' => $otherLocation, 'y' => '9', 'version' => $chosen[$other]]));
        self::assertResponseIsSuccessful();

        foreach ([
            ['moves' => [$this->moved($rack, ['version' => $chosen[$rack]]), $this->moved($other, ['version' => $chosen[$other]])]],
            ['erasures' => [$this->erased($rack, $chosen[$rack]), $this->erased($other, $chosen[$other])]],
        ] as $at => $step) {
            $this->postJson($changes, $step);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, (string) $at);
            self::assertSame('/problems/record-changed', $this->json()['type']);
        }
        $this->getJson($drawings);
        $now = \array_map(static fn (array $one): array => [$one['locationCode'], $one['x'], $one['y']], $this->jsonList());
        sort($now);
        self::assertSame([['R1', '2.500', '4.000'], ['R2', '2.500', '9.000']], $now, 'R1 untouched, R2 as the other person left it');

        // Made again on the floor as it is read now, the step goes through.
        $read = $this->versions($drawings);
        $this->postJson($changes, ['moves' => [$this->moved($rack, ['version' => $read[$rack]]), $this->moved($other, ['version' => $read[$other]])]]);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    /**
     * A rectangle saved over a version saved since is refused, and pointing it at another place is a change of its own:
     * two people relabelling the same rectangle are told, rather than the later silently undoing the earlier.
     */
    public function testADrawingSavedOverAVersionSavedSinceIsRefusedAndRelabellingMovesItsVersion(): void
    {
        $this->signedIn(['stock.read', 'stock.write']);
        $ground = $this->floor();
        $drawings = $this->path('stock-floors', $ground).'/drawings';
        $this->locations();
        $this->postJson($drawings, $this->drawing($this->newPlace('rack', 'R2', 'Rayonnage 2')));
        $drawing = $this->stringAt($this->json(), 'id');
        $first = $this->stringAt($this->json(), 'locationId');
        $read = $this->intAt($this->json(), 'version');

        // Pointed at another place where it stands: nothing of the rectangle moved, and still it is another version.
        $this->sendJson('PUT', $this->path('stock-drawings', $drawing), $this->drawing(['locationId' => $this->rackId, 'version' => $read]));
        self::assertResponseIsSuccessful();
        $relabelled = $this->intAt($this->json(), 'version');
        self::assertGreaterThan($read, $relabelled);

        $this->sendJson('PUT', $this->path('stock-drawings', $drawing), $this->drawing(['locationId' => $first, 'version' => $read]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->sendJson('PUT', $this->path('stock-drawings', $drawing), $this->drawing(['locationId' => $first]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('version', (string) $this->client->getResponse()->getContent());

        $this->getJson($drawings);
        self::assertSame([['R1', $relabelled]], \array_map(static fn (array $one): array => [$one['locationCode'], $one['version']], $this->jsonList()));
    }

    /**
     * A rectangle of a group moved to x = 7, with whatever else the case changes, on version 1 unless the case says.
     *
     * @param array<string, mixed> $at
     *
     * @return array<string, mixed>
     */
    private function moved(string $id, array $at = []): array
    {
        return ['drawingId' => $id, ...$this->drawing(['x' => '7', 'version' => 1, ...$at])];
    }

    /** @return array{drawingId: string, version: int} */
    private function erased(string $id, int $version = 1): array
    {
        return ['drawingId' => $id, 'version' => $version];
    }

    /**
     * Each rectangle of a floor and the version it is read at, as a group is chosen at.
     *
     * @return array<string, int>
     */
    private function versions(string $drawings): array
    {
        $this->getJson($drawings);
        $versions = [];
        foreach ($this->jsonList() as $one) {
            $versions[$this->stringAt($one, 'id')] = $this->intAt($one, 'version');
        }

        return $versions;
    }

    /** A floor to build on, which every structure case needs and none of them is about. */
    private function floor(): string
    {
        $this->postJson($this->path('stock-floors'), ['establishmentId' => $this->establishmentId, 'name' => 'Rez-de-chaussée', 'level' => 0, 'widthMetres' => '24', 'depthMetres' => '15']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /**
     * The canvas's own partition: 6,90 × 0,20 m.
     *
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function piece(array $changes): array
    {
        return [...['kind' => 'wall', 'x' => '0', 'y' => '0', 'width' => '6.9', 'depth' => '0.2', 'rotation' => 0, 'height' => '3'], ...$changes];
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function drawing(array $changes): array
    {
        return [...['x' => '2.5', 'y' => '4', 'width' => '3.9', 'depth' => '0.6', 'rotation' => 0, 'height' => '2.1'], ...$changes];
    }

    /** @return array<string, string> */
    private function newPlace(string $kind, string $code, string $name): array
    {
        return ['newLocationKind' => $kind, 'newLocationCode' => $code, 'newLocationName' => $name];
    }

    /** The rectangle a location is drawn as, read where the stock keeps it. */
    private function spotOf(string $locationId): ?string
    {
        $spot = $this->em()->getConnection()->fetchOne('SELECT spot_id FROM stock_location WHERE id = :id', ['id' => $locationId]);

        return \is_string($spot) ? $spot : null;
    }

    private function path(string $resource, ?string $id = null): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource.(null === $id ? '' : '/'.$id);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('map@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('map@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }
}
