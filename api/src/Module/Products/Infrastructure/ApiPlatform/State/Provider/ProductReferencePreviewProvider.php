<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Products\Application\ProductReferences;
use App\Module\Products\Domain\Exception\InvalidProduct;
use App\Module\Products\Infrastructure\ApiPlatform\Resource\ProductReferencePreviewResource;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\ApiPlatform\Payload\Paging;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProviderInterface<ProductReferencePreviewResource> */
final readonly class ProductReferencePreviewProvider implements ProviderInterface
{
    public function __construct(private ProductReferences $references, private CompanyGuard $guard)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ProductReferencePreviewResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), ProductPermission::WRITE);

        try {
            $reference = $this->references->preview($company, Paging::identifier($operation, 'categoryId'));
        } catch (InvalidProduct $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }
        $preview = new ProductReferencePreviewResource();
        $preview->reference = $reference;
        $preview->reservedOnOpen = $this->references->reservedOnOpen($company);

        return $preview;
    }
}
