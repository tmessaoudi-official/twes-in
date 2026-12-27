<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Account;

use App\Identity\Application\Account\Email\AskEmailChange;
use App\Identity\Application\Account\Email\ConfirmEmailChange;
use App\Identity\Application\Account\Email\EmailChangeAnswer;
use App\Identity\Application\Account\Email\EmailChangeRefused;
use App\Identity\Application\Account\Email\PendingEmailChange;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Domain\Model\EmailChange;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\Http\SpentBudget;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** The address a person signs in with, changed by them: asked for, waited on, confirmed with the code mailed to it. */
final readonly class AccountEmailController
{
    public function __construct(
        private Security $security,
        private AskEmailChange $ask,
        private PendingEmailChange $pending,
        private ConfirmEmailChange $confirm,
        #[Target('email_change_account')]
        private RateLimiterFactoryInterface $accountLimiter,
        #[Target('email_change_address')]
        private RateLimiterFactoryInterface $addressLimiter,
    ) {
    }

    #[Route('/api/auth/account/email-change', name: 'api_auth_account_email_change', methods: ['GET'])]
    public function waiting(): Response
    {
        $change = $this->pending->of($this->account()->getId());

        return new JsonResponse(['pending' => null === $change ? null : self::shown($change)]);
    }

    #[Route('/api/auth/account/email-change', name: 'api_auth_account_email_change_ask', defaults: ['_api_respond' => true], methods: ['POST'])]
    public function ask(Request $request): Response
    {
        $userId = $this->account()->getId();
        try {
            $email = $this->ask->checked($userId, self::typed($request, 'email'));
        } catch (EmailChangeRefused $refused) {
            throw DomainRule::refused('email', $refused->getMessage(), $refused->reason, previous: $refused);
        } catch (StepUpRequired) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }
        // Counted once the request is one that writes to somebody: by the account asking, then by the address written to.
        foreach ([$this->accountLimiter->create($userId->toRfc4122()), $this->addressLimiter->create(hash('sha256', $email->value))] as $budget) {
            $limit = $budget->consume();
            if (!$limit->isAccepted()) {
                return SpentBudget::answer($limit);
            }
        }

        return new JsonResponse(['pending' => self::shown($this->ask->handle($userId, $email))]);
    }

    #[Route('/api/auth/account/email-change', name: 'api_auth_account_email_change_take_back', methods: ['DELETE'])]
    public function takeBack(): Response
    {
        $this->pending->takeBack($this->account()->getId());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/auth/account/email-change/confirm', name: 'api_auth_account_email_change_confirm', methods: ['POST'])]
    public function confirm(Request $request): Response
    {
        return match ($this->confirm->handle($this->account()->getId(), self::typed($request, 'code'), $request->getSession()->getId())) {
            EmailChangeAnswer::Changed => new Response(null, Response::HTTP_NO_CONTENT),
            EmailChangeAnswer::WrongCode => new JsonResponse(['error' => 'invalid_code'], Response::HTTP_UNPROCESSABLE_ENTITY),
            EmailChangeAnswer::Over => new JsonResponse(['error' => 'email_change_over'], Response::HTTP_CONFLICT),
            EmailChangeAnswer::Taken => new JsonResponse(['error' => 'email_taken'], Response::HTTP_CONFLICT),
        };
    }

    private function account(): SecurityUser
    {
        $account = $this->security->getUser();

        return $account instanceof SecurityUser ? $account : throw new \LogicException('The account endpoint runs behind the firewall.');
    }

    /** @return array{email: string, expiresAt: string} */
    private static function shown(EmailChange $change): array
    {
        return ['email' => $change->getNewEmail()->value, 'expiresAt' => $change->getExpiresAt()->format(\DATE_ATOM)];
    }

    private static function typed(Request $request, string $field): string
    {
        $body = json_decode($request->getContent(), true);
        $typed = \is_array($body) ? $body[$field] ?? null : null;

        return \is_string($typed) ? $typed : '';
    }
}
