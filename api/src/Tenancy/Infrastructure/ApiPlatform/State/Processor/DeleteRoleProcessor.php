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
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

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
            throw new UnprocessableEntityHttpException(self::refusal(RoleResource::BUILT_IN, $refused), $refused); // plain-refusal: a token the roles page reads, not a field
        } catch (RoleInUse $refused) {
            // Who holds it is data no translation carries: the screen says its own sentence around these parameters,
            // read from the violation's reason, never from the English detail.
            throw DomainRule::refused('role', $refused->getMessage(), RoleResource::IN_USE, ['role' => $refused->role, 'holders' => implode(', ', $refused->holders), 'more' => $refused->more ? 1 : 0], $refused);
        }

        return null;
    }

    /** A stable token first, then the sentence: the screen reads the token, a person reads the rest. */
    private static function refusal(string $code, \Throwable $refused): string
    {
        return \sprintf('%s: %s', $code, $refused->getMessage());
    }
}
