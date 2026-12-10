<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\Quotes\Application\ManageQuotes;
use App\Module\Quotes\Application\QuoteNotFound;
use App\Module\Quotes\Domain\Exception\InvalidQuote;
use App\Module\Quotes\Infrastructure\ApiPlatform\Output\QuoteView;
use App\Module\Quotes\Infrastructure\ApiPlatform\Resource\QuoteResource;
use App\Module\Quotes\Infrastructure\ApiPlatform\Security\QuotePermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Copies a quote into a new draft; what a save would refuse of it is refused the same way, the line named.
 *
 * @implements ProcessorInterface<mixed, QuoteResource>
 */
final readonly class DuplicateQuoteProcessor implements ProcessorInterface
{
    public function __construct(private ManageQuotes $manage, private QuoteView $view, private CompanyGuard $guard)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): QuoteResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), QuotePermission::WRITE);

        try {
            $copy = $this->manage->duplicate($company, CompanyPath::identifier($uriVariables, 'quoteId'), $this->guard->account()->getId());
        } catch (QuoteNotFound $absent) {
            throw new NotFoundHttpException('No such quote.', $absent);
        } catch (InvalidQuote $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }

        return $this->view->of($copy);
    }
}
