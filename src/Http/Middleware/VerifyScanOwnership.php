<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Phoenixpev\Anagnosis\Contracts\WorkspaceStore;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prevents IDOR across authenticated users, multi-tenant owners, and Tier 1 session guests.
 */
final class VerifyScanOwnership
{
    public function __construct(
        private readonly WorkspaceStore $workspaceStore,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $rawScan = $request->route('scan');
        $scanId = is_string($rawScan) ? trim($rawScan) : '';

        if ($scanId === '') {
            return response()->json([
                'code' => 'scan_not_found',
                'message' => (string) __('anagnosis::ocr.errors.scan_not_found'),
            ], 404);
        }

        $meta = $this->workspaceStore->getMeta($scanId);

        if ($meta === null) {
            return response()->json([
                'code' => 'scan_not_found',
                'message' => (string) __('anagnosis::ocr.errors.scan_not_found'),
            ], 404);
        }

        if (! $this->isAuthorized($request, $meta)) {
            return response()->json([
                'code' => 'forbidden',
                'message' => (string) __('anagnosis::ocr.errors.forbidden'),
            ], 403);
        }

        $request->attributes->set('ocr_scan_meta', $meta);

        return $next($request);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function isAuthorized(Request $request, array $meta): bool
    {
        $ownerId = $meta['ownerId'] ?? null;
        $ownerType = $meta['ownerType'] ?? null;
        $sessionId = $meta['sessionId'] ?? null;

        $hasOwner = (is_string($ownerId) && $ownerId !== '') || is_int($ownerId);
        $hasSession = is_string($sessionId) && $sessionId !== '';

        $user = $request->user();

        if ($hasOwner) {
            if ($user === null) {
                return false;
            }

            $expectedId = (string) $ownerId;
            $expectedType = is_string($ownerType) && $ownerType !== '' ? $ownerType : null;

            if ($this->matchesAuthenticatedUser($user, $expectedId, $expectedType)) {
                return true;
            }

            $resolver = config('ocr.templates.owner_resolver');
            if (is_callable($resolver)) {
                $resolvedOwner = $resolver($user);
                if ($resolvedOwner instanceof Model) {
                    $resolvedKey = $resolvedOwner->getKey();
                    if (
                        (is_string($resolvedKey) || is_int($resolvedKey))
                        && hash_equals($expectedId, (string) $resolvedKey)
                        && ($expectedType === null || hash_equals($expectedType, $resolvedOwner->getMorphClass()))
                    ) {
                        return true;
                    }
                }
            }

            return false;
        }

        if ($hasSession) {
            if (! $request->hasSession()) {
                return false;
            }

            return hash_equals($sessionId, $request->session()->getId());
        }

        return false;
    }

    private function matchesAuthenticatedUser(Authenticatable $user, string $expectedId, ?string $expectedType): bool
    {
        $userIdentifier = $user->getAuthIdentifier();

        return (is_string($userIdentifier) || is_int($userIdentifier))
            && hash_equals($expectedId, (string) $userIdentifier)
            && ($expectedType === null || ! ($user instanceof Model) || hash_equals($expectedType, $user->getMorphClass()));
    }
}
