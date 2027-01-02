<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Http;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Module\Invoices\Application\NothingToPreview;
use App\Module\Invoices\Application\Print\PrintInvoice;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Settings\Application\DocumentFormats;
use App\Settings\Application\ReadSetting;
use App\Settings\Infrastructure\ApiPlatform\Security\SettingAccess;
use App\Shared\Application\PdfRenderingFailed;
use App\Shared\Domain\ValueObject\DocumentDesign;
use App\Shared\Domain\ValueObject\DocumentLayout;
use App\Shared\Domain\ValueObject\DocumentWatermark;
use App\Shared\Domain\ValueObject\WatermarkIntensity;
use App\Shared\Domain\ValueObject\WatermarkSpread;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\ApiPlatform\Output\Unavailable;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The company's latest invoice in a design, its first page as a PNG picture (docs/SPEC.md § 7, 2026-10-06 10:19), for
 * the screen where the design is chosen: `layout`, `accent`, `logoWidth` and `logoHeight` (millimetres) and
 * `logoProportions` (keep or free) and the watermark's `watermarkIntensity`, `watermarkCopies`, `watermarkSpread` and `watermarkTurn` in
 * the query try a design before it is saved, and the company's own design stands for
 * what is left out. It is the settings page's, so it asks company.settings, and it
 * shows an invoice, so it asks invoice.read as well. Documented in InvoicesOpenApi.
 */
#[AsController]
final readonly class InvoiceDesignPreviewController
{
    /** What a 404 says when the company has no invoice to show a design on: the screen names it, it is no stranger's 404. */
    public const string NOTHING_TO_PREVIEW = 'nothing_to_preview';

    public function __construct(private PrintInvoice $print, private CompanyGuard $guard, private ReadSetting $settings)
    {
    }

    #[Route('/api/companies/{companyId}/invoice-design-preview', name: 'api_invoice_design_preview', methods: ['GET'], defaults: ['_api_respond' => true])]
    public function __invoke(string $companyId, Request $request): Response
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), SettingAccess::SHARE);
        if (!$this->guard->may($company, InvoicePermission::READ)) {
            throw new AccessDeniedHttpException('Showing a design shows an invoice: invoice.read is needed as well.');
        }
        $saved = DocumentFormats::design($this->settings, $company);
        $layout = $request->query->get('layout');
        $accent = $request->query->get('accent');
        $design = new DocumentDesign(
            null === $layout ? $saved->layout : (DocumentLayout::tryFrom($layout) ?? throw self::notOneOf('layout', \array_map(static fn (DocumentLayout $each): string => $each->value, DocumentLayout::cases()))),
            null === $accent ? $saved->accent : (1 === preg_match('/^#[0-9a-fA-F]{6}$/D', $accent) ? $accent : throw DomainRule::refused('accent', 'A colour written #rrggbb.', 'invalid_value')),
            self::millimetres($request, 'logoWidth', $saved->logoWidthMm, DocumentDesign::LOGO_WIDTH_MM_MIN, DocumentDesign::LOGO_WIDTH_MM_MAX),
            self::millimetres($request, 'logoHeight', $saved->logoHeightMm, DocumentDesign::LOGO_HEIGHT_MM_MIN, DocumentDesign::LOGO_HEIGHT_MM_MAX),
            match ($request->query->get('logoProportions')) {
                null => $saved->logoKeepsProportions,
                'keep' => true,
                'free' => false,
                default => throw self::notOneOf('logoProportions', ['keep', 'free']),
            },
            self::watermark($request, $saved->watermark),
        );

        try {
            $picture = $this->print->designPreview($company, $design);
        } catch (NothingToPreview $none) {
            throw new NotFoundHttpException(self::NOTHING_TO_PREVIEW, $none);
        } catch (PdfRenderingFailed $failure) {
            throw new Unavailable('The preview could not be rendered; try again shortly.', Unavailable::RENDERER, previous: $failure);
        }

        return new Response($picture, Response::HTTP_OK, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store']);
    }

    /** The watermark the query tries, each part the company's own where the query leaves it out. */
    private static function watermark(Request $request, DocumentWatermark $saved): DocumentWatermark
    {
        $intensity = $request->query->get('watermarkIntensity');
        $copies = $request->query->get('watermarkCopies');
        $spread = $request->query->get('watermarkSpread');
        $turn = $request->query->get('watermarkTurn');
        $counts = \array_map(\strval(...), DocumentWatermark::COPIES);
        $turns = \array_map(\strval(...), DocumentWatermark::TURNS);

        return new DocumentWatermark(
            null === $intensity ? $saved->intensity : (WatermarkIntensity::tryFrom($intensity) ?? throw self::notOneOf('watermarkIntensity', \array_map(static fn (WatermarkIntensity $each): string => $each->value, WatermarkIntensity::cases()))),
            null === $copies ? $saved->copies : (\in_array($copies, $counts, true) ? (int) $copies : throw self::notOneOf('watermarkCopies', $counts)),
            null === $spread ? $saved->spread : (WatermarkSpread::tryFrom($spread) ?? throw self::notOneOf('watermarkSpread', \array_map(static fn (WatermarkSpread $each): string => $each->value, WatermarkSpread::cases()))),
            null === $turn ? $saved->turn : (\in_array($turn, $turns, true) ? (int) $turn : throw self::notOneOf('watermarkTurn', $turns)),
        );
    }

    /** A whole number of millimetres within what a page holds, or the company's own when the query leaves it out. */
    private static function millimetres(Request $request, string $name, int $saved, int $min, int $max): int
    {
        $given = $request->query->get($name);
        if (null === $given) {
            return $saved;
        }
        if (1 !== preg_match('/^\d{1,3}$/D', $given) || (int) $given < $min || (int) $given > $max) {
            throw DomainRule::refused($name, \sprintf('A whole number of millimetres from %d to %d.', $min, $max), 'whole_number_between', ['min' => $min, 'max' => $max]);
        }

        return (int) $given;
    }

    /**
     * A part of the design the query names outside what it may be, refused on its parameter with the choices it has.
     *
     * @param list<string> $choices
     */
    private static function notOneOf(string $name, array $choices): ValidationException
    {
        return DomainRule::refused($name, 'One of '.implode(', ', $choices).'.', 'not_one_of', ['choices' => implode(', ', $choices)]);
    }
}
