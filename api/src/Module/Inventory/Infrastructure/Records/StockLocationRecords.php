<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Records;

use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Inventory\Infrastructure\Module\InventoryModule;
use App\Records\Application\DeclaresRecordReferences;
use App\Records\Application\RecordMerge;
use App\Records\Application\RecordReference;
use App\Records\Application\RecordSubject;

/**
 * A stock location is deleted while it holds no other place and no goods have moved through it, kept the company's window and put
 * back as it was, the homes of the products kept there with it, by whoever writes stock. The establishment's default
 * location is where goods go when nothing else is named, so it is never one of the records a person deletes. Locations
 * are not merged: the goods each one saw stay where they were counted.
 */
final readonly class StockLocationRecords implements DeclaresRecordReferences
{
    public function subjects(): array
    {
        return [new RecordSubject('stock_location', StockPermission::WRITE, InventoryModule::KEY, ['code', 'name'], whereColumn: 'is_default', whereValues: ['false'], removePermission: StockPermission::REMOVE)];
    }

    public function references(): array
    {
        return [
            RecordReference::uses('stock_location', 'parent_id', 'stock_location', RecordMerge::Ignored, 'A place sits inside the place that holds it.'),
            RecordReference::uses('stock_movement', 'location_id', 'stock_location', RecordMerge::Ignored, 'A movement names the place the goods went in or out of.'),
            RecordReference::uses('goods_receipt_line', 'location_id', 'stock_location', RecordMerge::Ignored, 'A receipt names the place the goods were put.'),
            RecordReference::owned('product_home_location', 'location_id', 'stock_location', RecordMerge::Ignored, 'A product kept at the place loses that home with it and finds it again when it comes back.'),
            // An establishment's whole tree goes with it, its default place included, while it holds nothing and none has served.
            RecordReference::owned('stock_location', 'establishment_id', 'establishment', RecordMerge::Ignored, 'The places of an establishment are its own.'),
            RecordReference::ignored('stock_location', 'parent_id', 'establishment', 'A place sits inside another of its own establishment: both go together.')
                ->below('stock_location', 'establishment_id'),
            RecordReference::uses('stock_movement', 'location_id', 'establishment', RecordMerge::Ignored, 'A movement names one of the establishment\'s places: goods went in or out there.')
                ->below('stock_location', 'establishment_id'),
            RecordReference::uses('goods_receipt_line', 'location_id', 'establishment', RecordMerge::Ignored, 'A receipt names one of the establishment\'s places.')
                ->below('stock_location', 'establishment_id'),
            RecordReference::owned('product_home_location', 'location_id', 'establishment', RecordMerge::Ignored, 'A product kept in the establishment loses its places there with it.')
                ->below('stock_location', 'establishment_id'),
            RecordReference::owned('product_home_location', 'establishment_id', 'establishment', RecordMerge::Ignored, 'A product\'s place names the establishment it is in, and goes with that place.'),
            RecordReference::owned('product_reorder_point', 'establishment_id', 'establishment', RecordMerge::Ignored, 'When to reorder a product in an establishment is of no use without it.'),
        ];
    }
}
