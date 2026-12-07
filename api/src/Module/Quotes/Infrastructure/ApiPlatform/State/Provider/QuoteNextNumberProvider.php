<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Quotes\Application\NextQuoteNumber;
use App\Module\Quotes\Application\QuoteNotFound;
use App\Module\Quotes\Domain\Exception\QuoteNotDraft;
use App\Module\Quotes\Infrastructure\ApiPlatform\Resource\QuoteNextNumberResource;
use App\Module\Quotes\Infrastructure\ApiPlatform\Security\QuotePermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Application\Numbering\NoNumberingSeries;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProviderInterface<QuoteNextNumberResource> */
final readonly class QuoteNextNumberProvider implements ProviderInterface
{
    public function __construct(private NextQuoteNumber $next, private CompanyGuard $guard)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): QuoteNextNumberResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), QuotePermission::READ);

        try {
            $number = $this->next->of($company, CompanyPath::identifier($uriVariables, 'quoteId'));
        } catch (QuoteNotFound $absent) {
            throw new NotFoundHttpException('No such quote.', $absent);
        } catch (QuoteNotDraft $conflict) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $conflict->getMessage(), $conflict->reason, $conflict->params, $conflict);
        } catch (NoNumberingSeries|InvalidNumbering $conflict) {
            throw new ConflictHttpException($conflict->getMessage(), $conflict);
        }
        $resource = new QuoteNextNumberResource();
        $resource->number = $number;

        return $resource;
    }
}
