<?php

namespace App\Http\Controllers;

use App\Models\OAuthState;
use App\Models\UserConnection;
use App\Services\SpotifyService;
use App\Services\TidalService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    private const USER_COOKIE_NAME = 'user_id';

    public function __construct(
        private SpotifyService $spotify,
        private TidalService $tidal,
    ) {}

    public function status(Request $request)
    {
        $userId = $this->userId($request);

        $spotify = UserConnection::where('user_id', $userId)->where('service', 'spotify')->first();
        $tidal = UserConnection::where('user_id', $userId)->where('service', 'tidal')->first();

        return response()->json([
            'userId' => $userId,
            'spotify' => [
                'connected' => $spotify !== null,
                'displayName' => $spotify?->display_name,
            ],
            'tidal' => [
                'connected' => $tidal !== null,
                'displayName' => $tidal?->display_name,
            ],
        ]);
    }

    public function spotifyLogin(Request $request)
    {
        $userId = $this->userId($request);
        $state = $this->createOAuthState($userId, 'spotify', null, Str::random(32));

        return redirect($this->spotify->getAuthorizationUrl($state))
            ->withCookie($this->userCookie($userId));
    }

    public function spotifyCallback(Request $request)
    {
        $oauthState = $this->validateAndConsumeState((string) $request->query('state'), 'spotify');
        if ($oauthState === null) {
            return response('Invalid or expired OAuth state', 400);
        }

        $this->spotify->handleCallback((string) $request->query('code'), $oauthState->user_id);

        return redirect(config('app.frontend_url').'?spotify=connected')
            ->withCookie($this->userCookie($oauthState->user_id));
    }

    public function tidalLogin(Request $request)
    {
        $userId = $this->userId($request);
        $state = Str::random(32);

        [$url, $codeVerifier] = $this->tidal->getAuthorizationUrl($state);
        $this->createOAuthState($userId, 'tidal', $codeVerifier, $state);

        return redirect($url)->withCookie($this->userCookie($userId));
    }

    public function tidalCallback(Request $request)
    {
        $oauthState = $this->validateAndConsumeState((string) $request->query('state'), 'tidal');
        if ($oauthState === null) {
            return response('Invalid or expired OAuth state', 400);
        }

        if ($oauthState->code_verifier === null || $oauthState->code_verifier === '') {
            return response('Missing PKCE code verifier', 400);
        }

        $this->tidal->handleCallback((string) $request->query('code'), $oauthState->user_id, $oauthState->code_verifier);

        return redirect(config('app.frontend_url').'?tidal=connected')
            ->withCookie($this->userCookie($oauthState->user_id));
    }

    public function disconnect(Request $request, string $service)
    {
        $userId = $this->userId($request);

        UserConnection::where('user_id', $userId)->where('service', $service)->delete();

        return response()->noContent();
    }

    private function userId(Request $request): string
    {
        $existing = $request->cookie(self::USER_COOKIE_NAME);

        return $existing !== null && $existing !== ''
            ? $existing
            : str_replace('-', '', (string) Str::uuid());
    }

    private function userCookie(string $userId)
    {
        return cookie(
            self::USER_COOKIE_NAME,
            $userId,
            525600,
            null,
            null,
            false,
            true,
            false,
            'Lax'
        );
    }

    private function createOAuthState(string $userId, string $service, ?string $codeVerifier, string $state): string
    {
        OAuthState::where('expires_at', '<', now())->delete();

        OAuthState::create([
            'state' => $state,
            'user_id' => $userId,
            'service' => $service,
            'code_verifier' => $codeVerifier,
            'expires_at' => now()->addMinutes(10),
        ]);

        return $state;
    }

    private function validateAndConsumeState(string $state, string $service): ?OAuthState
    {
        $record = OAuthState::where('state', $state)
            ->where('service', $service)
            ->where('expires_at', '>', now())
            ->first();

        if ($record !== null) {
            $record->delete();
        }

        return $record;
    }
}
