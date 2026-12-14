<?php

namespace Tests\Feature;

use App\Http\Middleware\{AuthenticateIntake, AuthenticateParticipantGateway, CrmAuthenticated};
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RouteBoundaryTest extends TestCase
{
    public function test_all_private_api_routes_reject_anonymous_unsigned_requests(): void
    {
        config([
            'intake.enabled' => true, 'intake.key' => bin2hex(random_bytes(32)), 'intake.exhibition_id' => 1,
            'authorization.enabled' => true, 'participant_portal.enabled' => true, 'b2b.enabled' => true,
        ]);
        $public = [
            'GET api/session', 'POST api/login', 'POST api/password/forgot', 'POST api/password/reset',
            'GET api/public/floorplans', 'GET api/public/floorplans/{plan}/background',
        ];

        foreach (Route::getRoutes() as $route) {
            if (!str_starts_with($route->uri(), 'api/')) continue;
            $method = $route->methods()[0];
            $key = $method.' '.$route->uri();
            if (in_array($key, $public, true)) continue;
            $guard = match (true) {
                str_starts_with($route->uri(), 'api/internal/intake/') => AuthenticateIntake::class,
                str_starts_with($route->uri(), 'api/internal/participant-portal/') => AuthenticateParticipantGateway::class,
                default => CrmAuthenticated::class,
            };
            $this->assertContains($guard, $route->gatherMiddleware(), $key);
            $this->assertTrue(method_exists($route->getControllerClass(), $route->getActionMethod()), $key);
            $url = preg_replace_callback('/\{(\w+)\??\}/', function ($match) use ($route) {
                $pattern = $route->wheres[$match[1]] ?? null;
                if (!$pattern || preg_match('~^(?:'.$pattern.')$~D', '1')) return '1';
                if (str_contains($pattern, '{8}')) return '01943900-ea1d-7655-ae73-663438c5cb56';
                return explode('|', $pattern)[0];
            }, $route->uri());
            $response = $this->json($method, '/'.$url);
            $this->assertSame(401, $response->getStatusCode(), $key);
        }
    }
}
