<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Reports\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Reports\Application\ReportCatalogue;
use App\Module\Reports\Infrastructure\ApiPlatform\Payload\ReportContexts;
use App\Module\Reports\Infrastructure\ApiPlatform\Payload\ReportRequest;
use App\Module\Reports\Infrastructure\ApiPlatform\Resource\ReportDocumentsResource;
use App\Module\Reports\Infrastructure\Http\ReportDocumentsBounds;
use App\Module\Reports\Infrastructure\Http\ReportPeriodBounds;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\ApiPlatform\Payload\Paging;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProviderInterface<ReportDocumentsResource> */
final readonly class ReportDocumentsProvider implements ProviderInterface
{
    /**
     * @param int $shown       how many documents a row lists (app.reports.documents_shown)
     * @param int $longestDays the most days one report reads (app.reports.longest_days)
     */
    public function __construct(
        private ReportContexts $contexts,
        private ReportCatalogue $catalogue,
        #[Autowire(param: ReportDocumentsBounds::SHOWN)]
        private int $shown,
        #[Autowire(param: ReportPeriodBounds::LONGEST)]
        private int $longestDays,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ReportDocumentsResource
    {
        $asked = ReportRequest::of($operation, $context);
        $reading = $this->contexts->of($uriVariables, $asked->establishment);
        $key = $uriVariables['key'] ?? null;
        $report = \is_string($key) ? $this->catalogue->declarationOf($key, $reading) : null;
        if (null === $report) {
            throw new NotFoundHttpException('There is no report by that name.');
        }
        $reading = $asked->withOptions($report, $reading, $this->catalogue->optionNames());
        if (null !== $asked->establishment && !$report->byEstablishment()) {
            throw DomainRule::refused('establishment', \sprintf('The report %s cannot be narrowed to an establishment.', $report->key()), 'not_by_establishment');
        }
        $row = Paging::text($operation, 'row');
        if (null === $row) {
            throw DomainRule::refused('row', 'The key of a row of the report.', 'value_required');
        }

        return ReportDocumentsResource::of($report->documents($reading, $asked->periodFor($report, $reading, $this->longestDays), $row, $this->shown), $this->shown);
    }
}
