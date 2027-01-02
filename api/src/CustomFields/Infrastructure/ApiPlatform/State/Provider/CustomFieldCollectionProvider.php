<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\CustomFields\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\CustomFields\Application\ManageCustomFields;
use App\CustomFields\Domain\Model\CustomFieldDefinition;
use App\CustomFields\Domain\ValueObject\CustomFieldEntity;
use App\CustomFields\Infrastructure\ApiPlatform\Resource\CustomFieldResource;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** @implements ProviderInterface<CustomFieldResource> */
final readonly class CustomFieldCollectionProvider implements ProviderInterface
{
    public function __construct(private ManageCustomFields $manage, private CompanyGuard $guard)
    {
    }

    /** @return list<CustomFieldResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $filters = $context['filters'] ?? [];
        $named = \is_array($filters) && \is_string($filters['entity'] ?? null) ? $filters['entity'] : CustomFieldEntity::Customer->value;
        $entity = CustomFieldEntity::tryFrom($named);
        // A record's form asks for its fields before it saves one, so whoever may read that kind of record reads them.
        $company = $this->guard->companyForActingUnderAny(CompanyPath::identifier($uriVariables, 'companyId'), [CustomFieldResource::READ_PERMISSION, ...match ($entity) {
            CustomFieldEntity::Customer => ['customer.read'],
            CustomFieldEntity::Product => ['product.read'],
            null => [],
        }]);
        $entity ?? throw new BadRequestHttpException(\sprintf('entity: no kind of record "%s" takes custom fields.', $named));

        return \array_map(static fn (CustomFieldDefinition $field) => CustomFieldResource::of($field), $this->manage->list($company, $entity));
    }
}
