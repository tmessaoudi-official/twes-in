<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Fiscal\Application\CurrencyScales;
use App\Module\Products\Application\Check\ProductCheckScopes;
use App\Module\Products\Application\NothingToReview;
use App\Module\Products\Application\Photo\ProductPhotos;
use App\Module\Products\Application\ProductMergedAway;
use App\Module\Products\Application\ProductNotFound;
use App\Module\Products\Application\ProductPriceSettings;
use App\Module\Products\Application\ReviewProductPrice;
use App\Module\Products\Domain\ValueObject\PriceReviewDecision;
use App\Module\Products\Infrastructure\ApiPlatform\Output\ProductGrossPrice;
use App\Module\Products\Infrastructure\ApiPlatform\Resource\ProductPriceReviewResource;
use App\Module\Products\Infrastructure\ApiPlatform\Resource\ProductResource;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Settings\Application\ReadSetting;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\ApiPlatform\Output\RecordChangedProblem;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProcessorInterface<ProductPriceReviewResource, ProductResource> */
final readonly class SettlePriceReviewProcessor implements ProcessorInterface
{
    public function __construct(
        private ReviewProductPrice $review,
        private CompanyGuard $guard,
        private ProductPhotos $photos,
        private CurrencyScales $scales, private ReadSetting $settings,
        private ProductCheckScopes $checkScopes,
        private ProductGrossPrice $gross,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ProductResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), ProductPermission::WRITE);
        // A margin is read off the cost: whoever may not read costs is told there is no such thing to settle.
        if (!$this->guard->may($company, ProductPermission::COST_READ)) {
            throw new NotFoundHttpException('No such product.');
        }
        if (null === $data->version) {
            throw new \LogicException('The version is required by validation.');
        }

        try {
            $product = $this->review->handle($company, CompanyPath::identifier($uriVariables, 'productId'), PriceReviewDecision::from($data->decision), $data->version, $this->guard->account()->getId());
        } catch (ProductMergedAway $merged) {
            throw new RecordChangedProblem($merged);
        } catch (ProductNotFound $absent) {
            throw new NotFoundHttpException('No such product.', $absent);
        } catch (NothingToReview $settled) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $settled->getMessage(), $settled->reason, previous: $settled);
        }

        return ProductResource::of($product, $this->checkScopes->of($company, true), $this->scales->of($company->getCurrency()), ProductPriceSettings::marginKept($this->settings, $company), $this->photos->mainPhotoIdsOf($company, [$product->getId()])[$product->getId()->toRfc4122()] ?? null, unitPriceGross: $this->gross->of($product));
    }
}
