<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\InvalidSettingValue;
use App\Settings\Application\SettingLevelRefused;
use App\Settings\Application\UnknownSetting;
use App\Settings\Infrastructure\ApiPlatform\Output\SettingRefusals;
use App\Settings\Infrastructure\ApiPlatform\Payload\SettingKey;
use App\Settings\Infrastructure\ApiPlatform\Security\SettingAccess;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Forgets the value stored at one level, named by the `level` query parameter (and `roleId`, `customerId`,
 * `customerGroupId`, `productId`, `productCategoryId` or `establishmentId` at those levels):
 * the setting falls back to the level above.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class ResetSettingProcessor implements ProcessorInterface
{
    public function __construct(private ChangeSettings $change, private SettingAccess $access)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $companyId = CompanyPath::identifier($uriVariables, 'companyId');
        $this->access->companyOfMember($companyId);
        $request = $context['request'] ?? null;
        $query = $request instanceof Request ? $request->query : null;
        $rawLevel = $query?->getString('level') ?? '';
        $level = SettingAccess::levelOf($rawLevel);
        $company = $this->access->companyToWrite($companyId, $level);
        $settingContext = $this->access->contextToWrite($company, $level, $query?->getString('roleId'), $query?->getString('customerId'), $query?->getString('customerGroupId'), $query?->getString('productId'), $query?->getString('productCategoryId'), $query?->getString('establishmentId'));

        $key = SettingKey::of($uriVariables);
        try {
            $this->change->reset($settingContext, $key, $level, $this->access->callerId());
        } catch (UnknownSetting $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        } catch (SettingLevelRefused $refused) {
            // Said on the setting, as a change at that level is, so the page marks the field it refused.
            throw SettingRefusals::ofLevel($key, $refused);
        } catch (InvalidSettingValue $refused) {
            // Going back to the default is a change its setting's rule may refuse, said as a change's refusal is.
            throw SettingRefusals::of($refused);
        }

        return null;
    }
}
