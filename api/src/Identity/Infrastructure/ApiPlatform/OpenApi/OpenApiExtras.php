<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\ApiPlatform\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use App\Identity\Application\Login\PasskeySignInRefused;
use App\Identity\Application\Session\SessionEnd;
use App\Identity\Infrastructure\ApiPlatform\Resource\Me;
use App\Identity\Infrastructure\CustomerScreen\CustomerScreenLockListener;
use App\Identity\Infrastructure\Security\UserChecker;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * POST /api/auth/login and POST /api/auth/logout are firewall endpoints (json_login, logout) and GET /api/health
 * is a plain controller, so API Platform does not know them. This adds them to the OpenAPI document, which is
 * where the TypeScript client's types come from: LoginRequest, the error shape, the health shape, and the
 * fact that a login answers a Me. A duration it states is the operator's parameter, said as the operator set it.
 */
#[AsDecorator('api_platform.openapi.factory')]
final readonly class OpenApiExtras implements OpenApiFactoryInterface
{
    public function __construct(
        private OpenApiFactoryInterface $decorated,
        #[Autowire(param: 'app.company_proof.idle')]
        private string $companyProofIdle,
        #[Autowire(param: 'app.company_proof.lifetime')]
        private string $companyProofLifetime,
        #[Autowire(param: 'app.mfa.pending_ttl')]
        private string $pendingTtl,
    ) {
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $schemas = $openApi->getComponents()->getSchemas() ?? new \ArrayObject();

        $schemas['LoginRequest'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['email', 'password'],
            'properties' => [
                'email' => ['type' => 'string', 'format' => 'email'],
                'password' => ['type' => 'string', 'format' => 'password'],
            ],
        ]);
        $schemas['DemoEntry'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['country'],
            'properties' => ['country' => ['type' => 'string', 'description' => 'One of the countries GET /api/auth/demo offers']],
        ]);
        $schemas['AuthError'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['error'],
            'properties' => [
                'error' => [
                    'type' => 'string',
                    'enum' => ['invalid_credentials', 'account_locked', 'account_disabled', 'too_many_attempts', 'authentication_required', 'csrf_token_missing', 'csrf_token_invalid', 'mfa_not_pending', 'invalid_code', 'mfa_enrolment_required', 'mfa_already_enrolled', 'invalid_passkey', 'passkey_other_address', 'mfa_last_factor', 'mfa_authenticator_required', 'mfa_passkeys_elsewhere', 'passkey_not_found', 'demo_off', 'demo_busy', 'unknown_country', 'demo_refused', 'passkey_required', PasskeySignInRefused::OFF, PasskeySignInRefused::NEEDS_AUTHENTICATOR, PasskeySignInRefused::NEEDS_PASSKEY, 'step_up_required', 'step_up_exhausted', 'totp_not_enrolled', 'enabled_required', 'not_found', 'link_not_usable', 'session_not_found', 'platform_operator', 'sole_owner', 'email_change_over', 'email_taken', CustomerScreenLockListener::LOCKED, UserChecker::OPERATOR_OUTSIDE],
                ],
                'done' => ['type' => 'string', 'enum' => [SessionEnd::PASSWORD_CHANGED, SessionEnd::ACCOUNT_DELETION], 'description' => 'With authentication_required: what ended the session the request carried, when its account did it'],
                'finalAt' => ['type' => 'string', 'format' => 'date-time', 'description' => 'With account_deletion: when it is final; signing in before takes it back'],
            ],
        ]);
        $schemas['Health'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['status', 'database', 'build', 'deployment', 'statusUrl', 'passkeys', 'web'],
            'properties' => [
                'status' => ['type' => 'string', 'enum' => ['ok', 'degraded']],
                'database' => ['type' => 'string', 'enum' => ['ok', 'unreachable']],
                'build' => [
                    'type' => 'object',
                    'required' => ['version', 'commit', 'mode'],
                    'properties' => [
                        'version' => ['type' => ['string', 'null'], 'description' => 'YYYY.MM.DD.N, « -dirty » when built from uncommitted changes; null when the image was built without one'],
                        'commit' => ['type' => ['string', 'null'], 'description' => 'The short hash of the last commit the version counts'],
                        'mode' => ['type' => ['string', 'null'], 'description' => 'The kernel environment: prod, dev or test; null when the operator has the release alone said (app.health.public_build)'],
                    ],
                ],
                'deployment' => ['type' => ['string', 'null'], 'description' => 'The deployment this is (dev, staging, prod), null when it names none'],
                'statusUrl' => ['type' => ['string', 'null'], 'description' => 'The public status page (support.status_url), null when none is set or the database does not answer'],
                'passkeys' => [
                    'type' => 'object',
                    'required' => ['places'],
                    'description' => 'Where passkeys work: WebAuthn binds each to one host, so every address of the installation has its own, and a page at none of these cannot use any',
                    'properties' => [
                        'places' => [
                            'type' => 'array',
                            'description' => 'The installation\'s own address first',
                            'items' => [
                                'type' => 'object',
                                'required' => ['host', 'address'],
                                'properties' => [
                                    'host' => ['type' => 'string', 'description' => 'The relying party id passkeys are bound to there'],
                                    'address' => ['type' => 'string', 'description' => 'The address to open'],
                                ],
                            ],
                        ],
                    ],
                ],
                'web' => [
                    'type' => 'object',
                    'required' => ['errorReportsPerPage', 'errorReportBytes', 'errorMessageLength', 'errorStackLength', 'submissionRetryMinutes', 'passwordResetSeconds', 'signupSeconds', 'stepUpSeconds', 'recordsUndoableSeconds', 'erasureUndoableSeconds', 'attachmentMaxBytes', 'attachmentTypes', 'attachmentsPerSubject'],
                    'description' => 'What the operator set for the page itself, read as it starts',
                    'properties' => [
                        'errorReportsPerPage' => ['type' => 'integer', 'description' => 'The errors one page load reports to POST /api/client-errors (app.client_errors.per_page); 0 sends none'],
                        'errorReportBytes' => ['type' => 'integer', 'description' => 'The size in bytes past which POST /api/client-errors refuses a report unread (app.client_errors.max_body)'],
                        'errorMessageLength' => ['type' => 'integer', 'description' => 'The characters of a report\'s message the API keeps (app.client_errors.max_message)'],
                        'errorStackLength' => ['type' => 'integer', 'description' => 'The characters of a report\'s stack the API keeps (app.client_errors.max_stack)'],
                        'submissionRetryMinutes' => ['type' => 'integer', 'description' => 'The minutes a write whose answer never came keeps its Idempotency-Key for being sent again (app.submissions.retry_minutes)'],
                        'passwordResetSeconds' => ['type' => 'integer', 'description' => 'How long a password reset link works, in seconds (app.password_reset.valid_for)'],
                        'signupSeconds' => ['type' => 'integer', 'description' => 'How long a signup link works, in seconds (app.signup.valid_for)'],
                        'stepUpSeconds' => ['type' => 'integer', 'description' => 'How long a confirmed step-up proof holds, in seconds (app.step_up.valid_for)'],
                        'recordsUndoableSeconds' => ['type' => 'integer', 'description' => 'How long a delete, a merge or an import can be taken back, in seconds (app.records.undoable_for)'],
                        'erasureUndoableSeconds' => ['type' => 'integer', 'description' => 'How long an erasure can be taken back, in seconds (app.erasure.undoable_for)'],
                        'attachmentMaxBytes' => ['type' => 'integer', 'description' => 'The most a file attached to a record holds, in bytes (app.files.upload_max_bytes)'],
                        'attachmentTypes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The media types a file attached to a record may be, read from its bytes (app.files.attachment_types)'],
                        'attachmentsPerSubject' => ['type' => 'integer', 'description' => 'The most files one record keeps (app.files.attachments_per_subject)'],
                    ],
                ],
            ],
        ]);

        $me = $this->meSchemaName($schemas);
        $errorResponse = static fn (string $description): Response => new Response($description, new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/AuthError']))]));
        // A value sent refused is a violation on its field, written by API Platform's error handling as for a resource.
        $violation = new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/ConstraintViolation']));
        $violationResponse = static fn (string $description): Response => new Response($description, new \ArrayObject(['application/problem+json' => $violation, 'application/json' => $violation]));
        // A spent budget says when to come back, in seconds, as SpentBudget writes it.
        $spentResponse = static fn (string $description): Response => new Response($description, new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/AuthError']))]), new \ArrayObject(['Retry-After' => ['description' => 'Seconds until the budget may be spent again', 'schema' => ['type' => 'integer', 'minimum' => 1]]]));

        $openApi->getPaths()->addPath('/api/auth/login', new PathItem(post: new Operation(
            operationId: 'login',
            tags: ['Auth'],
            responses: [
                '200' => new Response('Signed in, or a second factor is owed', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['oneOf' => [['$ref' => '#/components/schemas/'.$me], ['$ref' => '#/components/schemas/MfaPending']]]))])),
                '400' => $errorResponse('Malformed body'),
                '401' => $errorResponse('Wrong credentials, locked or disabled account'),
                '403' => $errorResponse('CSRF check failed'),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Sign in with email and password',
            requestBody: new RequestBody('Credentials', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/LoginRequest']))]), true),
        )));
        // The demo's availability is an API Platform resource on the same path: entering is added beside it.
        $demo = $openApi->getPaths()->getPath('/api/auth/demo') ?? throw new \LogicException('The demo availability is documented by its resource.');
        $openApi->getPaths()->addPath('/api/auth/demo', $demo->withPost(new Operation(
            operationId: 'enterDemo',
            tags: ['Auth'],
            responses: [
                '200' => new Response('Signed in as the owner of the demo sandbox of that country', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/'.$me]))])),
                '400' => $errorResponse('No demo for that country (unknown_country)'),
                '403' => $errorResponse('CSRF check failed'),
                '404' => $errorResponse('The demo is switched off (demo_off)'),
                '429' => $spentResponse('Too many entries from this client'),
                '503' => $errorResponse('None ready yet; try again after Retry-After (demo_busy)'),
            ],
            summary: 'Enter the demo: signed in, with no account, as the owner of a sandbox of the country picked',
            requestBody: new RequestBody('The country', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/DemoEntry']))]), true),
        )));
        $openApi->getPaths()->addPath('/api/auth/logout', new PathItem(post: new Operation(
            operationId: 'logout',
            tags: ['Auth'],
            responses: [
                '204' => new Response('Signed out; the session is invalidated'),
                '403' => $errorResponse('CSRF check failed'),
            ],
            summary: 'Sign out',
        )));
        // The MFA endpoints are plain controllers for the same reason login is: one of them has to call
        // Security::login() itself. They still belong in the document, because that is where the SPA's types
        // come from.
        $schemas['MfaCode'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['code'],
            'properties' => [
                'code' => ['type' => 'string', 'description' => 'A six-digit code, or a recovery code.'],
            ],
        ]);
        $schemas['PasskeySignInSwitch'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['enabled'],
            'properties' => [
                'enabled' => ['type' => 'boolean', 'description' => 'Whether a passkey alone may sign this account in'],
            ],
        ]);
        $schemas['StepUpPassword'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['password'],
            'properties' => [
                'password' => ['type' => 'string', 'description' => "The signed-in account's own password."],
                'code' => ['type' => 'string', 'description' => 'The authenticator code, where Me.stepUpProof.code asks one beside the password'],
            ],
        ]);
        $schemas['CompanyProofPassword'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['password'],
            'properties' => [
                'password' => ['type' => 'string', 'description' => "The signed-in account's own password."],
                'code' => ['type' => 'string', 'description' => 'The authenticator code, where Me.companyProof.code asks one beside the password'],
            ],
        ]);
        $schemas['MfaPending'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['mfaRequired'],
            'properties' => ['mfaRequired' => ['type' => 'boolean', 'enum' => [true]]],
        ]);
        $schemas['MfaEnrolment'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['secret', 'provisioningUri'],
            'properties' => [
                'secret' => ['type' => 'string', 'description' => 'Base32, for typing in by hand.'],
                'provisioningUri' => ['type' => 'string', 'description' => 'otpauth:// URI, for the QR code.'],
            ],
        ]);
        $schemas['MfaRecoveryCodes'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['recoveryCodes'],
            'properties' => [
                'recoveryCodes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Shown once and never again.'],
            ],
        ]);

        $jsonOf = static fn (string $schema, string $description): Response => new Response($description, new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/'.$schema]))]));
        $codeBody = new RequestBody('The code', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/MfaCode']))]), true);

        $openApi->getPaths()->addPath('/api/auth/mfa/verify', new PathItem(post: new Operation(
            operationId: 'verifySecondFactor',
            tags: ['Auth'],
            responses: [
                '200' => new Response('Signed in; the session cookie is set', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/'.$me]))])),
                '401' => $errorResponse('No pending login, or the code is wrong'),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Finish a login that owes a second factor',
            requestBody: $codeBody,
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/enrolment', new PathItem(post: new Operation(
            operationId: 'beginMfaEnrolment',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('MfaEnrolment', 'A pending secret; not in force until confirmed'),
                '401' => $errorResponse('Not signed in'),
                '403' => $errorResponse('No fresh proof of who is at the screen (step_up_required)'),
                '409' => $errorResponse('An authenticator is already in force'),
            ],
            summary: 'Start enrolling an authenticator',
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/enrolment/confirm', new PathItem(post: new Operation(
            operationId: 'confirmMfaEnrolment',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('MfaRecoveryCodes', 'Enrolled; the recovery codes are shown once'),
                '401' => $errorResponse('Not signed in'),
                '422' => $violationResponse('A violation on code (invalid_code): it does not match the pending secret'),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Confirm the authenticator and receive the recovery codes',
            requestBody: $codeBody,
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/authenticator/replacement', new PathItem(post: new Operation(
            operationId: 'beginAuthenticatorReplacement',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('MfaEnrolment', 'A new secret waiting beside the one in force, which keeps working until confirmed'),
                '401' => $errorResponse('Not signed in'),
                '403' => $errorResponse('No fresh proof of who is at the screen (step_up_required)'),
                '404' => $errorResponse('No authenticator in force to replace'),
            ],
            summary: 'Start moving the authenticator to a new phone or app',
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/authenticator/replacement/confirm', new PathItem(post: new Operation(
            operationId: 'confirmAuthenticatorReplacement',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('MfaRecoveryCodes', 'The new app is in force; new recovery codes, shown once; every other session ended'),
                '401' => $errorResponse('Not signed in'),
                '422' => $violationResponse('A violation on code (invalid_code): no replacement waiting, or the code is not the new app\'s'),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Confirm the new authenticator with one of its codes',
            requestBody: $codeBody,
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/recovery-codes', new PathItem(post: new Operation(
            operationId: 'regenerateRecoveryCodes',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('MfaRecoveryCodes', 'A new set; every earlier code stops working'),
                '401' => $errorResponse('Not signed in'),
                '422' => $violationResponse('A violation on code (invalid_code): no authenticator, or the code is not a current authenticator code'),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Replace the recovery codes, proven by a current authenticator code',
            requestBody: $codeBody,
        )));

        // Passkeys. Options and credentials are WebAuthn's own JSON (Level 3 § 5.1 toJSON, § 5.4 and § 5.5), which the SPA
        // hands to PublicKeyCredential.parseCreationOptionsFromJSON / parseRequestOptionsFromJSON and posts back unchanged.
        $schemas['PublicKeyCredentialOptionsJson'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['challenge'],
            'additionalProperties' => true,
            'properties' => ['challenge' => ['type' => 'string', 'description' => 'Base64url.']],
        ]);
        $schemas['PasskeyCredentialJson'] = new \ArrayObject([
            'type' => 'object',
            'additionalProperties' => true,
            'description' => 'What PublicKeyCredential.toJSON() returns.',
        ]);
        $schemas['Passkey'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['id', 'name', 'createdAt', 'lastUsedAt', 'discoverable', 'elsewhere', 'address'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'name' => ['type' => 'string'],
                'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                'lastUsedAt' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                'discoverable' => ['type' => ['boolean', 'null'], 'description' => 'Whether the key lives on the device and can sign in alone, as the browser said when it made it; null when it said nothing.'],
                'elsewhere' => ['type' => 'boolean', 'description' => 'Made for another address than the one asked at, where it does not work.'],
                'address' => ['type' => ['string', 'null'], 'description' => 'The address it works at; null once the installation answers there no longer: its owner adds one again.'],
            ],
        ]);
        $schemas['PasskeyList'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['passkeys'],
            'properties' => ['passkeys' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Passkey']]],
        ]);
        $schemas['PasskeyRegistration'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['name', 'credential'],
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 80],
                'credential' => ['$ref' => '#/components/schemas/PasskeyCredentialJson'],
            ],
        ]);
        $schemas['PasskeyRegistered'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['passkey', 'recoveryCodes'],
            'properties' => [
                'passkey' => ['$ref' => '#/components/schemas/Passkey'],
                'recoveryCodes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'A set of recovery codes (app.recovery_codes.per_set, ten as shipped), shown once, when this passkey is the first factor; otherwise empty.'],
            ],
        ]);
        $schemas['PasskeyAssertion'] = new \ArrayObject([
            'type' => 'object',
            'required' => ['credential'],
            'properties' => ['credential' => ['$ref' => '#/components/schemas/PasskeyCredentialJson']],
        ]);
        $bodyOf = static fn (string $schema, string $description): RequestBody => new RequestBody($description, new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/'.$schema]))]), true);

        $openApi->getPaths()->addPath('/api/auth/mfa/passkeys', new PathItem(
            get: new Operation(
                operationId: 'listPasskeys',
                tags: ['Auth'],
                responses: [
                    '200' => $jsonOf('PasskeyList', 'The passkeys of the signed-in account, oldest first'),
                    '401' => $errorResponse('Not signed in'),
                ],
                summary: 'List the passkeys of the signed-in account',
            ),
            post: new Operation(
                operationId: 'registerPasskey',
                tags: ['Auth'],
                responses: [
                    '201' => $jsonOf('PasskeyRegistered', 'Registered and in force'),
                    '401' => $errorResponse('Not signed in'),
                    '422' => $errorResponse('No registration under way, or the credential does not verify'),
                ],
                summary: 'Register a passkey against the creation options just issued',
                requestBody: $bodyOf('PasskeyRegistration', 'The new credential and a name for it'),
            ),
        ));
        $openApi->getPaths()->addPath('/api/auth/mfa/passkeys/options', new PathItem(post: new Operation(
            operationId: 'passkeyRegistrationOptions',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('PublicKeyCredentialOptionsJson', \sprintf('Creation options, answerable once within %s (app.mfa.pending_ttl)', $this->pendingTtl)),
                '401' => $errorResponse('Not signed in'),
                '403' => $errorResponse('No fresh proof of who is at the screen (step_up_required)'),
            ],
            summary: 'Start registering a passkey',
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/passkeys/{id}', new PathItem(delete: new Operation(
            operationId: 'removePasskey',
            tags: ['Auth'],
            responses: [
                '204' => new Response('Removed'),
                '401' => $errorResponse('Not signed in'),
                '403' => $errorResponse('No fresh proof of who is at the screen (step_up_required)'),
                '404' => $errorResponse('No such passkey on this account'),
                '409' => $errorResponse('`mfa_last_factor`: the last factor that works, of an account a company requires to have one; `mfa_passkeys_elsewhere`: the passkeys left were all made on another name and could not answer at the next sign-in'),
            ],
            summary: 'Remove a passkey',
            parameters: [new Parameter('id', 'path', 'The passkey', true, schema: ['type' => 'string', 'format' => 'uuid'])],
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/passkey-sign-in', new PathItem(put: new Operation(
            operationId: 'switchPasskeySignIn',
            tags: ['Auth'],
            responses: [
                '204' => new Response('Switched, or already so'),
                '400' => $errorResponse('No yes or no given (enabled_required)'),
                '401' => $errorResponse('Not signed in'),
                '403' => $errorResponse('Switching on without a fresh proof of who is at the screen (step_up_required)'),
                '422' => $errorResponse('Cannot be switched on here: off at this installation (passkey_sign_in_off), no authenticator app (passkey_sign_in_needs_authenticator), or no passkey that lives on its device (passkey_sign_in_needs_passkey)'),
            ],
            summary: 'Let a passkey alone sign the account in, or stop it',
            requestBody: new RequestBody('On or off', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/PasskeySignInSwitch']))]), true),
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/authenticator', new PathItem(delete: new Operation(
            operationId: 'removeAuthenticator',
            tags: ['Auth'],
            responses: [
                '204' => new Response('Removed; another may be enrolled'),
                '401' => $errorResponse('Not signed in'),
                '403' => $errorResponse('No fresh proof of who is at the screen (step_up_required)'),
                '404' => $errorResponse('No authenticator in force on this account (totp_not_enrolled)'),
                '409' => $errorResponse('`mfa_authenticator_required`: a company requires a second factor of the account; `mfa_passkeys_elsewhere`: its passkeys were all made on another name and could not answer at the next sign-in'),
            ],
            summary: 'Remove the authenticator app',
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/passkey-login/options', new PathItem(post: new Operation(
            operationId: 'passkeyLoginOptions',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('PublicKeyCredentialOptionsJson', 'Request options for the pending account'),
                '401' => $errorResponse('No pending login, or the account has no passkey'),
            ],
            summary: 'Start answering a pending login with a passkey',
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/passkey-login', new PathItem(post: new Operation(
            operationId: 'finishPasskeyLogin',
            tags: ['Auth'],
            responses: [
                '200' => new Response('Signed in; the session cookie is set', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/'.$me]))])),
                '401' => $errorResponse('No pending login, or the passkey does not verify'),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Finish a login that owes a second factor with a passkey',
            requestBody: $bodyOf('PasskeyAssertion', 'The assertion'),
        )));
        $openApi->getPaths()->addPath('/api/auth/passkey-sign-in/options', new PathItem(post: new Operation(
            operationId: 'passkeySignInOptions',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('PublicKeyCredentialOptionsJson', 'Request options naming no passkey: the device offers its own'),
                '404' => $errorResponse('The installation keeps the sign-in with a passkey alone off (passkey_sign_in_off)'),
            ],
            summary: 'Begin a sign-in with a passkey alone',
        )));
        $openApi->getPaths()->addPath('/api/auth/passkey-sign-in', new PathItem(post: new Operation(
            operationId: 'signInWithPasskey',
            tags: ['Auth'],
            responses: [
                '200' => new Response('Signed in; the session cookie is set', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/'.$me]))])),
                '401' => $errorResponse('The same for every refusal (invalid_passkey), or a deactivated account once the passkey is proved (account_disabled)'),
                '429' => $spentResponse('Too many attempts from this client'),
            ],
            summary: 'Sign in with a passkey alone, where its owner let it',
            requestBody: $bodyOf('PasskeyAssertion', 'The assertion'),
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/recovery-codes/passkey/options', new PathItem(post: new Operation(
            operationId: 'recoveryCodesPasskeyOptions',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('PublicKeyCredentialOptionsJson', "Request options naming the account's passkeys"),
                '401' => $errorResponse('Not signed in'),
                '422' => $errorResponse('The account has no passkey'),
            ],
            summary: 'Start replacing the recovery codes against a passkey',
        )));
        $openApi->getPaths()->addPath('/api/auth/mfa/recovery-codes/passkey', new PathItem(post: new Operation(
            operationId: 'regenerateRecoveryCodesWithPasskey',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('MfaRecoveryCodes', 'A new set; every earlier code stops working'),
                '401' => $errorResponse('Not signed in'),
                '422' => $errorResponse("No options to answer, or the passkey is not one of the account's or does not verify"),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Replace the recovery codes, proven by a passkey',
            requestBody: $bodyOf('PasskeyAssertion', 'The assertion'),
        )));

        // Step-up: the signed-in person proves who they are again before something a stranger at the screen must not do.
        $openApi->getPaths()->addPath('/api/auth/step-up', new PathItem(post: new Operation(
            operationId: 'stepUpWithPassword',
            tags: ['Auth'],
            responses: [
                '204' => new Response('The password is the account\'s, and the code where one is asked'),
                '401' => $errorResponse('Not signed in, or `step_up_exhausted`: that wrong answer was the last this sign-in may give (app.step_up.attempts), which is now signed out'),
                '422' => $errorResponse('`invalid_credentials`: the password is not the account\'s; `invalid_code`: a second factor is required of the account and the authenticator code is missing or wrong; `passkey_required`: a second factor is required and the account\'s is a passkey, which alone proves it'),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Confirm who is at the screen with the password, and the authenticator code where one is required',
            requestBody: new RequestBody('The password, and the code where Me.stepUpProof.code asks one', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/StepUpPassword']))]), true),
        )));
        $openApi->getPaths()->addPath('/api/auth/step-up/passkey/options', new PathItem(post: new Operation(
            operationId: 'stepUpPasskeyOptions',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('PublicKeyCredentialOptionsJson', "Request options naming the account's passkeys"),
                '401' => $errorResponse('Not signed in'),
                '422' => $errorResponse('The account has no passkey'),
            ],
            summary: 'Start confirming who is at the screen with a passkey',
        )));
        $openApi->getPaths()->addPath('/api/auth/step-up/passkey', new PathItem(post: new Operation(
            operationId: 'stepUpWithPasskey',
            tags: ['Auth'],
            responses: [
                '204' => new Response('The passkey is one of the account\'s and answered the options'),
                '401' => $errorResponse('Not signed in, or `step_up_exhausted`: that wrong answer was the last this sign-in may give (app.step_up.attempts), which is now signed out'),
                '422' => $errorResponse("No options to answer, or the passkey is not one of the account's or does not verify"),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Confirm who is at the screen with a passkey',
            requestBody: $bodyOf('PasskeyAssertion', 'The assertion'),
        )));
        // A company's own proof: an account in two companies or more proves itself once per sign-in for each it enters.
        $proofParameters = [new Parameter('companyId', 'path', 'The company to enter', true, schema: ['type' => 'string', 'format' => 'uuid'])];
        $openApi->getPaths()->addPath('/api/companies/{companyId}/proof', new PathItem(post: new Operation(
            operationId: 'proveCompanyEntry',
            tags: ['Auth'],
            responses: [
                '204' => new Response(\sprintf('The company is proved for this sign-in, until sign-out, %s left alone (app.company_proof.idle) or %s in all (app.company_proof.lifetime)', $this->companyProofIdle, $this->companyProofLifetime)),
                '401' => $errorResponse('Not signed in, or `step_up_exhausted`: that wrong answer was the last this sign-in may give (app.step_up.attempts), which is now signed out'),
                '404' => $errorResponse('Not a company of the account'),
                '422' => $errorResponse('`invalid_credentials`: the password is not the account\'s; `invalid_code`: the company asks the authenticator code and it is missing or wrong; `passkey_required`: the company requires a second factor and the account\'s is a passkey, which alone enters it'),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Enter a company with the password, and the authenticator code where it requires one',
            parameters: $proofParameters,
            requestBody: new RequestBody('The password, and the code where the company asks one (Me.companyProof.code)', new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/CompanyProofPassword']))]), true),
        )));
        $openApi->getPaths()->addPath('/api/companies/{companyId}/proof/passkey/options', new PathItem(post: new Operation(
            operationId: 'companyProofPasskeyOptions',
            tags: ['Auth'],
            responses: [
                '200' => $jsonOf('PublicKeyCredentialOptionsJson', "Request options naming the account's passkeys"),
                '401' => $errorResponse('Not signed in'),
                '403' => $errorResponse('`passkey_sign_in_off`: the company, or the installation, does not take a passkey to enter, or the account holds none'),
                '404' => $errorResponse('Not a company of the account'),
            ],
            summary: 'Start entering a company with a passkey',
            parameters: $proofParameters,
        )));
        $openApi->getPaths()->addPath('/api/companies/{companyId}/proof/passkey', new PathItem(post: new Operation(
            operationId: 'proveCompanyEntryWithPasskey',
            tags: ['Auth'],
            responses: [
                '204' => new Response('The company is proved for this sign-in'),
                '401' => $errorResponse('Not signed in, or `step_up_exhausted`'),
                '404' => $errorResponse('Not a company of the account'),
                '422' => $errorResponse("`invalid_passkey`: no options to answer, or the passkey is not one of the account's or does not verify"),
                '429' => $spentResponse('Too many attempts'),
            ],
            summary: 'Enter a company with a passkey',
            parameters: $proofParameters,
            requestBody: $bodyOf('PasskeyAssertion', 'The assertion'),
        )));
        $openApi->getPaths()->addPath('/api/auth/customer-screen', new PathItem(delete: new Operation(
            operationId: 'leaveCustomerScreen',
            tags: ['Auth'],
            responses: [
                '204' => new Response('The sign-in reaches the whole app again, and the proof it used is spent'),
                '401' => $errorResponse('Not signed in'),
                '403' => $errorResponse('No fresh proof of who is at the screen (step_up_required)'),
            ],
            summary: 'Leave the customer screen, once who is at the screen proved it',
        )));

        $health = static fn (string $description): Response => new Response($description, new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['$ref' => '#/components/schemas/Health']))]));
        $openApi->getPaths()->addPath('/api/health', new PathItem(get: new Operation(
            operationId: 'health',
            tags: ['Health'],
            responses: ['200' => $health('The database answers'), '503' => $health('The database does not answer')],
            summary: 'Liveness, public',
        )));

        return $openApi->withComponents($openApi->getComponents()->withSchemas($schemas));
    }

    /**
     * API Platform names the Me schema by resource and format ("Me", "Me.jsonld", …); pick whatever it produced.
     *
     * @param \ArrayObject<string, mixed> $schemas
     */
    private function meSchemaName(\ArrayObject $schemas): string
    {
        foreach (array_keys($schemas->getArrayCopy()) as $name) {
            if ('Me' === $name || str_starts_with($name, 'Me.') || str_starts_with($name, 'Me-')) {
                return $name;
            }
        }

        throw new \LogicException('The Me resource must produce an OpenAPI schema before the login endpoint can reference it.');
    }
}
