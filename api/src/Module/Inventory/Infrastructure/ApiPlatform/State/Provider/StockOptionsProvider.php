<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Inventory\Application\StockSettings\StockScanSettings;
use App\Module\Inventory\Infrastructure\ApiPlatform\Output\StockEstablishmentOption;
use App\Module\Inventory\Infrastructure\ApiPlatform\Output\StockPlanShapeOption;
use App\Module\Inventory\Infrastructure\ApiPlatform\Output\StockStructureShapeOption;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockOptionsResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProviderInterface<StockOptionsResource> */
final readonly class StockOptionsProvider implements ProviderInterface
{
    public function __construct(
        private CompanyGuard $guard,
        private EstablishmentRepository $establishments,
        private ReadSetting $settings,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): StockOptionsResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::READ);

        $options = new StockOptionsResource();
        $options->establishments = \array_map(static fn (Establishment $establishment) => new StockEstablishmentOption(
            $establishment->getId()->toRfc4122(),
            $establishment->getCode(),
            $establishment->getName(),
            $establishment->isActive(),
        ), $this->establishments->ofCompany($company->getId()));

        // The palette's sizes, resolved for this company. The order is the palette's own, which is why it is
        // written here rather than read off the catalogue: `Rayonnage` first, because it is the shape posed most.
        $context = new SettingContext($company);
        $options->planShapes = \array_map(fn (string $shape) => new StockPlanShapeOption(
            $shape,
            $this->metres($context, "venue.shape.$shape.width"),
            $this->metres($context, "venue.shape.$shape.depth"),
        ), ['rack', 'zone', 'aisle', 'dock']);

        // The structure layer's four tools, in the board's own order. A door and a dock are cut into a wall, so
        // both are exactly as thick as it is, and a post runs floor to ceiling: three measurements taken from the
        // wall rather than declared again, because a second key for a thickness could only ever disagree.
        $thickness = $this->metres($context, 'venue.structure.wall.thickness');
        $ceiling = $this->metres($context, 'venue.structure.wall.height');
        $post = $this->metres($context, 'venue.structure.post.side');
        $options->structureShapes = [
            new StockStructureShapeOption('wall', $this->metres($context, 'venue.structure.wall.length'), $thickness, $ceiling),
            new StockStructureShapeOption('door', $this->metres($context, 'venue.structure.door.width'), $thickness, $this->metres($context, 'venue.structure.door.height')),
            new StockStructureShapeOption('post', $post, $post, $ceiling),
            new StockStructureShapeOption('dock', $this->metres($context, 'venue.structure.dock.width'), $thickness, $this->metres($context, 'venue.structure.dock.height')),
        ];

        $options->sharedLocationCode = StockScanSettings::LABEL === $this->settings->value($context, StockScanSettings::KEY)
            ? StockScanSettings::LABEL
            : StockScanSettings::IN_HAND;

        return $options;
    }

    /**
     * One side of a palette shape. A `SettingType::Decimal` is carried as a decimal STRING, so anything else means
     * the declaration and this reader disagree — a programming error, not something a company could have typed.
     */
    private function metres(SettingContext $context, string $key): string
    {
        $metres = $this->settings->value($context, $key);

        return \is_string($metres) ? $metres : throw new \LogicException("$key is not a measurement");
    }
}
