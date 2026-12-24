<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Application\ManageContacts;
use App\Module\Customers\Domain\ValueObject\ContactDetails;
use App\Module\PriceLists\Application\ManagePriceLists;
use App\Module\PriceLists\Application\PriceListInput;
use App\Module\Products\Application\ManageProducts;
use App\Module\Products\Application\ProductInput;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Quotes\Application\ManageQuotes;
use App\Module\Quotes\Application\QuoteInput;
use App\Module\Quotes\Domain\ValueObject\QuoteHeader;
use App\Records\Application\Merge\MergeActor;
use App\Records\Application\Merge\MergeRecords;
use App\Records\Application\RecordCatalogue;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 merges the customer `merged` into `kept` and keeps its transaction open `lingerMs`; racer 1, halfway through,
 * writes something under the customer merged away, which it still reads as standing: a contact, a setting, a quote or a
 * price list, as `writing` says. `subject` merges records of another kind instead: product categories, of which the
 * one going is given a setting (`category setting`) or a product (`category product`). What it writes is decided only
 * once the merge has committed, every time.
 */
final class WriteWhileMerging implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $actor = Uuid::fromString(Rows::text($arguments['actor'] ?? null));
        $merged = Uuid::fromString(Rows::text($arguments['merged'] ?? null));
        $linger = \is_int($arguments['lingerMs'] ?? null) ? $arguments['lingerMs'] : 0;
        if (0 === $index) {
            RacerContext::provedAgain($container, $actor);

            return $container->get(Transactions::class)->run(static function () use ($container, $company, $arguments, $merged, $actor, $linger): string {
                $merge = $container->get(MergeRecords::class)->handle(
                    $company,
                    $container->get(RecordCatalogue::class)->subject(Rows::text($arguments['subject'] ?? 'customer')),
                    Rows::text($arguments['kept'] ?? null),
                    [$merged->toRfc4122()],
                    new MergeActor($actor, static fn (string $permission): bool => true),
                )->getId()->toRfc4122();
                usleep(1000 * $linger);

                return $merge;
            });
        }
        usleep(500 * $linger);

        return match (Rows::text($arguments['writing'] ?? null)) {
            'contact' => $container->get(ManageContacts::class)->add($company, $merged, new ContactDetails('Amel', 'Trabelsi', null, null, null), false, $actor)->getId()->toRfc4122(),
            'setting' => $container->get(ChangeSettings::class)->change(new SettingContext($company, customerId: $merged), 'credit.limit', SettingLevel::Customer, '900', $actor)->value,
            'quote' => $container->get(ManageQuotes::class)->create($company, new QuoteInput($merged, null, new QuoteHeader(), []), $actor)->getId()->toRfc4122(),
            'price list' => $container->get(ManagePriceLists::class)->create($company, new PriceListInput('Tarif', null, $merged, null, null, true, []), $actor)->getId()->toRfc4122(),
            'category setting' => $container->get(ChangeSettings::class)->change(new SettingContext($company, productCategoryId: $merged), 'article.stock_tracking', SettingLevel::ProductCategory, true, $actor)->value,
            'category product' => self::aProductIn($container, $company, $merged),
            default => throw new \LogicException('The race writes a contact, a setting, a quote, a price list, or a setting or a product of a category.'),
        };
    }

    private static function aProductIn(TestContainer $container, Company $company, Uuid $category): string
    {
        $unit = $container->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId()) ?? throw new \LogicException('The company counts in no unit.');

        return $container->get(ManageProducts::class)->create($company, new ProductInput('ART-0900', new ProductDetails('Perceuse', null, ProductKind::Goods, '120'), $unit->getId(), $category, [], true), null)->getId()->toRfc4122();
    }
}
