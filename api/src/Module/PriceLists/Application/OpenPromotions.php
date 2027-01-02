<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\PriceLists\Application;

use App\Module\PriceLists\Domain\Repository\PriceListRepository;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

/**
 * What the customer screen may say of a promotion: the price a document would start at for nobody in particular
 * (`ResolveUnitPrice`), at each quantity a row of a list for everyone names, where it is under the shelf price. Two lists
 * for everyone never both show: the one the company's rule keeps does. The row is the final tax-included price counted as
 * every document counts it, the quantity it starts at and the dates its list runs between, and nothing else: not the
 * list's name, not what it is for. A list tied to a customer or a group never reaches this screen, because the person
 * looking at it is nobody in particular.
 */
final readonly class OpenPromotions
{
    public function __construct(private PriceListRepository $lists, private ResolveUnitPrice $resolve, private TaxedPrices $prices)
    {
    }

    /**
     * @param list<Uuid> $productIds
     *
     * @return list<array{productId: string, price: string, minQuantity: string, startsOn: string|null, endsOn: string|null}>
     */
    public function among(Company $company, array $productIds, \DateTimeImmutable $on): array
    {
        $wanted = array_flip(\array_map(static fn (Uuid $id): string => $id->toRfc4122(), $productIds));
        $products = $quantities = $dates = [];
        // No customer and no group asked for, so `applicable` answers exactly the lists made for everyone.
        foreach ($this->lists->applicable($company->getId(), $on, null, null) as $list) {
            $dates[$list->getId()->toRfc4122()] = ['startsOn' => $list->getValidFrom()?->format('Y-m-d'), 'endsOn' => $list->getValidTo()?->format('Y-m-d')];
            foreach ($list->getItems() as $item) {
                $id = $item->getProduct()->getId()->toRfc4122();
                if (isset($wanted[$id])) {
                    $products[$id] = $item->getProduct();
                    $quantities[$id][$item->getMinQuantity()] = $item->getMinQuantity();
                }
            }
        }
        ksort($products);
        $rows = [];
        foreach ($products as $id => $product) {
            $shelf = self::decimal($product->getDetails()->unitPriceNet);
            $before = $shelf;
            usort($quantities[$id], static fn (string $a, string $b): int => self::decimal($a)->compare(self::decimal($b)));
            foreach ($quantities[$id] as $quantity) {
                $starts = $this->resolve->of($product, null, $quantity, $on);
                $price = self::decimal($starts->unitPriceNet);
                // The price a smaller quantity already has is no other offer.
                if (null !== $starts->priceListId && -1 === $price->compare($shelf) && 0 !== $price->compare($before)) {
                    $rows[] = ['productId' => $id, 'price' => $this->prices->of($product, 1, $starts->unitPriceNet), 'minQuantity' => $quantity, ...$dates[$starts->priceListId->toRfc4122()]];
                }
                $before = $price;
            }
        }

        return $rows;
    }

    private static function decimal(string $value): Number
    {
        return is_numeric($value) ? new Number($value) : throw new \LogicException(\sprintf('A decimal read as "%s".', $value));
    }
}
