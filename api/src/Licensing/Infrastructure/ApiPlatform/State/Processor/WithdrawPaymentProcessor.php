<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Licensing\Application\ManagePayments;
use App\Licensing\Domain\Exception\InvalidPayment;
use App\Licensing\Domain\Exception\PaymentNotFound;
use App\Licensing\Infrastructure\ApiPlatform\Resource\CompanySubscriptionResource;
use App\Licensing\Infrastructure\ApiPlatform\Resource\PaymentDeclarationResource;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The company takes back a payment it declared wrong, while it waits. Whoever may declare one may withdraw it, a locked
 * company's owner included: the right payment cannot be declared before.
 *
 * @implements ProcessorInterface<null, PaymentDeclarationResource>
 */
final readonly class WithdrawPaymentProcessor implements ProcessorInterface
{
    public function __construct(private CompanyGuard $guard, private ManagePayments $payments)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): PaymentDeclarationResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), CompanySubscriptionResource::PAY_PERMISSION);

        try {
            $declaration = $this->payments->withdraw($company, CompanyPath::identifier($uriVariables, 'declarationId'), $this->guard->account()->getId());
        } catch (PaymentNotFound $missing) {
            throw new NotFoundHttpException('No such payment declaration.', $missing);
        } catch (InvalidPayment $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason, $refused->params, $refused);
        }

        return PaymentDeclarationResource::of($declaration);
    }
}
