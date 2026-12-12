<?php
declare(strict_types=1);

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Slim\Views\Twig;

abstract class BaseController
{
    public function __construct(protected Twig $view) {}

    protected function render(Response $response, string $template, array $data = [], int $status = 200): Response
    {
        return $this->view->render($response->withStatus($status), $template, $data);
    }

    protected function redirect(Response $response, string $to): Response
    {
        return $response->withHeader('Location', $to)->withStatus(302);
    }
}
