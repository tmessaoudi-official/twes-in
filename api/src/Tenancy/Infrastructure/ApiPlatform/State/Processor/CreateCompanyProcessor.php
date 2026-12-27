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
use App\Shared\Domain\Service\TypedText;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Application\Company\CompanyNameTaken;
use App\Tenancy\Application\Company\CreateCompany;
use App\Tenancy\Application\Company\NewCompany;
use App\Tenancy\Application\Company\NoFiscalPreset;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\CompanyResource;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/**
 * A company created from the platform page. A platform write like those under /api/platform, so it asks the operator
 * for a recent proof of who is at the screen (docs/SPEC.md § 7, the step-up list), after the permission and the body.
 *
 * @implements ProcessorInterface<CompanyResource, CompanyResource>
 */
final readonly class CreateCompanyProcessor implements ProcessorInterface
{
    public function __construct(private CreateCompany $createCompany, private CompanyGuard $guard, private RecentProof $proof)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CompanyResource
    {
        $request = new NewCompany(TypedText::trimmed($data->name), $data->countryCode, $data->currency, $data->locale, $data->timezone);

        try {
            // What the company refuses is said first: nobody proves who they are only to be told no.
            $this->createCompany->assertMayCreate($request);
            $this->proof->demand($this->guard->account()->getId());
            $company = $this->createCompany->handle($request, $this->guard->account()->getId());
        } catch (CompanyNameTaken $taken) {
            throw DomainRule::conflict('name', $taken->getMessage(), 'company_name_taken', [], $taken);
        } catch (NoFiscalPreset $unsupported) {
            throw DomainRule::refused('countryCode', $unsupported->getMessage(), 'unknown_choice', [], $unsupported);
        }

        return CompanyResource::of($company);
    }
}
