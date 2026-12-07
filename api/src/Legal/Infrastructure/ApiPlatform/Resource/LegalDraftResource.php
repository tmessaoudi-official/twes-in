<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Legal\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Legal\Application\LegalDraft;
use App\Legal\Infrastructure\ApiPlatform\State\Provider\LegalDraftProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The draft the release ships of a legal page in a language, as the operator's legal screen offers it to read when it
 * changed under a published version: taken into the editor, it becomes a new version only once published.
 */
#[ApiResource(
    shortName: 'LegalDraft',
    operations: [
        new Get(
            uriTemplate: '/platform/legal-texts/{page}/{language}/draft',
            requirements: PlatformLegalTextResource::REQUIREMENTS,
            name: 'platform_legal_text_draft',
            provider: LegalDraftProvider::class,
            security: 'is_granted("'.PlatformLegalTextResource::PERMISSION.'")',
            normalizationContext: ['groups' => [self::READ]],
        ),
    ],
)]
final class LegalDraftResource
{
    public const string READ = 'legal_draft:read';

    // No identifier: reached only through the uriTemplate above (see PlatformCompanyResource).
    #[ApiProperty(identifier: false, writable: false, required: true)]
    #[Groups([self::READ])]
    public string $page = '';

    #[ApiProperty(writable: false, required: true)]
    #[Groups([self::READ])]
    public string $language = '';

    /** The draft in Markdown, its placeholders as shipped. */
    #[ApiProperty(writable: false, required: true)]
    #[Groups([self::READ])]
    public string $body = '';

    public static function of(LegalDraft $draft): self
    {
        $resource = new self();
        $resource->page = $draft->page->value;
        $resource->language = $draft->language->value;
        $resource->body = $draft->body;

        return $resource;
    }
}
