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
use App\Shared\Infrastructure\ApiPlatform\Payload\DeleteVersion;
use App\Tenancy\Application\Role\ManageRoles;
use App\Tenancy\Application\Role\RoleInUse;
use App\Tenancy\Application\Role\RoleNotEditable;
use App\Tenancy\Application\Role\RoleNotFound;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\CompanyProfileResource;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\RoleResource;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProcessorInterface<RoleResource, null> */
final readonly class DeleteRoleProcessor implements ProcessorInterface
{
    public function __construct(private ManageRoles $roles, private CompanyGuard $guard, private RecentProof $proof)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), CompanyProfileResource::WRITE_PERMISSION);
        $version = DeleteVersion::of($context);
        $roleId = CompanyPath::identifier($uriVariables, 'roleId');

        try {
            // What the role refuses is said first: nobody proves who they are only to be told no.
            $this->roles->assertMayDelete($company, $roleId, $version);
            $this->proof->demand($this->guard->account()->getId());
            $this->roles->delete($company, $roleId, $this->guard->account()->getId(), $version);
        } catch (RoleNotFound $missing) {
            throw new NotFoundHttpException($missing->getMessage(), $missing);
        } catch (RoleNotEditable $refused) {
            throw DomainRule::refused(DomainRule::WHOLE_REQUEST, \sprintf('%s: %s', RoleResource::BUILT_IN, $refused->getMessage()), RoleResource::BUILT_IN, previous: $refused);
        } catch (RoleInUse $refused) {
            // Who holds it is data no translation carries: the screen says its own sentence around these parameters,
            // read from the violation's reason, never from the English detail.
            throw DomainRule::refused('role', $refused->getMessage(), RoleResource::IN_USE, ['role' => $refused->role, 'holders' => implode(', ', $refused->holders), 'more' => $refused->more ? 1 : 0], $refused);
        }

        return null;
    }
}
