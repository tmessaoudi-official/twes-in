<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Infrastructure\ApiPlatform\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use App\Erasure\Application\ErasureActNotUndone;
use App\Erasure\Application\ErasureCatalogue;
use App\Erasure\Domain\Exception\ErasureNoLongerPending;
use App\Erasure\Domain\ValueObject\ErasureState;
use App\Shared\Infrastructure\ApiPlatform\OpenApi\Described;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/** Documents « Effacer des données », a plain controller API Platform does not describe (DataErasureController). */
#[AsDecorator('api_platform.openapi.factory')]
final readonly class ErasureOpenApi implements OpenApiFactoryInterface
{
    public function __construct(private OpenApiFactoryInterface $decorated)
    {
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $schemas = $openApi->getComponents()->getSchemas() ?? new \ArrayObject();
        $part = ['type' => 'string', 'enum' => ErasureCatalogue::PARTS];
        $counts = ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'description' => 'How many, by the word the page counts them under, zero included; `archived` are records switched off instead of erased, something that stays naming them.'];

        $schemas['DataErasure'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['id', 'parts', 'counts', 'erasedAt', 'effectiveAt', 'state', 'kinds'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'parts' => ['type' => 'array', 'items' => $part],
                'counts' => ['type' => 'object', 'additionalProperties' => $counts, 'description' => 'What went, part by part.'],
                'erasedAt' => ['type' => 'string', 'format' => 'date-time'],
                'effectiveAt' => ['type' => 'string', 'format' => 'date-time', 'description' => 'When it is final, and no longer undone.'],
                'state' => ['type' => 'string', 'enum' => array_column(ErasureState::cases(), 'value')],
                'kinds' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What open screens read again once it went or came back.'],
            ],
        ]);
        $schemas['DataErasurePreview'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['parts', 'pending'],
            'properties' => [
                'parts' => ['type' => 'array', 'description' => 'What would go now, in the page\'s order: each part as it would alone, or the parts asked as they would together.', 'items' => ['type' => 'object', 'required' => ['part', 'counts'], 'properties' => ['part' => $part, 'counts' => $counts]]],
                'pending' => ['description' => 'The erasure that may still be undone, which another waits for; null when none is.', 'oneOf' => [Described::ref('DataErasure'), ['type' => 'null']]],
            ],
        ]);

        $paths = $openApi->getPaths();
        $company = Described::company();
        $stranger = new Response('No such company, or no company.settings');
        $refusedToThem = Described::refused('Only the company\'s owner erases, and proves who is at the screen in the last few minutes', ['owner_only', 'step_up_required']);
        $unknownParts = Described::violation('A violation on parts: none chosen (no_part), or one the page does not offer (unknown_part, params part)');
        $ownerOnly = Described::refused('Only the company\'s owner', ['owner_only']);
        $paths->addPath('/api/companies/{companyId}/data-erasure', new PathItem(get: new Operation(
            operationId: 'dataErasurePreview',
            tags: ['Erasure'],
            responses: [
                '200' => Described::json('Counted now', Described::ref('DataErasurePreview')),
                '401' => Described::notSignedIn(),
                '403' => $refusedToThem,
                '404' => $stranger,
                '422' => $unknownParts,
            ],
            summary: 'What each part of « Effacer des données » would take',
            parameters: [$company, new Parameter('parts[]', 'query', 'The parts counted together, as erasing them at once would take them; every part alone when none is named.', false, style: 'form', explode: true, schema: ['type' => 'array', 'items' => $part])],
        )));
        $paths->addPath('/api/companies/{companyId}/data-erasures', new PathItem(post: new Operation(
            operationId: 'eraseData',
            tags: ['Erasure'],
            responses: [
                '201' => Described::json('Erased, undone until effectiveAt', Described::ref('DataErasure')),
                '400' => new Response('The body is not a JSON object'),
                '401' => Described::notSignedIn(),
                '403' => $refusedToThem,
                '404' => $stranger,
                '409' => Described::refused('Another erasure may still be undone', ['erasure_pending'], ['id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'That erasure.']]),
                '422' => $unknownParts,
            ],
            summary: 'Erase the parts chosen',
            parameters: [$company],
            requestBody: Described::body('The parts', ['type' => 'object', 'required' => ['parts'], 'properties' => ['parts' => ['type' => 'array', 'minItems' => 1, 'items' => $part]]]),
        )));
        $paths->addPath('/api/companies/{companyId}/data-erasures/pending', new PathItem(get: new Operation(
            operationId: 'pendingDataErasure',
            tags: ['Erasure'],
            responses: [
                '200' => Described::json('The erasure that may still be undone', Described::ref('DataErasure')),
                '204' => new Response('None'),
                '401' => Described::notSignedIn(),
                '403' => $ownerOnly,
                '404' => $stranger,
            ],
            summary: 'The erasure the banner offers to undo',
            parameters: [$company],
        )));
        $paths->addPath('/api/companies/{companyId}/data-erasures/{erasureId}/undo', new PathItem(post: new Operation(
            operationId: 'undoDataErasure',
            tags: ['Erasure'],
            responses: [
                '200' => Described::json('Everything it took is back', Described::ref('DataErasure')),
                '401' => Described::notSignedIn(),
                '403' => $ownerOnly,
                '404' => new Response('No such company, no company.settings, or no such erasure in it'),
                '409' => Described::refused('Why it does not come back: its time is over, it was undone already, something written since stands in its way, or a record it names was deleted since', [ErasureNoLongerPending::FINAL, ErasureNoLongerPending::UNDONE, 'erasure_conflict', 'erasure_names_deleted', ErasureActNotUndone::STOCK_COUNTED_SINCE, ErasureActNotUndone::STOCK_PRODUCT_MERGED, ErasureActNotUndone::STOCK_SERIAL_BACK, ErasureActNotUndone::STOCK_PERIOD_CLOSED], [
                    'table' => ['type' => 'string', 'description' => 'Where the undo stopped: with erasure_conflict and erasure_names_deleted.'],
                    'names' => ['type' => ['string', 'null'], 'description' => 'Where the record deleted since was, null when it could not be told: with erasure_names_deleted.'],
                    'reference' => ['type' => 'string', 'description' => 'The product whose stock does not come back: with every erasure_stock_ but the closed period.'],
                    'place' => ['type' => 'string', 'description' => 'The code of the place it was at: with reference.'],
                    'serial' => ['type' => 'string', 'description' => 'The piece in stock again: with erasure_stock_serial_back.'],
                    'day' => ['type' => 'string', 'format' => 'date', 'description' => 'The day the stock was reset: with erasure_stock_period_closed.'],
                ]),
            ],
            summary: 'Put back everything an erasure took, or nothing',
            parameters: [$company, Described::identifier('erasureId', 'The erasure')],
        )));

        return $openApi->withComponents($openApi->getComponents()->withSchemas($schemas));
    }
}
