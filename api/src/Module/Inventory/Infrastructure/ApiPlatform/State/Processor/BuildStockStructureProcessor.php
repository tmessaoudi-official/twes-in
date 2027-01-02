<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockMap\StockStructureResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use App\Venue\Application\ArrangeVenue;
use App\Venue\Application\VenueAreaNotFound;
use App\Venue\Application\VenueStructureNotFound;
use App\Venue\Domain\Exception\InvalidVenue;
use App\Venue\Domain\ValueObject\PlanRect;
use App\Venue\Domain\ValueObject\StructureKind;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Drawing a piece of the building and correcting one, which are the same form — the kind included, because what a
 * piece IS is as revisable as where it stands.
 *
 * @implements ProcessorInterface<StockStructureResource, StockStructureResource>
 */
final readonly class BuildStockStructureProcessor implements ProcessorInterface
{
    public function __construct(private ArrangeVenue $venue, private CompanyGuard $guard)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): StockStructureResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::WRITE);
        $actor = $this->guard->account()->getId();

        try {
            $rect = new PlanRect($data->x, $data->y, $data->width, $data->depth, $data->rotation, $data->height);
            // Validated by the resource's own Choice constraint before it reaches here, so anything else would be
            // a surface that stopped checking rather than something a request could have sent.
            $kind = StructureKind::tryFrom($data->kind)
                ?? throw new InvalidVenue('kind', 'A piece of structure is a wall, a door, a post or a dock.', 'not_one_of', ['choices' => implode(', ', \array_map(static fn (StructureKind $each): string => $each->value, StructureKind::cases()))]);
            $built = $operation instanceof Post
                ? $this->venue->build($company, CompanyPath::identifier($uriVariables, 'floorId'), $kind, $data->name, $rect, $actor)
                : $this->venue->reshapeStructure($company, CompanyPath::identifier($uriVariables, 'structureId'), $kind, $data->name, $rect, $actor, $data->version);
        } catch (VenueAreaNotFound|VenueStructureNotFound $absent) {
            throw new NotFoundHttpException($absent->getMessage(), $absent);
        } catch (InvalidVenue $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }

        return StockStructureResource::of($built);
    }
}
