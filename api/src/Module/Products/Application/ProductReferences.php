<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application;

use App\Module\Products\Domain\Exception\InvalidProduct;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Module\Products\Domain\Repository\ProductCategoryRepository;
use App\Module\Products\Domain\Repository\ProductReferenceSequenceRepository;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\ReferenceFormat;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The reference a product left without one is given (docs/SPEC.md § 7, 2026-09-17 (3)): the format its category or
 * company sets, with the company's next number that no product already holds. The form shows it before saving
 * without taking it; the save takes the next free one, so another save in between only moves it on.
 */
final readonly class ProductReferences
{
    public function __construct(
        private ProductReferenceSequenceRepository $sequences,
        private ProductRepository $products,
        private ProductCategoryRepository $categories,
        private ReadSetting $settings,
        private Transactions $transactions,
    ) {
    }

    /**
     * What a product saved now in that category would be given, nothing taken.
     *
     * @throws InvalidProduct when the category is not the company's
     */
    public function preview(Company $company, ?Uuid $categoryId): string
    {
        $category = null === $categoryId ? null : ($this->categories->ofIdInCompany($categoryId, $company->getId())
            ?? throw new InvalidProduct('categoryId', 'The category is not one of the company\'s.', 'unknown_choice'));
        $format = $this->format($company, $category);
        $number = $this->sequences->of($company->getId())?->nextNumber() ?? 1;
        do {
            $reference = $format->render($number++);
        } while ($this->held($company, $reference));

        return $reference;
    }

    /**
     * The next free reference, taken: inside the transaction that stores its product, which holds the company's
     * counter until it ends, so two saves never take one reference.
     *
     * @throws InvalidProduct when the company's format no longer gives a reference
     */
    public function take(Company $company, ?ProductCategory $category): string
    {
        if (!$this->transactions->active()) {
            throw new \LogicException('A reference is taken inside the transaction that stores its product.');
        }
        $format = $this->format($company, $category);
        $sequence = $this->sequences->lockedFor($company);
        // A number a product already holds as typed or imported is passed over for good, not tried again next time.
        do {
            $reference = $format->render($sequence->take());
        } while ($this->held($company, $reference));
        $this->sequences->save($sequence);

        return $reference;
    }

    /**
     * A reference taken when the form opens, where the company asks it (article.reference_reserved_on_open): the number
     * a form already reserved, written in that category's format, while it was taken and no product holds what it writes;
     * otherwise the next free number, taken now. A number never taken is never handed out.
     *
     * @return array{string, int} the reference and its number
     *
     * @throws InvalidProduct when the category is not the company's or the format no longer gives a reference
     */
    public function reserve(Company $company, ?Uuid $categoryId, ?int $reserved): array
    {
        $category = null === $categoryId ? null : ($this->categories->ofIdInCompany($categoryId, $company->getId())
            ?? throw new InvalidProduct('categoryId', 'The category is not one of the company\'s.', 'unknown_choice'));
        $format = $this->format($company, $category);

        return $this->transactions->run(function () use ($company, $format, $reserved): array {
            $sequence = $this->sequences->lockedFor($company);
            if (null !== $reserved && $reserved < $sequence->nextNumber() && !$this->held($company, $format->render($reserved))) {
                return [$format->render($reserved), $reserved];
            }
            do {
                $number = $sequence->take();
                $reference = $format->render($number);
            } while ($this->held($company, $reference));
            $this->sequences->save($sequence);

            return [$reference, $number];
        });
    }

    /** Whether the company takes a new product's reference when its form opens rather than when it is saved. */
    public function reservedOnOpen(Company $company): bool
    {
        return true === $this->settings->value(new SettingContext($company), ProductReferenceSettings::RESERVED_ON_OPEN);
    }

    /** @throws InvalidProduct */
    private function format(Company $company, ?ProductCategory $category): ReferenceFormat
    {
        $value = $this->settings->value(new SettingContext($company, productCategoryId: $category?->getId()), ProductReferenceSettings::FORMAT);

        return new ReferenceFormat(\is_string($value) ? $value : ProductReferenceSettings::DEFAULT_FORMAT);
    }

    private function held(Company $company, string $reference): bool
    {
        return null !== $this->products->ofReferenceInCompany($reference, $company->getId());
    }
}
