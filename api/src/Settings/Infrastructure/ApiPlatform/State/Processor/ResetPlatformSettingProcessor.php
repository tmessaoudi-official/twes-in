<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\InvalidSettingValue;
use App\Settings\Application\SettingCatalog;
use App\Settings\Application\SettingContext;
use App\Settings\Application\SettingLevelRefused;
use App\Settings\Application\UnknownSetting;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Infrastructure\ApiPlatform\Output\SettingRefusals;
use App\Settings\Infrastructure\ApiPlatform\Payload\SettingKey;
use App\Shared\Infrastructure\ApiPlatform\Payload\DeleteVersion;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Forgets the value an operator set at the platform level, so the declared default is in force again, as a company's
 * level forgets its own (`ResetSettingProcessor`); only a setting declaring the platform level is reached, as a change
 * of one is, and a refusal is said as a change's. It names the version the row was read at, so a value another operator
 * set or forgot since answers 409 rather than going unseen.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class ResetPlatformSettingProcessor implements ProcessorInterface
{
    public function __construct(private ChangeSettings $change, private SettingCatalog $catalog, private Security $security)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $key = SettingKey::of($uriVariables);
        $version = DeleteVersion::of($context);
        if (true !== $this->catalog->definitionOf($key)?->allows(SettingLevel::Platform)) {
            throw new NotFoundHttpException(\sprintf('No platform setting is declared as %s.', $key));
        }
        $account = $this->security->getUser();
        if (!$account instanceof SecurityUser) {
            throw new AccessDeniedException();
        }

        try {
            $this->change->reset(new SettingContext(), $key, SettingLevel::Platform, $account->getId(), $version);
        } catch (UnknownSetting $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        } catch (SettingLevelRefused $refused) {
            throw SettingRefusals::ofLevel($key, $refused);
        } catch (InvalidSettingValue $refused) {
            throw SettingRefusals::of($refused);
        }

        return null;
    }
}
