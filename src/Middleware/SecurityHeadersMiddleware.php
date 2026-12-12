<?php
declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

/**
 * En-têtes de sécurité sur toutes les réponses (erreurs comprises) et redirection HTTPS facultative.
 * Un en-tête déjà posé par un controller (ex. CSP « sandbox » des justificatifs) n'est jamais écrasé.
 */
final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    // Scripts : uniquement nos fichiers (aucun script inline, aucun CDN). Styles : « unsafe-inline » conservé
    // pour les attributs style="" (largeurs) ; il n'ouvre pas l'exécution de code.
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        . "font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    public function __construct(private bool $forceHttps = false) {}

    public static function isSecure(Request $request): bool
    {
        $https = $request->getServerParams()['HTTPS'] ?? '';
        return ($https !== '' && strtolower((string)$https) !== 'off')
            || strtolower($request->getHeaderLine('X-Forwarded-Proto')) === 'https';
    }

    public function process(Request $request, Handler $handler): Response
    {
        $secure = self::isSecure($request);

        if ($this->forceHttps && !$secure) {
            $host = $request->getHeaderLine('Host');
            if (preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) {          // Host forgé : pas de redirection ouverte
                $uri = $request->getUri();
                $to = 'https://' . preg_replace('/:\d+$/', '', $host) . $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '');
                $safe = in_array($request->getMethod(), ['GET', 'HEAD'], true);
                return (new SlimResponse($safe ? 301 : 308))->withHeader('Location', $to);   // 308 : garde la méthode POST
            }
        }

        $response = $handler->handle($request);

        $defaults = [
            'X-Content-Type-Options'       => 'nosniff',
            'X-Frame-Options'              => 'DENY',
            'Referrer-Policy'              => 'same-origin',
            'Permissions-Policy'           => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Cross-Origin-Opener-Policy'   => 'same-origin',
            'Content-Security-Policy'      => self::CSP,
            // Pages applicatives (données financières) : jamais conservées par un cache ou le bouton « précédent » après déconnexion.
            'Cache-Control'                => 'no-store',
        ];
        if ($secure) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000';
        }
        foreach ($defaults as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $value);
            }
        }
        return $response;
    }
}
