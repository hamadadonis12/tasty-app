<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answer in the language the client asked for.
 *
 * Every message the API returns was English, whatever the phone was set to.
 * The client's Accept-Language now chooses among the languages TastyLife
 * speaks (English, French, Lingala, Swahili, Tshiluba; Kikongo partly);
 * with no header, or none of those, the answer is French - the language most
 * customers in Kinshasa read, and the one every screen has to work in.
 *
 * The chosen language is echoed back in Content-Language, so a client can
 * tell which one it actually got.
 */
final class SetLocale
{
    public const SUPPORTED = ['fr', 'en', 'ln', 'sw', 'lua', 'kg'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = self::apply($request);

        return tap($next($request), fn (Response $r) => $r->headers->set('Content-Language', $locale));
    }

    /**
     * Choose and set the request's language; returns it.
     *
     * Also called by the error renderer (bootstrap/app.php): a request that
     * fails before reaching any route - an address that does not exist, a
     * method not allowed - never runs this middleware, and its error came
     * back in French to an English browser (staging report, finding 11).
     */
    public static function apply(Request $request): string
    {
        $locale = $request->getPreferredLanguage(self::SUPPORTED);

        // getPreferredLanguage falls back to the first supported language
        // when nothing matches, so check the header actually asked for it.
        $asked = strtolower((string) $request->header('Accept-Language', ''));
        if ($locale === null || ! str_contains($asked, $locale)) {
            $locale = (string) config('app.locale', 'fr');
        }

        App::setLocale($locale);

        /*
         * Lingala and Kikongo are only partly translated. A sentence that has
         * no Lingala yet falls back to French - which a Lingala speaker in
         * Kinshasa reads - rather than to English, which is the default
         * fallback because the keys themselves are English.
         */
        app('translator')->setFallback(in_array($locale, ['ln', 'sw', 'lua', 'kg'], true) ? 'fr' : config('app.fallback_locale', 'en'));

        return $locale;
    }
}
