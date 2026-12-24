<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Mfa;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Identity\Application\Login\SignInFactors;
use App\Identity\Application\Mfa\PasskeysElsewhere;
use App\Identity\Application\Mfa\RegenerateRecoveryCodes;
use App\Identity\Application\Mfa\SecondFactorAlreadyEnrolled;
use App\Identity\Application\Mfa\SecondFactorLockout;
use App\Identity\Application\Mfa\SecondFactorRefused;
use App\Identity\Application\Mfa\SecondFactorUnreadable;
use App\Identity\Application\Mfa\Totp\AuthenticatorNotEnrolled;
use App\Identity\Application\Mfa\Totp\AuthenticatorRequired;
use App\Identity\Application\Mfa\Totp\BeginTotpEnrolment;
use App\Identity\Application\Mfa\Totp\BeginTotpReplacement;
use App\Identity\Application\Mfa\Totp\ConfirmTotpEnrolment;
use App\Identity\Application\Mfa\Totp\ConfirmTotpReplacement;
use App\Identity\Application\Mfa\Totp\RemoveAuthenticator;
use App\Identity\Application\Mfa\VerifySecondFactor;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Domain\ValueObject\RecoveryCode;
use App\Identity\Infrastructure\Security\PendingSecondFactor;
use App\Identity\Infrastructure\Security\SecondFactorLogin;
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

/**
 * The MFA endpoints: the second half of a login, and enrolling a factor in the first place.
 *
 * POST /api/auth/mfa/verify — the second half of a login.
 *
 * Public in `access_control` because by design no session exists yet: what authorises it is the pending
 * marker the password step left in this very session, not a role. Throttled hard, because six digits with a
 * step of leeway is a small space to guess in — and throttling alone only paces an attacker, so wrong codes
 * lock the account too, and a locked one is refused here rather than by `UserChecker`, which never runs on an
 * endpoint that has no session yet. A recovery code, the way past that lock, is counted on a budget of its own
 * (`mfa_way_in`): the wrong codes that set the lock have spent the other.
 */
final readonly class MfaController
{
    public function __construct(
        private PendingSecondFactor $pending,
        private VerifySecondFactor $verify,
        private Security $security,
        #[Target('mfa_verify')]
        private RateLimiterFactoryInterface $mfaVerifyLimiter,
        #[Target('mfa_way_in')]
        private RateLimiterFactoryInterface $mfaWayInLimiter,
        #[Target('mfa_confirm')]
        private RateLimiterFactoryInterface $mfaConfirmLimiter,
        private SecondFactorLockout $lockout,
        private BeginTotpEnrolment $beginEnrolment,
        private ConfirmTotpEnrolment $confirmEnrolment,
        private RegenerateRecoveryCodes $regenerateRecoveryCodes,
        private SecondFactorLogin $secondFactorLogin,
        private RemoveAuthenticator $removeAuthenticator,
        private BeginTotpReplacement $beginReplacement,
        private ConfirmTotpReplacement $confirmReplacement,
    ) {
    }

    #[Route('/api/auth/mfa/verify', name: 'api_auth_mfa_verify', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $userId = $this->pending->waiting();

        if (null === $userId) {
            // No password step, or it expired. Says nothing about whether the account exists or has MFA.
            return new JsonResponse(['error' => 'mfa_not_pending'], Response::HTTP_UNAUTHORIZED);
        }

        // Checked before the limiter, not after: both budgets are five, so a lock tested second would answer
        // too_many_attempts on the very request that ought to say the account is locked.
        $code = self::codeIn($request);
        if ($this->lockout->refuses($userId, $code)) {
            return new JsonResponse(['error' => 'account_locked'], Response::HTTP_UNAUTHORIZED);
        }

        // Spent before the code is checked, so parallel guesses cannot outrun the budget; a right code gives it back.
        $guesses = $this->mfaVerifyLimiter->create($userId->toRfc4122());
        $attempts = RecoveryCode::isShaped($code) ? $this->mfaWayInLimiter->create($userId->toRfc4122().' recovery') : $guesses;
        $limit = $attempts->consume();
        if (!$limit->isAccepted()) {
            return SpentBudget::answer($limit);
        }

        try {
            $user = $this->verify->handle($userId, $code);
        } catch (SecondFactorRefused) {
            $this->lockout->recordWrongCode($userId);

            return new JsonResponse(['error' => 'invalid_code'], Response::HTTP_UNAUTHORIZED);
        } catch (SecondFactorUnreadable) {
            // The stored secret cannot be read with the current APP_MFA_KEY: refused, but not a guess, so it does not
            // count toward the lock. The client hears the same invalid_code, which is what it
            // can act on (a recovery code); the audit row `unreadable_secret` tells the operator the secrets wait to be resealed.
            return new JsonResponse(['error' => 'invalid_code'], Response::HTTP_UNAUTHORIZED);
        }
        $attempts->reset();
        $guesses->reset();

        return $this->secondFactorLogin->complete($user, SignInFactors::PasswordAndFactor);
    }

    /** Step one of enrolment. Needs a full session: this changes the account, so it is not part of signing in. */
    #[Route('/api/auth/mfa/enrolment', name: 'api_auth_mfa_enrolment', methods: ['POST'])]
    public function begin(): JsonResponse
    {
        try {
            $enrolment = $this->beginEnrolment->handle($this->currentUserId());
        } catch (SecondFactorAlreadyEnrolled) {
            return new JsonResponse(['error' => 'mfa_already_enrolled'], Response::HTTP_CONFLICT);
        } catch (StepUpRequired) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse(['secret' => $enrolment->secret, 'provisioningUri' => $enrolment->provisioningUri]);
    }

    /**
     * Step two: the code proves the authenticator agrees, and the recovery codes come back once. Budgeted as tightly as
     * the login code, since a guess that lands installs an app and hands over its recovery codes, but on a budget of its
     * own: a person setting up an app may well mistype it, and must still prove who they are and sign in. No lock.
     */
    #[Route('/api/auth/mfa/enrolment/confirm', name: 'api_auth_mfa_enrolment_confirm', defaults: ['_api_respond' => true], methods: ['POST'])]
    public function confirm(Request $request): JsonResponse
    {
        $userId = $this->currentUserId();
        $limit = $this->mfaConfirmLimiter->create($userId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            return SpentBudget::answer($limit);
        }

        try {
            $codes = $this->confirmEnrolment->handle($userId, self::codeIn($request));
        } catch (SecondFactorRefused|SecondFactorUnreadable $refused) {
            throw self::codeRefused($refused);
        }

        return new JsonResponse(['recoveryCodes' => $codes]);
    }

    /** Forgets the authenticator, a phone lost or replaced, once a fresh proof is given; never while a second factor is required. */
    #[Route('/api/auth/mfa/authenticator', name: 'api_auth_mfa_authenticator_remove', methods: ['DELETE'])]
    public function remove(): Response
    {
        try {
            $this->removeAuthenticator->handle($this->currentUserId());
        } catch (AuthenticatorNotEnrolled) {
            return new JsonResponse(['error' => 'totp_not_enrolled'], Response::HTTP_NOT_FOUND);
        } catch (AuthenticatorRequired) {
            return new JsonResponse(['error' => 'mfa_authenticator_required'], Response::HTTP_CONFLICT);
        } catch (PasskeysElsewhere) {
            return new JsonResponse(['error' => 'mfa_passkeys_elsewhere'], Response::HTTP_CONFLICT);
        } catch (StepUpRequired) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Step one of moving the authenticator to a new phone or app: a new secret waits beside the one in force, which
     * keeps signing in until a code from the new app confirms it. Asks a fresh proof, the password or a passkey.
     */
    #[Route('/api/auth/mfa/authenticator/replacement', name: 'api_auth_mfa_authenticator_replacement', methods: ['POST'])]
    public function beginReplacement(): JsonResponse
    {
        try {
            $replacement = $this->beginReplacement->handle($this->currentUserId());
        } catch (AuthenticatorNotEnrolled) {
            return new JsonResponse(['error' => 'totp_not_enrolled'], Response::HTTP_NOT_FOUND);
        } catch (StepUpRequired) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse(['secret' => $replacement->secret, 'provisioningUri' => $replacement->provisioningUri]);
    }

    /**
     * Step two: a code from the new app puts it in the old one's place, with new recovery codes shown once; every other
     * session of the account ends. Budgeted as tightly as the login code, since whoever holds a session left open may
     * post codes here and a guess that lands hands over new recovery codes and signs the owner out everywhere, but on
     * the setup's own budget: a mistyped code from the new phone must not stop its owner signing in.
     */
    #[Route('/api/auth/mfa/authenticator/replacement/confirm', name: 'api_auth_mfa_authenticator_replacement_confirm', defaults: ['_api_respond' => true], methods: ['POST'])]
    public function confirmReplacement(Request $request): JsonResponse
    {
        $userId = $this->currentUserId();
        $limit = $this->mfaConfirmLimiter->create($userId->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            return SpentBudget::answer($limit);
        }

        try {
            $codes = $this->confirmReplacement->handle($userId, self::codeIn($request), $request->getSession()->getId());
        } catch (SecondFactorRefused|SecondFactorUnreadable $refused) {
            throw self::codeRefused($refused);
        }

        return new JsonResponse(['recoveryCodes' => $codes]);
    }

    /**
     * A new set of recovery codes against a current authenticator code. Throttled on the same budget as the login code,
     * because it is the same six digits to guess, and a guess here that lands hands over a whole set of codes.
     */
    #[Route('/api/auth/mfa/recovery-codes', name: 'api_auth_mfa_recovery_codes', defaults: ['_api_respond' => true], methods: ['POST'])]
    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $userId = $this->currentUserId();

        // The same six digits on the same budget, so the same lock: a guess that lands here hands over a whole
        // set of recovery codes. A session already signed in is no exemption — the guesser may not be its owner.
        if ($this->lockout->locked($userId)) {
            return new JsonResponse(['error' => 'account_locked'], Response::HTTP_UNAUTHORIZED);
        }

        $attempts = $this->mfaVerifyLimiter->create($userId->toRfc4122());
        $limit = $attempts->consume();
        if (!$limit->isAccepted()) {
            return SpentBudget::answer($limit);
        }

        try {
            $codes = $this->regenerateRecoveryCodes->handle($userId, self::codeIn($request));
        } catch (SecondFactorRefused $refused) {
            $this->lockout->recordWrongCode($userId);

            throw self::codeRefused($refused);
        } catch (SecondFactorUnreadable $unreadable) {
            // Not a guess, as at login: refused with the same answer, never counted.
            throw self::codeRefused($unreadable);
        }
        $attempts->reset();

        return new JsonResponse(['recoveryCodes' => $codes]);
    }

    /**
     * A code typed once signed in, to confirm an authenticator or to ask new recovery codes, refused on the code: the
     * screen marks the field it was typed in. The code typed at sign-in is a refusal of the sign-in, never of a field.
     */
    private static function codeRefused(\Throwable $refused): ValidationException
    {
        return DomainRule::refused('code', 'The code is not one the authenticator gives now.', 'invalid_code', previous: $refused);
    }

    private function currentUserId(): \Symfony\Component\Uid\Uuid
    {
        $account = $this->security->getUser();

        if (!$account instanceof SecurityUser) {
            // access_control already requires ROLE_USER here, so this is a contradiction, not a user error.
            throw new \LogicException('The MFA enrolment endpoints run behind the firewall.');
        }

        return $account->getId();
    }

    private static function codeIn(Request $request): string
    {
        try {
            $body = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '';
        }

        return \is_array($body) && \is_string($body['code'] ?? null) ? $body['code'] : '';
    }
}
