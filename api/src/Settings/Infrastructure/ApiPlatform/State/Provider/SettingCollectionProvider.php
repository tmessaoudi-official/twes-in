<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\Rules\OfferedSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Infrastructure\ApiPlatform\Resource\SettingResource;
use App\Settings\Infrastructure\ApiPlatform\Security\SettingAccess;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** @implements ProviderInterface<SettingResource> */
final readonly class SettingCollectionProvider implements ProviderInterface
{
    public function __construct(private ResolveSettings $resolve, private SettingAccess $access, private OfferedSettings $offered)
    {
    }

    /** @return list<SettingResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $companyId = CompanyPath::identifier($uriVariables, 'companyId');
        $asked = \is_array($context['filters'] ?? null) ? self::filter($context['filters'], 'chain') : null;
        $company = $this->access->companyToReadChain($companyId, null === $asked ? null : SettingChain::tryFrom($asked));
        $filters = \is_array($context['filters'] ?? null) ? $context['filters'] : [];
        $settingContext = $this->access->contextOf($company, self::filter($filters, 'customerId'), self::filter($filters, 'customerGroupId'), self::filter($filters, 'productId'), self::filter($filters, 'productCategoryId'), self::filter($filters, 'establishmentId'), self::filter($filters, 'roleId'));
        $mayShare = $this->access->mayShare($company);
        $mayWriteParties = $this->access->mayWriteParties($company);
        $mayWriteArticles = $this->access->mayWriteArticles($company);

        $rows = [];
        foreach ($this->chains($context) as $chain) {
            foreach ($this->resolve->handle($chain, $settingContext) as $setting) {
                if (!$this->offered->offers($setting->key, $settingContext)) {
                    continue;
                }
                $rows[] = SettingResource::of($setting, $this->access->writableLevels($setting->definition, $mayShare, $mayWriteParties, $settingContext, $mayWriteArticles));
            }
        }

        return $rows;
    }

    /** @param array<mixed> $filters */
    private static function filter(array $filters, string $name): ?string
    {
        $value = $filters[$name] ?? null;

        return \is_string($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return list<SettingChain>
     */
    private function chains(array $context): array
    {
        $filters = $context['filters'] ?? [];
        $chain = \is_array($filters) ? ($filters['chain'] ?? null) : null;
        if (null === $chain) {
            return SettingChain::ofCompanies();
        }
        // The platform chain is its operators' (/api/platform/settings), so a company asking for it asked for nothing.
        $known = \is_string($chain) ? SettingChain::tryFrom($chain) : null;
        if (null === $known || !\in_array($known, SettingChain::ofCompanies(), true)) {
            throw new BadRequestHttpException(\sprintf('chain: expected one of %s.', implode(', ', \array_map(static fn (SettingChain $one): string => $one->value, SettingChain::ofCompanies()))));
        }

        return [$known];
    }
}
