<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Fiscal\Application\CurrencyScales;
use App\Module\Products\Application\Check\ProductCheckScopes;
use App\Module\Products\Application\ManageProducts;
use App\Module\Products\Application\Photo\ProductPhotos;
use App\Module\Products\Application\ProductNotFound;
use App\Module\Products\Application\ProductPriceSettings;
use App\Module\Products\Infrastructure\ApiPlatform\Output\ProductGrossPrice;
use App\Module\Products\Infrastructure\ApiPlatform\Resource\ProductResource;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Settings\Application\ReadSetting;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProviderInterface<ProductResource> */
final readonly class ProductItemProvider implements ProviderInterface
{
    public function __construct(private ManageProducts $manage, private CompanyGuard $guard, private ProductPhotos $photos, private CurrencyScales $scales, private ReadSetting $settings, private ProductCheckScopes $checkScopes, private ProductGrossPrice $gross)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ProductResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), ProductPermission::READ);

        try {
            $product = $this->manage->get($company, CompanyPath::identifier($uriVariables, 'productId'));

            return ProductResource::of($product, $this->checkScopes->of($company, $this->guard->may($company, ProductPermission::COST_READ)), $this->scales->of($company->getCurrency()), ProductPriceSettings::marginKept($this->settings, $company), $this->photos->mainPhotoIdsOf($company, [$product->getId()])[$product->getId()->toRfc4122()] ?? null, unitPriceGross: $this->gross->of($product));
        } catch (ProductNotFound $absent) {
            throw new NotFoundHttpException('No such product.', $absent);
        }
    }
}
