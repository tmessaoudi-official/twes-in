<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Legal\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Legal\Application\LegalLanguages;
use App\Legal\Application\ManageLegalTexts;
use App\Legal\Infrastructure\ApiPlatform\Payload\LegalTextPath;
use App\Legal\Infrastructure\ApiPlatform\Resource\LegalDraftResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProviderInterface<LegalDraftResource> */
final readonly class LegalDraftProvider implements ProviderInterface
{
    public function __construct(private ManageLegalTexts $manage, private LegalLanguages $languages)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): LegalDraftResource
    {
        $path = LegalTextPath::of($uriVariables, $this->languages);
        $draft = $this->manage->draftOf($path->page, $path->language)
            ?? throw new NotFoundHttpException(\sprintf('No draft of %s is shipped in %s.', $path->page->value, $path->language->value));

        return LegalDraftResource::of($draft);
    }
}
