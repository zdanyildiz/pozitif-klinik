<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Role-based authorization middleware.
 *
 * Must run after TenantMiddleware so `jwt_payload` is populated on the request.
 */
class RoleMiddleware implements MiddlewareInterface
{
    /**
     * @var array<int, string>
     */
    private array $allowedRoles;

    /**
     * @param array<int, string> $allowedRoles
     */
    public function __construct(array $allowedRoles = ['admin', 'doctor'])
    {
        $this->allowedRoles = $allowedRoles;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $payload = $request->getAttribute('jwt_payload');
        $role = is_object($payload) ? (string) ($payload->role ?? '') : '';

        if ($role === '' || !in_array($role, $this->allowedRoles, true)) {
            $response = new Response();
            $response->getBody()->write(json_encode([
                'status' => false,
                'message' => 'Bu işlem için yetkiniz yok',
                'data' => null
            ], JSON_UNESCAPED_UNICODE));

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(403);
        }

        return $handler->handle($request);
    }
}
