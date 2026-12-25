<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\StepUp;

use App\Identity\Application\CompanyProof\EntryProofRefused;
use App\Identity\Application\Mfa\Passkey\BeginPasskeyAssertion;
use App\Identity\Application\Mfa\Passkey\PasskeyRefused;
use App\Identity\Application\Mfa\Passkey\PasskeysOfAnotherAddress;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpCodeRefused;
use App\Identity\Application\StepUp\StepUpExhausted;
use App\Identity\Application\StepUp\StepUpPasskeyRequired;
use App\Identity\Application\StepUp\StepUpRefused;
use App\Identity\Infrastructure\Passkey\PasskeyChallenges;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Shared\Infrastructure\Http\SpentBudget;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Proving who is at the screen again, with the password (the authenticator code beside it where a company of the account
 * requires a second factor) or a passkey, as `ScreenProofs::ofStepUp` asks. The answer is only yes or no: what the proof
 * unlocks is the screen's to decide. A proof holds a few minutes, so several files in a row ask once (docs/SPEC.md
 * § 7, H-b2); leaving the customer screen spends it, or the customer next at the screen would ride on it.
 *
 * Both proofs draw on the budget of five attempts the second factor of a login has, keyed on the account: a password
 * that could be guessed here at the limiter's pace is guessed eventually, and the right one does not get round it.
 */
final readonly class StepUpController
{
    private const string PURPOSE = 'step_up';

    public function __construct(
        private Security $security,
        private PasskeyChallenges $challenges,
        #[Target('mfa_verify')]
        private RateLimiterFactoryInterface $limiter,
        private ConfirmStepUp $confirm,
        private BeginPasskeyAssertion $beginAssertion,
    ) {
    }

    #[Route('/api/auth/step-up', name: 'api_auth_step_up', methods: ['POST'])]
    public function password(Request $request): Response
    {
        $userId = $this->currentUserId();

        // Spent before the password is checked, so parallel guesses cannot outrun the budget; a right one gives it back.
        $attempts = $this->limiter->create($userId->toRfc4122());
        $limit = $attempts->consume();
        if (!$limit->isAccepted()) {
            return SpentBudget::answer($limit);
        }

        $body = self::body($request);
        $password = $body['password'] ?? null;
        $code = $body['code'] ?? null;

        try {
            $this->confirm->withPassword($userId, \is_string($password) ? $password : '', \is_string($code) ? $code : null);
        } catch (StepUpExhausted) {
            return $this->signedOut();
        } catch (StepUpPasskeyRequired) {
            // The words a company's entry answers for the same refusals, so the screen says them one way.
            return new JsonResponse(['error' => EntryProofRefused::PASSKEY_REQUIRED], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (StepUpRefused) {
            return new JsonResponse(['error' => 'invalid_credentials'], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (StepUpCodeRefused) {
            return new JsonResponse(['error' => EntryProofRefused::CODE], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $attempts->reset();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/auth/step-up/passkey/options', name: 'api_auth_step_up_passkey_options', methods: ['POST'])]
    public function passkeyOptions(): Response
    {
        $userId = $this->currentUserId();

        try {
            $options = $this->beginAssertion->handle($userId);
        } catch (PasskeyRefused) {
            return new JsonResponse(['error' => 'invalid_passkey'], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (PasskeysOfAnotherAddress) {
            return new JsonResponse(['error' => 'passkey_other_address'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->challenges->remember(self::PURPOSE, $userId, $options);

        return new Response($options, Response::HTTP_OK, ['Content-Type' => 'application/json']);
    }

    #[Route('/api/auth/step-up/passkey', name: 'api_auth_step_up_passkey', methods: ['POST'])]
    public function passkey(Request $request): Response
    {
        $userId = $this->currentUserId();

        $attempts = $this->limiter->create($userId->toRfc4122());
        $limit = $attempts->consume();
        if (!$limit->isAccepted()) {
            return SpentBudget::answer($limit);
        }

        // Taken before anything is checked, so a failed attempt spends the challenge as surely as a successful one.
        $options = $this->challenges->take(self::PURPOSE, $userId);
        $credential = self::body($request)['credential'] ?? null;

        if (null === $options || !\is_array($credential)) {
            return new JsonResponse(['error' => 'invalid_passkey'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->confirm->withPasskey($userId, $options, json_encode($credential, \JSON_THROW_ON_ERROR));
        } catch (StepUpExhausted) {
            return $this->signedOut();
        } catch (StepUpRefused) {
            return new JsonResponse(['error' => 'invalid_passkey'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $attempts->reset();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * The sign-in spent its wrong answers: it is signed out as a logout would, which ends its session record and the
     * phones it lent, and the account stays open for a new sign-in.
     */
    private function signedOut(): Response
    {
        $this->security->logout(false);

        return new JsonResponse(['error' => 'step_up_exhausted'], Response::HTTP_UNAUTHORIZED);
    }

    private function currentUserId(): Uuid
    {
        $account = $this->security->getUser();

        if (!$account instanceof SecurityUser) {
            // access_control already requires ROLE_USER here, so this is a contradiction, not a user error.
            throw new \LogicException('The step-up endpoints run behind the firewall.');
        }

        return $account->getId();
    }

    /** @return array<array-key, mixed> */
    private static function body(Request $request): array
    {
        try {
            $body = json_decode($request->getContent(), true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($body) ? $body : [];
    }
}
