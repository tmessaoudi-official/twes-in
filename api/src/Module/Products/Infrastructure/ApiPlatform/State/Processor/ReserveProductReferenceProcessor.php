<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\Products\Application\ProductReferences;
use App\Module\Products\Domain\Exception\InvalidProduct;
use App\Module\Products\Infrastructure\ApiPlatform\Resource\ProductReferenceReservationResource;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\Uid\Uuid;

/**
 * @implements ProcessorInterface<ProductReferenceReservationResource, ProductReferenceReservationResource>
 */
final readonly class ReserveProductReferenceProcessor implements ProcessorInterface
{
    public function __construct(private ProductReferences $references, private CompanyGuard $guard)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ProductReferenceReservationResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), ProductPermission::WRITE);

        try {
            [$reference, $number] = $this->references->reserve($company, null === $data->categoryId ? null : Uuid::fromString($data->categoryId), $data->number);
        } catch (InvalidProduct $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }
        $reservation = new ProductReferenceReservationResource();
        $reservation->reference = $reference;
        $reservation->number = $number;

        return $reservation;
    }
}
