<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Scanning\Infrastructure\Http;

use App\Module\Scanning\Application\PhonePairings;
use App\Module\Scanning\Application\PhonePhotos;
use App\Module\Scanning\Domain\Exception\ScanPairingRefused;
use App\Shared\Infrastructure\Http\ClientAddress;
use App\Shared\Infrastructure\Http\ReceivedFile;
use App\Shared\Infrastructure\Http\SpentBudget;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * The phone's side of a pairing, with no session by design: it claims the link once, then presents the key the claim
 * gave it in `X-Pairing-Key`. It reads nothing of the company; all it can do is hand a code, a tapped choice or a
 * photo to the tab that lent it, and hear that tab's echoes. Public in
 * config/packages/security.yaml, budgeted in rate_limiter.yaml, documented in ScanningOpenApi.
 */
#[AsController]
final readonly class PairedPhoneController
{
    public const string KEY_HEADER = 'X-Pairing-Key';

    public function __construct(
        private PhonePairings $pairings,
        private PhonePhotos $photos,
        #[Target('scan_pairing_claim')]
        private RateLimiterFactoryInterface $claimLimiter,
        #[Target('scan_pairing_phone')]
        private RateLimiterFactoryInterface $phoneLimiter,
        #[Target('scan_pairing_photo')]
        private RateLimiterFactoryInterface $photoLimiter,
    ) {
    }

    #[Route('/api/scan-pairings/claim', name: 'api_scan_pairing_claim', methods: ['POST'])]
    public function claim(Request $request): Response
    {
        $limit = $this->claimLimiter->create(ClientAddress::of($request))->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(SpentBudget::secondsUntil($limit), 'Too many pairing links tried from here; try again later.');
        }
        $link = PairingErrors::body($request)['link'] ?? null;
        if (!\is_string($link) || 1 !== preg_match('/^[0-9a-f]{64}$/D', $link)) {
            return new JsonResponse(['error' => 'unknown'], Response::HTTP_NOT_FOUND);
        }
        try {
            $claimed = $this->pairings->claim($link);
        } catch (ScanPairingRefused $refused) {
            return PairingErrors::refused($refused);
        }

        return new JsonResponse(['id' => $claimed->id->toRfc4122(), 'key' => $claimed->key]);
    }

    #[Route('/api/scan-pairings/{id}/scans', name: 'api_scan_pairing_scan', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function scan(string $id, Request $request): Response
    {
        $body = PairingErrors::body($request);

        return $this->asThePhone($id, $request, function (Uuid $pairing, string $key) use ($body): Response {
            $code = $body['code'] ?? null;
            $scan = $body['scan'] ?? null;
            // Anything that is not text is refused as malformed, once the key has been checked.
            $this->pairings->scan($pairing, $key, \is_string($code) ? $code : '', \is_string($scan) ? $scan : '');

            return new Response(null, Response::HTTP_ACCEPTED);
        });
    }

    #[Route('/api/scan-pairings/{id}/choices', name: 'api_scan_pairing_choice', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function choose(string $id, Request $request): Response
    {
        $body = PairingErrors::body($request);

        return $this->asThePhone($id, $request, function (Uuid $pairing, string $key) use ($body): Response {
            $echo = $body['echo'] ?? null;
            $choice = $body['choice'] ?? null;
            $this->pairings->choose($pairing, $key, \is_string($echo) ? $echo : '', \is_string($choice) ? $choice : '');

            return new Response(null, Response::HTTP_ACCEPTED);
        });
    }

    /** A photo the phone took, as a multipart part named `file` beside its `scan` id, held for the tab to take. */
    #[Route('/api/scan-pairings/{id}/photos', name: 'api_scan_pairing_photo', requirements: ['id' => Requirement::UUID], defaults: ['_api_respond' => true], methods: ['POST'])]
    public function photo(string $id, Request $request): Response
    {
        $limit = $this->photoLimiter->create(self::budgetOf($id, $request))->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(SpentBudget::secondsUntil($limit), 'Too many photos at once; slow down.');
        }

        return $this->asThePhone($id, $request, function (Uuid $pairing, string $key) use ($request): Response {
            $file = $request->files->get('file');
            ReceivedFile::refuseUnwritten($file);
            $bytes = $file instanceof UploadedFile && $file->isValid() ? (string) file_get_contents($file->getPathname()) : '';
            $this->photos->hold($pairing, $key, $request->request->getString('scan'), $bytes);

            return new Response(null, Response::HTTP_ACCEPTED);
        });
    }

    #[Route('/api/scan-pairings/{id}/realtime-token', name: 'api_scan_pairing_realtime_token', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function realtimeToken(string $id, Request $request): Response
    {
        return $this->asThePhone($id, $request, function (Uuid $pairing, string $key): Response {
            $token = $this->pairings->token($pairing, $key);

            return new JsonResponse(['token' => $token->token, 'expiresAt' => $token->expiresAt->format(\DATE_ATOM)]);
        });
    }

    /**
     * The phone's budget is its pairing's and its key's together: whoever knows the id without the key spends a budget of
     * their own and never the phone's.
     */
    private static function budgetOf(string $id, Request $request): string
    {
        return $id.':'.hash('sha256', (string) $request->headers->get(self::KEY_HEADER, ''));
    }

    /** @param \Closure(Uuid, string): Response $act */
    private function asThePhone(string $id, Request $request, \Closure $act): Response
    {
        $limit = $this->phoneLimiter->create(self::budgetOf($id, $request))->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(SpentBudget::secondsUntil($limit), 'Too many scans at once; slow down.');
        }
        try {
            return $act(Uuid::fromString($id), (string) $request->headers->get(self::KEY_HEADER, ''));
        } catch (ScanPairingRefused $refused) {
            return PairingErrors::refused($refused);
        } catch (\InvalidArgumentException $malformed) {
            return PairingErrors::invalid($malformed->getMessage());
        }
    }
}
