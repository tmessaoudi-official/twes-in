<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\Invoices\Application\Bulk\BulkAction;
use App\Module\Invoices\Application\Bulk\CheckInvoicesInBulk;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Infrastructure\ApiPlatform\Resource\InvoiceBulkCheckResource;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\Uid\Uuid;

/** @implements ProcessorInterface<InvoiceBulkCheckResource, InvoiceBulkCheckResource> */
final readonly class InvoiceBulkCheckProcessor implements ProcessorInterface
{
    public function __construct(private CheckInvoicesInBulk $check, private CompanyGuard $guard)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): InvoiceBulkCheckResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), InvoicePermission::READ);
        $ids = array_map(static fn (string $id): Uuid => Uuid::fromString($id), $data->ids);

        $day = null === $data->date || '' === $data->date ? null : new \DateTimeImmutable($data->date, new \DateTimeZone('UTC'));

        try {
            $rows = $this->check->check($company, BulkAction::from($data->action), $ids, day: $day);
        } catch (InvalidInvoice $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }
        $answer = new InvoiceBulkCheckResource();
        foreach ($rows as $row) {
            $answer->rows[] = [
                'id' => $row->id->toRfc4122(),
                'number' => $row->invoice?->getNumber(),
                'customerName' => $row->invoice?->getCustomer()->standingFor()->getProfile()->name,
                'outcome' => $row->included() ? 'included' : 'skipped',
                'reason' => $row->skipped,
                'amount' => $row->amount,
            ];
            if ($row->included()) {
                ++$answer->included;
            } else {
                ++$answer->skipped;
            }
        }

        return $answer;
    }
}
