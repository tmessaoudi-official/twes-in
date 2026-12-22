<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Identity\Infrastructure\StepUp\RecentProof;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Application\Role\ManageRoles;
use App\Tenancy\Application\Role\PermissionNotHeld;
use App\Tenancy\Application\Role\RoleNameRequired;
use App\Tenancy\Application\Role\RoleNameTaken;
use App\Tenancy\Application\Role\UnknownPermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\CompanyProfileResource;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\RoleResource;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** @implements ProcessorInterface<RoleResource, RoleResource> */
final readonly class CreateRoleProcessor implements ProcessorInterface
{
    public function __construct(private ManageRoles $roles, private CompanyGuard $guard, private RecentProof $proof)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RoleResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), CompanyProfileResource::WRITE_PERMISSION);
        $actorMay = fn (string $permission): bool => $this->guard->holds($company, $permission);

        try {
            // What the role refuses is said first: nobody proves who they are only to be told no.
            $this->roles->assertMayCreate($company, $data->name, $data->permissions, $actorMay);
            $this->proof->demand($this->guard->account()->getId());

            return RoleResource::of($this->roles->create($company, $data->name, $data->permissions, $this->guard->account()->getId(), $actorMay));
        } catch (RoleNameRequired $blank) {
            throw DomainRule::refused('name', $blank->getMessage(), 'value_required', [], $blank);
        } catch (RoleNameTaken $taken) {
            throw DomainRule::conflict('name', $taken->getMessage(), 'name_taken', [], $taken);
        } catch (PermissionNotHeld $refused) {
            throw new AccessDeniedHttpException(\sprintf('%s: %s', RoleResource::PERMISSION_NOT_HELD, $refused->getMessage()), $refused);
        } catch (UnknownPermission $refused) {
            throw new UnprocessableEntityHttpException(\sprintf('%s: %s', RoleResource::UNKNOWN_PERMISSION, $refused->getMessage()), $refused); // plain-refusal: a token the roles page reads, not a field
        }
    }
}
