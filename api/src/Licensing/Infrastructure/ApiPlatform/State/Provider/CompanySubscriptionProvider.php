<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Licensing\Application\CompanyStandings;
use App\Licensing\Domain\Repository\PaymentDeclarationRepository;
use App\Licensing\Domain\Repository\SubscriptionRepository;
use App\Licensing\Infrastructure\ApiPlatform\Resource\CompanySubscriptionResource;
use App\Licensing\Infrastructure\Http\SubscriptionHistoryBounds;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProviderInterface<CompanySubscriptionResource> */
final readonly class CompanySubscriptionProvider implements ProviderInterface
{
    /** @param int $historyShown how many past payment declarations the page shows (app.subscription.history_shown) */
    public function __construct(
        private CompanyGuard $guard,
        private SubscriptionRepository $subscriptions,
        private PaymentDeclarationRepository $declarations,
        private CompanyStandings $standings,
        #[Autowire(param: SubscriptionHistoryBounds::SHOWN)]
        private int $historyShown,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): CompanySubscriptionResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), CompanySubscriptionResource::READ_PERMISSION);
        $subscription = $this->subscriptions->ofCompany($company->getId())
            ?? throw new NotFoundHttpException('Licensing does not manage this company.');

        return CompanySubscriptionResource::of(
            $subscription,
            $this->standings->standingOf($subscription),
            $this->declarations->openOfCompany($company->getId()),
            $this->declarations->ofCompany($company->getId(), $this->historyShown),
            $this->guard->may($company, CompanySubscriptionResource::PAY_PERMISSION),
        );
    }
}
