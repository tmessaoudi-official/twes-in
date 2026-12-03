<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application\Photo;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Whether a photo's original is kept as sent, with what its camera wrote about it (where it was taken among them), or
 * without it: as sent by default, as before the setting existed. It applies to the photos added afterwards; the copies
 * the server cuts never carry any. ProductPhotos reads it when a photo arrives. The key is written out, as the label
 * gate reads it from the source. Declared after the « À vérifier » reasons (-230), closing its section on a row of its
 * own.
 */
#[AsTaggedItem(priority: -231)]
final readonly class ProductPhotoSettings implements DeclaresSettings
{
    public const string STRIP_METADATA = 'article.photo_strip_metadata';
    private const string MODULE = 'products';

    public function settings(): iterable
    {
        yield new SettingDefinition('article.photo_strip_metadata', SettingType::Bool, false, SettingChain::Articles, [SettingLevel::Company], 'settings.article.photo_strip_metadata', self::MODULE);
    }
}
