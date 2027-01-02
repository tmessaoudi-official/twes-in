<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application;

use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Repository\ProductPhotoRepository;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The few products a person means while typing in a form. A document form
 * used to be handed every active product before it drew a single line; a catalogue of twenty thousand makes that a
 * payload nobody can wait for and a list nobody can scroll, so what a form gets now is what the words find.
 *
 * It answers the same shape the options endpoints did, so a line starts from the same three facts: the unit it is
 * sold in, its price, and the taxes it carries; and each row names its main photo, which the picker shows beside the
 * words, read once for the whole answer.
 */
final readonly class PickProducts
{
    /** @param int $shown what a picker shows at once, the operator's `app.pickers.shown` */
    public function __construct(private ProductRepository $products, private ProductPhotoRepository $photos, private int $shown)
    {
    }

    /**
     * @return list<array{id: string, reference: string, name: string, unitId: string, unitPriceNet: string, defaultTaxComponentIds: list<string>, tracking: string, active: bool, mainPhotoId: string|null}>
     */
    public function matching(Company $company, string $words): array
    {
        return $this->rows($company, $this->products->pick($company->getId(), $words, $this->shown));
    }

    /**
     * What the words find that a picker offering only `$offered` products (or every kind) leaves out, so an empty picker
     * says why rather than that nothing exists: the products switched off of the kind it offers, and, where it offers
     * goods alone, the services, on or off, which reactivating would not bring.
     *
     * @return array{deactivated: int, services: int}
     */
    public function unoffered(Company $company, string $words, ?ProductKind $offered = null): array
    {
        $id = $company->getId();

        return [
            'deactivated' => $this->products->countMatching($id, $words, false, $offered),
            'services' => ProductKind::Goods === $offered ? $this->products->countMatching($id, $words, null, ProductKind::Service) : 0,
        ];
    }

    /**
     * The same rows, for products a document already names — what a form opening one needs to show each line without
     * the catalogue. A RETIRED product is answered here and left out of `matching`: a line written last year still
     * names what was sold, but nobody puts it on a new one.
     * Every id is answered, never a picker's first few; how many one question may name is bounded where it is read
     * (`AskedIds`).
     *
     * @param list<Uuid> $ids
     *
     * @return list<array{id: string, reference: string, name: string, unitId: string, unitPriceNet: string, defaultTaxComponentIds: list<string>, tracking: string, active: bool, mainPhotoId: string|null}>
     */
    public function byIds(Company $company, array $ids): array
    {
        return $this->rows($company, $this->products->ofIdsInCompany($ids, $company->getId()));
    }

    /**
     * @param list<Product> $products
     *
     * @return list<array{id: string, reference: string, name: string, unitId: string, unitPriceNet: string, defaultTaxComponentIds: list<string>, tracking: string, active: bool, mainPhotoId: string|null}>
     */
    private function rows(Company $company, array $products): array
    {
        $photos = [] === $products ? [] : $this->photos->mainPhotoIdsOf(
            $company->getId(),
            \array_map(static fn (Product $product): Uuid => $product->getId(), $products),
        );

        return \array_map(static fn (Product $product): array => self::row($product, $photos[$product->getId()->toRfc4122()] ?? null), $products);
    }

    /** @return array{id: string, reference: string, name: string, unitId: string, unitPriceNet: string, defaultTaxComponentIds: list<string>, tracking: string, active: bool, mainPhotoId: string|null} */
    private static function row(Product $product, ?string $mainPhotoId): array
    {
        return [
            'id' => $product->getId()->toRfc4122(),
            'reference' => $product->getReference(),
            'name' => $product->getDetails()->name,
            'unitId' => $product->getUnit()->getId()->toRfc4122(),
            'unitPriceNet' => $product->getDetails()->unitPriceNet,
            'defaultTaxComponentIds' => $product->getDefaultTaxComponentIds(),
            // none, lot or serial: whether a line names the lot or serial handed over.
            'tracking' => $product->getTracking()->value,
            // Only a row read by id can be off: a search offers none.
            'active' => $product->isActive(),
            'mainPhotoId' => $mainPhotoId,
        ];
    }
}
