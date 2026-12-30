<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\Inventory\Application\CorrectLotDate;
use App\Module\Inventory\Application\StockLotNotFound;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockLotResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Corrects the date a lot is used by, or takes it off goods that carry none.
 *
 * @implements ProcessorInterface<StockLotResource, StockLotResource>
 */
final readonly class CorrectStockLotDateProcessor implements ProcessorInterface
{
    public function __construct(private CorrectLotDate $dates, private CompanyGuard $guard)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): StockLotResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::WRITE);
        // Null takes the date off: a body that names no date at all has forgotten it, and takes off nothing.
        $request = $context['request'] ?? null;
        if (null === $data->expiresOn && $request instanceof Request && !\array_key_exists('expiresOn', $request->toArray())) {
            throw DomainRule::refused('expiresOn', 'The day the goods are used by is required, null for goods that carry none.', 'value_required');
        }

        try {
            return StockLotResource::of($this->dates->correct($company, CompanyPath::identifier($uriVariables, 'lotId'), null === $data->expiresOn ? null : new \DateTimeImmutable($data->expiresOn), $this->guard->account()->getId()));
        } catch (StockLotNotFound $absent) {
            throw new NotFoundHttpException($absent->getMessage(), $absent);
        }
    }
}
