<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Passkey;

use App\Identity\Application\Login\SignInFactors;
use App\Identity\Application\Mfa\LastSecondFactor;
use App\Identity\Application\Mfa\Passkey\BeginPasskeyAssertion;
use App\Identity\Application\Mfa\Passkey\BeginPasskeyRegistration;
use App\Identity\Application\Mfa\Passkey\FinishPasskeyLogin;
use App\Identity\Application\Mfa\Passkey\PasskeyHost;
use App\Identity\Application\Mfa\Passkey\PasskeyNotFound;
use App\Identity\Application\Mfa\Passkey\PasskeyRefused;
use App\Identity\Application\Mfa\Passkey\PasskeysOfAnotherAddress;
use App\Identity\Application\Mfa\Passkey\RegisterPasskey;
use App\Identity\Application\Mfa\Passkey\RemovePasskey;
use App\Identity\Application\Mfa\PasskeysElsewhere;
use App\Identity\Application\Mfa\RegenerateRecoveryCodesWithPasskey;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Domain\Model\Passkey;
use App\Identity\Domain\Repository\PasskeyRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Infrastructure\Security\PendingSecondFactor;
use App\Identity\Infrastructure\Security\SecondFactorLogin;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\Shared\Infrastructure\Http\SpentBudget;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * Passkeys: managing them from a signed-in session, answering the second half of a login with one, and replacing the
 * recovery codes against one.
 *
 * The two login endpoints are public in `access_control` for the reason /api/auth/mfa/verify is: no session exists yet,
 * and what authorises them is the pending marker the password step left. The replacement of the codes shares that
 * endpoint's budget, since it is the same proof paid another way. The login has one of its own (`mfa_way_in`): a passkey
 * gets past the lock wrong codes set, and those codes have spent the other.
 */
final readonly class PasskeyController
{
    private const string REGISTRATION = 'registration';
    private const string LOGIN = 'login';
    private const string RECOVERY = 'recovery';

    public function __construct(
        private Security $security,
        private PendingSecondFactor $pending,
        private PasskeyChallenges $challenges,
        #[Target('mfa_verify')]
        private RateLimiterFactoryInterface $mfaVerifyLimiter,
        #[Target('mfa_way_in')]
        private RateLimiterFactoryInterface $mfaWayInLimiter,
        private UserRepository $users,
        private PasskeyRepository $passkeys,
        private BeginPasskeyRegistration $beginRegistration,
        private RegisterPasskey $registerPasskey,
        private RemovePasskey $removePasskey,
        private BeginPasskeyAssertion $beginAssertion,
        private FinishPasskeyLogin $finishLogin,
        private RegenerateRecoveryCodesWithPasskey $regenerateRecoveryCodes,
        private SecondFactorLogin $secondFactorLogin,
        private PasskeyHost $host,
    ) {
    }

    #[Route('/api/auth/mfa/passkeys', name: 'api_auth_mfa_passkeys', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $user = $this->users->ofId($this->currentUserId()) ?? throw new \LogicException('An authenticated account always has a user row.');

        return new JsonResponse(['passkeys' => \array_map($this->describe(...), $this->passkeys->ofUser($user))]);
    }

    #[Route('/api/auth/mfa/passkeys/options', name: 'api_auth_mfa_passkeys_options', methods: ['POST'])]
    public function registrationOptions(): Response
    {
        $userId = $this->currentUserId();

        try {
            $options = $this->beginRegistration->handle($userId);
        } catch (PasskeyRefused) {
            return self::refused(Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (StepUpRequired) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        $this->challenges->remember(self::REGISTRATION, $userId, $options);

        return self::json($options);
    }

    #[Route('/api/auth/mfa/passkeys', name: 'api_auth_mfa_passkeys_register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $userId = $this->currentUserId();
        // Taken before anything is checked, so a failed attempt spends the challenge as surely as a successful one.
        $options = $this->challenges->take(self::REGISTRATION, $userId);
        $body = self::body($request);
        $credential = self::credentialIn($body);

        if (null === $options || null === $credential) {
            return self::refused(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $registered = $this->registerPasskey->handle($userId, $options, $credential, \is_string($body['name'] ?? null) ? $body['name'] : '');
        } catch (PasskeyRefused) {
            return self::refused(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['passkey' => $this->describe($registered->passkey), 'recoveryCodes' => $registered->recoveryCodes], Response::HTTP_CREATED);
    }

    #[Route('/api/auth/mfa/passkeys/{id}', name: 'api_auth_mfa_passkeys_remove', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
    public function remove(string $id): Response
    {
        try {
            $this->removePasskey->handle($this->currentUserId(), Uuid::fromString($id));
        } catch (PasskeyNotFound) {
            return new JsonResponse(['error' => 'passkey_not_found'], Response::HTTP_NOT_FOUND);
        } catch (LastSecondFactor) {
            return new JsonResponse(['error' => 'mfa_last_factor'], Response::HTTP_CONFLICT);
        } catch (PasskeysElsewhere) {
            return new JsonResponse(['error' => 'mfa_passkeys_elsewhere'], Response::HTTP_CONFLICT);
        } catch (StepUpRequired) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/auth/mfa/passkey-login/options', name: 'api_auth_mfa_passkey_login_options', methods: ['POST'])]
    public function loginOptions(): Response
    {
        $userId = $this->pending->waiting();

        if (null === $userId) {
            return new JsonResponse(['error' => 'mfa_not_pending'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $options = $this->beginAssertion->handle($userId);
        } catch (PasskeyRefused) {
            return self::refused(Response::HTTP_UNAUTHORIZED);
        } catch (PasskeysOfAnotherAddress) {
            return new JsonResponse(['error' => 'passkey_other_address'], Response::HTTP_UNAUTHORIZED);
        }

        $this->challenges->remember(self::LOGIN, $userId, $options);

        return self::json($options);
    }

    #[Route('/api/auth/mfa/passkey-login', name: 'api_auth_mfa_passkey_login', methods: ['POST'])]
    public function login(Request $request): Response
    {
        $userId = $this->pending->waiting();

        if (null === $userId) {
            return new JsonResponse(['error' => 'mfa_not_pending'], Response::HTTP_UNAUTHORIZED);
        }

        // Spent before the passkey is checked, so parallel attempts cannot outrun the budget; one that holds gives it back,
        // and with it the codes' own, so the session it opens can prove who is at the screen.
        $attempts = $this->mfaWayInLimiter->create($userId->toRfc4122().' passkey');
        $limit = $attempts->consume();
        if (!$limit->isAccepted()) {
            return SpentBudget::answer($limit);
        }

        $options = $this->challenges->take(self::LOGIN, $userId);
        $credential = self::credentialIn(self::body($request));

        if (null === $options || null === $credential) {
            return self::refused(Response::HTTP_UNAUTHORIZED);
        }

        try {
            $user = $this->finishLogin->handle($userId, $options, $credential);
        } catch (PasskeyRefused) {
            return self::refused(Response::HTTP_UNAUTHORIZED);
        }
        $attempts->reset();
        $this->mfaVerifyLimiter->create($userId->toRfc4122())->reset();

        return $this->secondFactorLogin->complete($user, SignInFactors::PasswordAndFactor);
    }

    #[Route('/api/auth/mfa/recovery-codes/passkey/options', name: 'api_auth_mfa_recovery_codes_passkey_options', methods: ['POST'])]
    public function recoveryOptions(): Response
    {
        $userId = $this->currentUserId();

        try {
            $options = $this->beginAssertion->handle($userId);
        } catch (PasskeyRefused) {
            return self::refused(Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (PasskeysOfAnotherAddress) {
            return new JsonResponse(['error' => 'passkey_other_address'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->challenges->remember(self::RECOVERY, $userId, $options);

        return self::json($options);
    }

    #[Route('/api/auth/mfa/recovery-codes/passkey', name: 'api_auth_mfa_recovery_codes_passkey', methods: ['POST'])]
    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $userId = $this->currentUserId();

        $attempts = $this->mfaVerifyLimiter->create($userId->toRfc4122());
        $limit = $attempts->consume();
        if (!$limit->isAccepted()) {
            return SpentBudget::answer($limit);
        }

        $options = $this->challenges->take(self::RECOVERY, $userId);
        $credential = self::credentialIn(self::body($request));

        if (null === $options || null === $credential) {
            return self::refused(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $codes = $this->regenerateRecoveryCodes->handle($userId, $options, $credential);
        } catch (PasskeyRefused) {
            return self::refused(Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $attempts->reset();

        return new JsonResponse(['recoveryCodes' => $codes]);
    }

    private function currentUserId(): Uuid
    {
        $account = $this->security->getUser();

        if (!$account instanceof SecurityUser) {
            // access_control already requires ROLE_USER here, so this is a contradiction, not a user error.
            throw new \LogicException('The passkey management endpoints run behind the firewall.');
        }

        return $account->getId();
    }

    /** @return array{elsewhere: bool, address: string|null, id: string, name: string, createdAt: string, lastUsedAt: string|null, discoverable: bool|null} */
    private function describe(Passkey $passkey): array
    {
        return [
            // Made for another address than this one: it works there, or nowhere once the installation has left that name.
            'elsewhere' => !$this->host->madeHere($passkey->getHost()),
            'address' => $this->host->addressOf($passkey->getHost()),
            'id' => $passkey->getId()->toRfc4122(),
            'name' => $passkey->getName(),
            'createdAt' => $passkey->getCreatedAt()->format(\DATE_ATOM),
            'lastUsedAt' => $passkey->getLastUsedAt()?->format(\DATE_ATOM),
            'discoverable' => $passkey->isDiscoverable(),
        ];
    }

    private static function json(string $json): Response
    {
        return new Response($json, Response::HTTP_OK, ['Content-Type' => 'application/json']);
    }

    private static function refused(int $status): JsonResponse
    {
        return new JsonResponse(['error' => 'invalid_passkey'], $status);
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

    /** @param array<array-key, mixed> $body */
    private static function credentialIn(array $body): ?string
    {
        return \is_array($body['credential'] ?? null) ? json_encode($body['credential'], \JSON_THROW_ON_ERROR) : null;
    }
}
