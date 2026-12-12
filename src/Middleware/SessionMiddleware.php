<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

final class SessionMiddleware implements MiddlewareInterface
{
    public function __construct(private Session $session) {}

    public function process(Request $request, Handler $handler): Response
    {
        $server = $request->getServerParams();
        $secure = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off')
            || strtolower($request->getHeaderLine('X-Forwarded-Proto')) === 'https';

        $this->session->start($secure);
        if ($this->session->enforceTimeout($secure)) {
            $this->session->flash('warning', 'Votre session a expiré. Veuillez vous reconnecter.');
        }
        return $handler->handle($request);
    }
}
