<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Fiscal\Application\CurrencyScales;
use App\Module\Expenses\Application\ExpenseNotFound;
use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Expenses\Domain\Exception\ExpenseTransitionRefused;
use App\Module\Expenses\Domain\Exception\InvalidExpense;
use App\Module\Expenses\Domain\ValueObject\TejOperationCode;
use App\Module\Expenses\Infrastructure\ApiPlatform\Resource\ExpenseResource;
use App\Module\Expenses\Infrastructure\ApiPlatform\Security\ExpensePermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Gives a paid expense the TEJ operation its withholding is declared under, with expense.write: a payment recorded
 * before anyone said would otherwise never reach the monthly declaration. Neither would one naming no vendor, so it is
 * given its vendor here too.
 *
 * @implements ProcessorInterface<ExpenseResource, ExpenseResource>
 */
final readonly class ClassifyExpenseWithholdingProcessor implements ProcessorInterface
{
    public function __construct(private ManageExpenses $manage, private CurrencyScales $scales, private CompanyGuard $guard)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ExpenseResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), ExpensePermission::WRITE);

        try {
            $expense = $this->manage->classifyWithholding(
                $company,
                CompanyPath::identifier($uriVariables, 'expenseId'),
                null === $data->withholdingOperationCode ? null : TejOperationCode::from($data->withholdingOperationCode),
                $this->guard->account()->getId(),
                null === $data->vendorId ? null : Uuid::fromString($data->vendorId),
            );
        } catch (ExpenseNotFound $absent) {
            throw new NotFoundHttpException($absent->getMessage(), $absent);
        } catch (ExpenseTransitionRefused $conflict) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $conflict->getMessage(), $conflict->reason, $conflict->params, $conflict);
        } catch (InvalidExpense $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }

        return ExpenseResource::of($expense, $this->scales->of($company->getCurrency()), $this->manage->attachmentCount($expense), $this->manage->lateBefore($company), vendorAsRecorded: $this->manage->namesVendorAsRecorded($company));
    }
}
