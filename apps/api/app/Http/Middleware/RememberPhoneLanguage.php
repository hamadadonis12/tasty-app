<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\DeviceToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Keeps each phone's push language in step with the language the app is
 * showing (tracker N-10).
 *
 * The rule (apps/api/lang/README.md): the API answers in the language each
 * request asks for; it keeps no language setting per person. A push has no
 * request to answer, so the language of the phone it goes to is remembered
 * on that phone's device record - the language of the phone's latest request,
 * not a preference the person set somewhere. It used to be captured only
 * when the phone registered, so someone who switched the app to English kept
 * getting French notifications until they signed in again.
 *
 * Only for signed-in app requests that name a language we speak, and only
 * when it changed (remembered in the cache), so this costs nothing on most
 * requests.
 */
final class RememberPhoneLanguage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $this->remember($request);
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }

    private function remember(Request $request): void
    {
        $app = match (true) {
            $request->is('api/v1/customer/*') => 'customer',
            $request->is('api/v1/driver/*') => 'driver',
            default => null,
        };

        $guard = Auth::guard('sanctum');
        $asked = strtolower((string) $request->header('Accept-Language', ''));
        $locale = App::getLocale();

        // Only a language the phone actually asked for, not the French the
        // API falls back to when it asked for none.
        if ($app === null || ! $guard->hasUser() || $asked === '' || ! str_contains($asked, $locale)) {
            return;
        }

        $user = $guard->user();
        $token = $user?->currentAccessToken();
        $installId = $token instanceof PersonalAccessToken ? self::installIdFrom((string) $token->getAttribute('name')) : null;
        $key = "phone-language:{$app}:".$user?->getAuthIdentifier().':'.($installId ?? '*');

        if (Cache::get($key) === $locale) {
            return;
        }

        $phones = DeviceToken::query()->where('user_id', $user?->getAuthIdentifier())->where('app', $app);

        if ($installId !== null) {
            $phones->where('install_id', $installId);
        } elseif ((clone $phones)->count() !== 1) {
            // Several phones and no way to tell which one this is: each keeps
            // the language it registered with.
            Cache::put($key, $locale, now()->addDay());

            return;
        }

        $phones->where('locale', '!=', $locale)->update(['locale' => $locale, 'updated_at' => now()]);
        Cache::put($key, $locale, now()->addDay());
    }

    /** Sign-in tokens from the apps are named "<app>:<install id>". */
    private static function installIdFrom(string $tokenName): ?string
    {
        $pos = strrpos($tokenName, ':');
        $id = $pos === false ? '' : substr($tokenName, $pos + 1);

        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) === 1 ? $id : null;
    }
}
