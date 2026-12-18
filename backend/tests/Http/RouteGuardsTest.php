<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Who may call each route. A route named in neither list below is an admin's: it
 * must refuse a stranger and an ordinary account, so one added without its guard
 * fails here until it is listed on purpose.
 */
#[CoversNothing]
final class RouteGuardsTest extends HttpTestCase
{
    /** Anyone's, signed in or not; what a reading shows depends on whose it is. */
    private const array PUBLIC_ROUTES = [
        'GET /auth/google',
        'GET /auth/google/callback',
        'GET /auth/me',
        'GET /config',
        'GET /deck-systems',
        'GET /deck-systems/{id}',
        'GET /decks/{deck_id}/cards',
        'GET /decks[/{deck_id}]',
        'GET /docs',
        'GET /openapi.json',
        'GET /readings/{reading_id}',
        'GET /spreads[/{spread_id}]',
        'POST /auth/activate',
        'POST /auth/forgot-password',
        'POST /auth/login',
        'POST /auth/logout',
        'POST /auth/passkeys/login',
        'POST /auth/passkeys/login/options',
        'POST /auth/register',
        'POST /auth/reset-password',
        'POST /card-reports',
        'POST /contacts',
        'POST /deck-systems',
        'POST /decks',
        'POST /plugin/draw-keys/authorize',
        'POST /plugin/draw-keys/token',
        'POST /plugin/token',
        'POST /readings',
        'POST /readings/generate',
        'POST /readings/{reading_id}/draw',
        'POST /readings/{reading_id}/finalize',
        'POST /readings/{reading_id}/unlock',
        'POST /spreads',
        'PUT /readings/{reading_id}/placement',
    ];

    /** Any signed-in account's, over its own things alone. */
    private const array ACCOUNT_ROUTES = [
        'DELETE /account',
        'DELETE /account/favorite-decks/{deck_id}',
        'DELETE /account/favorites/{spread_type}/{spread_id}',
        'DELETE /account/readings/{reading_id}',
        'DELETE /account/spreads/{user_spread_id}',
        'DELETE /account/tokens/{id}',
        'DELETE /auth/passkeys/{id}',
        'GET /account/card-frequency',
        'GET /account/daily-cards',
        'GET /account/favorite-decks',
        'GET /account/favorites',
        'GET /account/reading-spreads',
        'GET /account/readings',
        'GET /account/readings/export',
        'GET /account/spreads',
        'GET /account/tags',
        'GET /account/tokens',
        'GET /auth/passkeys',
        'PATCH /account',
        'PATCH /account/readings/{reading_id}',
        'PATCH /auth/passkeys/password-login',
        'PATCH /auth/passkeys/{id}',
        'POST /account/change-password',
        'POST /account/confirm-identity',
        'POST /account/daily-cards',
        'POST /account/favorite-decks',
        'POST /account/favorites',
        'POST /account/sessions/end-others',
        'POST /account/spreads',
        'POST /account/spreads/{user_spread_id}/submit',
        'POST /auth/google/unlink',
        'POST /auth/passkeys/register',
        'POST /auth/passkeys/register/options',
        'POST /plugin/authorize',
        'POST /spreads/{spread_id}/copy',
        'PUT /account/spreads/{user_spread_id}',
    ];

    public function testEveryRouteButThePublicOnesRefusesAStranger(): void
    {
        foreach (array_diff($this->appRoutes(), self::PUBLIC_ROUTES) as $route) {
            $this->assertSame(401, $this->statusOf($route), $route);
        }
    }

    public function testEveryOtherRouteButAnAccountsOwnRefusesAnOrdinaryAccount(): void
    {
        $this->signInAs($this->createUser('reader@example.test')->user_id);

        foreach (array_diff($this->appRoutes(), self::PUBLIC_ROUTES, self::ACCOUNT_ROUTES) as $route) {
            $this->assertSame(403, $this->statusOf($route), $route);
        }
    }

    public function testTheListsNameRoutesThatExist(): void
    {
        $this->assertSame([], array_values(array_diff([...self::PUBLIC_ROUTES, ...self::ACCOUNT_ROUTES], $this->appRoutes())));
    }

    /** The status a call to a route gets, with every id in its path 1. */
    private function statusOf(string $route): int
    {
        [$method, $path] = explode(' ', $route, 2);
        $path = (string) preg_replace('/\{[^}]+\}/', '1', str_replace(['[', ']'], '', $path));

        return $this->request($method, $path, $method === 'GET' ? null : [])->getStatusCode();
    }
}
