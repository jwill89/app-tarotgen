<?php

/**
 * Router for PHP's built-in server under the attack on the API
 * (playwright.api.config.ts): the API alone, built as public/api/index.php builds it,
 * except that the decks' images are the run's own, in its data directory. The attack
 * turns decks on and has their images made as an admin, which would otherwise write
 * among the real scans in public/assets.
 */

declare(strict_types=1);

use DI\ContainerBuilder;
use Tarot\Config\Env;
use Tarot\Config\Paths;
use Tarot\Service\CardImageService;
use Tarot\Utility\AfterResponse;
use Tarot\Utility\Session;

// Without it the app would open the local database, for the attack to write over.
if (getenv('TAROT_DATA_DIR') === false) {
    http_response_code(500);
    exit('TAROT_DATA_DIR is not set: start this through attack-server.ts.');
}

// A warning is a fault in the code that raised it, which an answer would otherwise hide.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false; // silenced with @
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$backend = dirname(__DIR__, 3) . '/backend';
require_once $backend . '/vendor/autoload.php';

date_default_timezone_set('UTC');

// The headers .htaccess sets on every answer.
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

Env::load(Paths::envFile());

$session_cookie = Session::cookieSettings(isProduction: false);
session_name($session_cookie['name']);
session_set_cookie_params($session_cookie['params']);

$container = new ContainerBuilder()
    ->useAutowiring(true)
    ->addDefinitions($backend . '/api/dependencies.php')
    ->addDefinitions([CardImageService::class => new CardImageService(Paths::dataDir() . '/decks')])
    ->build();
(require $backend . '/api/app.php')($container, false)->run();

$container->get(AfterResponse::class)->run();

return true;
