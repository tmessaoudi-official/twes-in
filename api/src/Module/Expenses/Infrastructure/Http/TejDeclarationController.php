<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\Http;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Module\Expenses\Application\Tej\DeclareTejWithholdings;
use App\Module\Expenses\Application\Tej\TejDeclarationRefused;
use App\Module\Expenses\Infrastructure\ApiPlatform\Security\ExpensePermission;
use App\Module\Expenses\Infrastructure\Tej\TejDeclarationXml;
use App\Shared\Infrastructure\Http\BulkFile;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The month's withholdings as the file the company uploads to Tunisia's TEJ platform (docs/research/
 * tax-data-tunisia.md § 2.2), read with expense.read for the company acting. A plain controller rather than a
 * resource: the answer is a file, or the reason there is none. The module guard applies through this class's
 * namespace. Documented in ExpensesOpenApi. The file carries every vendor withheld that month out at once, so it is
 * an export: it waits for a recent step-up and records each file it hands out.
 */
#[AsController]
final readonly class TejDeclarationController implements BulkFile, DeclaresAuditActions
{
    public function __construct(
        private DeclareTejWithholdings $declare,
        private TejDeclarationXml $xml,
        private CompanyGuard $guard,
        private Security $security,
        private ConfirmStepUp $stepUp,
        private AuditTrail $audit,
    ) {
    }

    #[Route('/api/companies/{companyId}/withholding-declarations/tej/{year}-{month}', name: 'api_expense_tej_declaration', requirements: ['year' => '20\d{2}', 'month' => '0[1-9]|1[0-2]'], methods: ['GET'])]
    public function __invoke(string $companyId, string $year, string $month): Response
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), ExpensePermission::READ);
        $account = $this->security->getUser();
        if (!$account instanceof SecurityUser) {
            // The company guard has already refused anyone not signed in, so this is a contradiction, not a user error.
            throw new \LogicException('A withholding declaration is served behind the firewall.');
        }
        // What stops the declaration is said before a proof is asked: nobody proves who they are only to be told no, and
        // what it names, the company's profile and the month's expenses, an expenses reader reads already. The proof
        // guards the file alone. Asked after the company, so a stranger still meets the same 404 as for any company of others.
        try {
            $declaration = $this->declare->declare($company, (int) $year, (int) $month);
        } catch (TejDeclarationRefused $refused) {
            // refusal-shape: the refusal carries the expenses that stop the declaration, a list the screen opens.
            return new JsonResponse(
                ['code' => $refused->reason, 'params' => (object) $refused->params, 'message' => $refused->getMessage(), 'expenses' => $refused->expenses],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
        if (!$this->stepUp->isRecent($account->getId())) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        $file = $this->xml->write($declaration);
        // Recorded as every file handed out is, its filters by name: the month is the one it was asked for.
        $this->audit->record(new AuditEntry('export', $company->getId(), 'export.downloaded', $account->getId(), ['subject' => 'tej', 'format' => 'xml', 'filters' => ['month']], $company->getId()));

        return new Response($file, Response::HTTP_OK, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $declaration->fileName()),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function auditActions(): array
    {
        return [
            'export.downloaded' => new Recorded('export', AuditScope::Company),
        ];
    }
}
