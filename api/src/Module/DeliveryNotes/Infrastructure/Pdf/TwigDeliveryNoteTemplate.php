<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\Pdf;

use App\Fiscal\Application\CurrencyScales;
use App\Module\DeliveryNotes\Application\DeliveryNotePage;
use App\Module\DeliveryNotes\Application\DeliveryNoteTemplate;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Application\Company\DemoCompanies;
use App\Texts\Application\TextsInForce;
use Twig\Environment;

/** `templates/pdf/delivery_note.html.twig`, worded from `translations/pdf.<language>.yaml`. */
final readonly class TwigDeliveryNoteTemplate implements DeliveryNoteTemplate
{
    public function __construct(private Environment $twig, private TextsInForce $texts, private CurrencyScales $scales, private CompanyLogo $logo, private DemoCompanies $demos)
    {
    }

    public function html(DeliveryNotePage $page): string
    {
        $company = $page->note->getCompany();

        // In the wording its printed labels kept, else the company's, else the installation's.
        return $this->texts->for($company->getId(), fn (): string => $this->twig->render('pdf/delivery_note.html.twig', [
            'page' => $page,
            'note' => $page->note,
            'header' => $page->note->getHeader(),
            'seller' => $page->seller,
            'customer' => $page->customer,
            'country' => strtolower($company->getCountryCode()),
            'scale' => $this->scales->of($page->seller->currency),
            'locale' => $page->language,
            'logo' => $this->logo->printed($company, $page->design),
            'demo' => $this->demos->isDemo($company->getId()),
        ]), $page->design->wording);
    }
}
