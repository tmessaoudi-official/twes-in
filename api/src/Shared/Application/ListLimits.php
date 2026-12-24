<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application;

/**
 * The most entries a list handed in may hold, the operator's to set (`app.list_limits`): a request's work grows with
 * its lists, and one document of ten thousand lines held a worker for fifteen seconds.
 */
interface ListLimits
{
    /** A document's lines: an invoice, a quote, a delivery note, an order to a vendor, an expense, a receipt. */
    public const string DOCUMENT_LINES = 'document.lines';

    /** A record's name in each other language its documents print in (a tax, a unit). */
    public const string RECORD_NAMES = 'record.names';

    /** A party's registration numbers (a customer, a vendor, the company's own profile). */
    public const string RECORD_IDENTIFIERS = 'record.identifiers';

    /** The taxes a record or a document names: a customer's or a product's defaults, a document's own, an expense's printed ones. */
    public const string RECORD_TAXES = 'record.taxes';

    /** A record's custom field values (a customer, a product). */
    public const string RECORD_CUSTOM_FIELDS = 'record.custom_fields';

    /** The vendors a product is bought from. */
    public const string PRODUCT_VENDORS = 'product.vendors';

    /** The places one product is kept in: their order, a count's or a receipt's quantities by place. */
    public const string PRODUCT_PLACES = 'product.places';

    /** A gallery put in order: every photo of it, those a merge brought past the most one product takes included. */
    public const string PRODUCT_PHOTOS = 'product.photos';

    /** Each kind of change one stock map step saves (rectangles drawn, moved or undrawn, places created, building pieces). */
    public const string STOCK_MAP_CHANGES = 'stock_map.changes';

    /** The permissions a role holds. */
    public const string ROLE_PERMISSIONS = 'role.permissions';

    /** The prices one price list holds, each a product from a quantity. */
    public const string PRICE_LIST_ITEMS = 'price_list.items';

    /** The choices one custom field offers. */
    public const string CUSTOM_FIELD_CHOICES = 'custom_field.choices';

    /**
     * The records one question names by id: a form opening a document asks for every product and customer its lines and
     * header name, a stock column for every product shown. The web asks in questions of `ParameterListLimits::FLOORS`
     * ids at most, so the limit never goes below that.
     */
    public const string LOOKUP_IDS = 'lookup.ids';

    /**
     * What one action on a list's selection takes: invoices checked, printed or paid at once, delivery notes invoiced
     * at once, a sheet of product labels. A list selects within one page, so the limit never goes below the API's
     * largest page (`ParameterListLimits::FLOORS`).
     */
    public const string SELECTION = 'bulk.selection';

    /** At least 1. */
    public function most(string $list): int;
}
