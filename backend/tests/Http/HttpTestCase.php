<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use DI\Container;
use DI\ContainerBuilder;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tarot\Config\Env;
use Tarot\Repository\UserRepository;
use Tarot\Structure\User;
use Tarot\Tests\Support\InterleavedPdo;
use Tarot\Utility\Session;

/**
 * Dispatches PSR-7 requests through the real app — api/app.php's middleware,
 * routing, controllers, services and Data layer — against an in-memory SQLite
 * database built from db/schema.sql (the production schema), foreign keys on as in
 * production.
 *
 * Each test is one browser: the session id a request leaves behind goes out with
 * the next one, as the cookie would, and the session itself is stored in the test
 * database by DbSessionHandler, so sign-in, logout and strict-mode id checks run
 * for real. Nothing here touches the developer's database or .env.
 */
abstract class HttpTestCase extends TestCase
{
    protected const string HOST = 'tarotgen.test';

    /**
     * Every setting the app reads, blanked for each test ('' counts as unset) so the
     * developer's shell can't change the outcome: no SMTP, no Turnstile, no OAuth,
     * not production.
     */
    private const array ENV_KEYS = [
        'APP_ENV', 'APP_URL', 'APP_ORIGIN', 'CSP_MODE', 'SMTP_HOST',
        'CLOUDFLARE_TURNSTILE_SITEKEY', 'CLOUDFLARE_TURNSTILE_SECRET',
        'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'GOOGLE_REDIRECT_URI', 'PROTECTED_ADMIN_EMAILS',
    ];

    /**
     * What a value with each documented format must look like: a timestamp in
     * RFC 3339 UTC to the second, as the columns store it, and a full-date.
     */
    private const array FORMATS = [
        'date-time' => '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/',
        'date' => '/^\d{4}-\d{2}-\d{2}$/',
    ];

    protected InterleavedPdo $db;

    private Container $container;

    /** @var App<ContainerInterface|null>|null Built on first use, so a test can set env first. */
    private ?App $app = null;

    /** What the browser's session cookie holds; null before any session exists. */
    private ?string $sessionId = null;

    /**
     * The rate limiters are file-backed in the system temp dir and keyed by client
     * IP, so each test gets its own documentation-range address and can't trip over
     * another test's (or the local dev server's) counters.
     */
    private string $clientIp;

    /** @var array<string,mixed> */
    private array $savedEnv = [];

    private string|false $savedErrorLog = false;

    private string $errorLog;

    /** @var array<string,mixed> openapi.json, read once for assertDocumented(). */
    private static array $spec = [];

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            $_ENV[$key] = '';
        }

        // Expected failures (Slim's error logging, the mailer reporting that SMTP is
        // unconfigured) would otherwise print to the test output.
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'tarot-http-log');
        $this->savedErrorLog = ini_set('error_log', $this->errorLog);

        $this->db = new InterleavedPdo('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/db/schema.sql'));
        $this->db->exec('PRAGMA foreign_keys = ON');

        $builder = new ContainerBuilder();
        $builder->useAutowiring(true);
        $builder->addDefinitions(dirname(__DIR__, 2) . '/api/dependencies.php');
        $builder->addDefinitions([PDO::class => $this->db]);
        $this->container = $builder->build();

        // app.php does this too; doing it here as well means a session started
        // before the first request (signInAs) can never reach the real database.
        $db = $this->db;
        Session::useDatabase(static fn(): PDO => $db);

        $this->fromAnotherAddress();
        // These count by account or by reading, and every test makes the same few.
        foreach (['user_login_account', 'account_password', 'reading_unlock_address', 'reading_unlock_reading'] as $limiter) {
            @unlink(sys_get_temp_dir() . "/tarot_rl_{$limiter}.json");
        }
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];

        foreach ($this->savedEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }

        ini_set('error_log', $this->savedErrorLog === false ? '' : $this->savedErrorLog);
        @unlink($this->errorLog);
    }

    /** Send the requests from now on from another address: a /64 of its own, which is what the limiters count an IPv6 client by. */
    protected function fromAnotherAddress(): void
    {
        $this->clientIp = '2001:db8:' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2)) . '::1';
    }

    /** Set an env value the app reads; applies from the next request on. */
    protected function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        $this->app = null;
    }

    /**
     * A service from the app's container (wired to the test database).
     *
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    protected function service(string $id): object
    {
        return $this->container->get($id);
    }

    /**
     * Put a stand-in in the container (an object that talks to the outside world,
     * like Google or SMTP). Applies from the next request on; set it before anything
     * that depends on it is first resolved, since resolved services are cached.
     */
    protected function replaceService(string $id, object $instance): void
    {
        $this->container->set($id, $instance);
        $this->app = null;
    }

    /**
     * @param array<string,mixed>|null $json  Sent as the JSON request body.
     * @param array<string,string>     $headers
     */
    protected function request(string $method, string $path, ?array $json = null, array $headers = []): ResponseInterface
    {
        // An empty array is sent as the empty object a client sends, not as [].
        return match (true) {
            $json === null => $this->send($method, $path, null, $headers),
            $json === []   => $this->send($method, $path, ['application/json', '{}'], $headers),
            default        => $this->send($method, $path, ['application/json', json_encode($json, JSON_THROW_ON_ERROR)], $headers),
        };
    }

    /**
     * Send a raw JSON body as it is, well-formed or not.
     *
     * @param array<string,string> $headers
     */
    protected function sendRawJson(string $method, string $path, string $body, array $headers = []): ResponseInterface
    {
        return $this->send($method, $path, ['application/json', $body], $headers);
    }

    /**
     * POST form-encoded fields, as the site's New Draw form does (URLSearchParams).
     *
     * @param array<string,mixed>  $fields
     * @param array<string,string> $headers
     */
    protected function postForm(string $path, array $fields, array $headers = []): ResponseInterface
    {
        return $this->send('POST', $path, ['application/x-www-form-urlencoded', http_build_query($fields)], $headers);
    }

    /**
     * POST multipart fields, as a FormData does. PHP reads those into $_POST
     * itself, so the request arrives with its fields parsed and no raw body.
     *
     * @param array<string,mixed> $fields
     */
    protected function postMultipart(string $path, array $fields): ResponseInterface
    {
        return $this->send('POST', $path, ['multipart/form-data; boundary=fields', ''], [], $fields);
    }

    /**
     * @param array{string,string}|null $body   Content type and the encoded body.
     * @param array<string,string>      $headers
     * @param array<string,mixed>|null  $parsed The fields PHP has already read from the body.
     */
    private function send(string $method, string $path, ?array $body, array $headers, ?array $parsed = null): ResponseInterface
    {
        $request = new DecoratedServerRequestFactory(new ServerRequestFactory())
            ->createServerRequest($method, 'https://' . self::HOST . '/api' . $path, ['REMOTE_ADDR' => $this->clientIp])
            ->withHeader('Host', self::HOST)
            ->withHeader('Accept', 'application/json');

        if ($body !== null) {
            $request = $request
                ->withHeader('Content-Type', $body[0])
                ->withBody(new StreamFactory()->createStream($body[1]));
        }

        if ($parsed !== null) {
            $request = $request->withParsedBody($parsed);
        }

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        session_id($this->sessionId ?? '');

        try {
            return $this->app()->handle($request);
        } finally {
            $this->endRequest();
        }
    }

    /** @param array<string,string> $headers */
    protected function get(string $path, array $headers = []): ResponseInterface
    {
        return $this->request('GET', $path, null, $headers);
    }

    /**
     * @param array<string,mixed>  $json
     * @param array<string,string> $headers
     */
    protected function post(string $path, array $json = [], array $headers = []): ResponseInterface
    {
        return $this->request('POST', $path, $json, $headers);
    }

    /**
     * Assert the status (showing the body when it differs) and return the decoded
     * JSON body.
     *
     * @return array<mixed>
     */
    protected function assertJsonResponse(int $status, ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        $this->assertSame($status, $response->getStatusCode(), "Unexpected status; body: {$body}");
        $this->assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    /**
     * Assert the status (showing the body when it differs) of an error and that
     * it is RFC 9457 problem details, sent as application/problem+json and
     * matching $schema in the committed openapi.json (ProblemDetails, or one
     * that extends it). Returns the problem's detail, the message a user reads.
     */
    protected function assertProblem(int $status, ResponseInterface $response, string $schema = 'ProblemDetails'): string
    {
        $problem = $this->problemBody($status, $response);

        $problems = $this->schemaProblems(['$ref' => "#/components/schemas/{$schema}"], $problem);
        $this->assertSame([], $problems, "The problem doesn't match {$schema}: " . implode('; ', $problems));

        $this->assertIsString($problem['detail']);
        return $problem['detail'];
    }

    /**
     * Like assertProblem(), checked against what the committed openapi.json
     * documents for this operation's $status: the problem content it declares.
     */
    protected function assertDocumentedProblem(string $method, string $path, int $status, ResponseInterface $response): string
    {
        $content = self::spec()['paths'][$path][$method]['responses'][(string) $status]['content'] ?? [];
        $this->assertIsArray($content, "{$method} {$path} documents no {$status}");
        $this->assertSame(['application/problem+json'], array_keys($content), "{$method} {$path} {$status} isn't documented as problem details");

        $ref = $content['application/problem+json']['schema']['$ref'] ?? '';
        $this->assertIsString($ref);
        return $this->assertProblem($status, $response, basename($ref));
    }

    /**
     * The fields a failed validation (422) refused: each message, keyed by
     * the field's location (`body.email`, `query.limit`).
     *
     * @return array<string,string>
     */
    protected function problemErrors(ResponseInterface $response): array
    {
        $errors = [];
        foreach ($this->problemBody(422, $response)['errors'] ?? [] as $error) {
            $this->assertIsArray($error);
            $errors[(string) $error['location']] = (string) $error['message'];
        }
        return $errors;
    }

    /**
     * The decoded problem body, after checking its status, content type and the
     * members every problem has: for a problem's own members (`reading_id`).
     *
     * @return array<mixed>
     */
    protected function problemBody(int $status, ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        $this->assertSame($status, $response->getStatusCode(), "Unexpected status; body: {$body}");
        $this->assertStringStartsWith('application/problem+json', $response->getHeaderLine('Content-Type'));

        $problem = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($problem);
        $this->assertSame('about:blank', $problem['type'] ?? null);
        $this->assertSame($response->getReasonPhrase(), $problem['title'] ?? null);
        $this->assertSame($status, $problem['status'] ?? null);
        return $problem;
    }

    /**
     * Read the test database directly, to check what a request stored.
     *
     * @return list<array<string,mixed>>
     */
    protected function rows(string $sql): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute();
        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Let another request in at the worst moment of the next one: after it has
     * read what it decides on, before its first write to $table (or the
     * transaction around that write). $otherRequest works on the database, by
     * SQL or through a service; it can't send a request of its own.
     *
     * @param \Closure(): void $otherRequest
     */
    protected function interleave(string $table, \Closure $otherRequest): void
    {
        $this->db->beforeNextWriteTo($table, $otherRequest);
    }

    protected function assertInterleaved(): void
    {
        $this->assertTrue($this->db->interleaved(), 'The other request never got its turn.');
    }

    protected function rowCount(string $table): int
    {
        return count($this->rows("SELECT 1 FROM {$table}"));
    }

    /** A user with a placeholder hash: it can't sign in by password, only via signInAs(). */
    protected function createUser(string $email, bool $admin = false, bool $active = true): User
    {
        $users = $this->service(UserRepository::class);
        $local = strstr($email, '@', true);
        $user = $users->create($email, $local === false ? $email : $local);
        $users->updatePasswordHash($user->user_id, 'not-a-password-hash');

        if ($active) {
            $users->activate($user->user_id);
        }
        if ($admin) {
            $users->setAdmin($user->user_id, true);
        }

        $fresh = $users->findById($user->user_id);
        $this->assertNotNull($fresh);
        return $fresh;
    }

    /**
     * Leave the browser signed in as $userId, as a successful login would; or
     * ($justNow false) as one from longer ago, which has to confirm who it is
     * before giving the account another way in.
     */
    protected function signInAs(int $userId, bool $justNow = true): void
    {
        session_id($this->sessionId ?? '');
        Session::start();
        Session::regenerate();
        $_SESSION['user_id'] = $userId;
        if ($justNow) {
            Session::confirmIdentity();
        } else {
            $_SESSION['confirmed_at'] = time() - 601;
        }
        $this->endRequest();
    }

    /** The session id the browser's cookie holds, if any. */
    protected function sessionCookie(): ?string
    {
        return $this->sessionId;
    }

    /** Send $sessionId as the cookie from now on (null: a browser with no cookie). */
    protected function useSessionCookie(?string $sessionId): void
    {
        $this->sessionId = $sessionId;
    }

    /**
     * The payload matches what the committed openapi.json documents for this
     * response: a schema $ref (one of them, for a oneOf), an array of one, an
     * allOf, or an inline object — nested schemas included.
     *
     * @param array<mixed> $payload
     */
    protected function assertDocumented(string $method, string $path, int $status, array $payload): void
    {
        $schema = self::spec()['paths'][$path][$method]['responses'][(string) $status]['content']['application/json']['schema'] ?? null;
        $this->assertIsArray($schema, "{$method} {$path} documents no JSON body for {$status}");

        $problems = [];
        foreach ($schema['oneOf'] ?? [$schema] as $candidate) {
            $found = $this->schemaProblems($candidate, $payload);
            if ($found === []) {
                $this->addToAssertionCount(1);
                return;
            }
            $problems[] = ($candidate['$ref'] ?? 'inline schema') . ': ' . implode('; ', $found);
        }
        $this->fail("{$method} {$path} {$status} doesn't match its documented schema —\n" . implode("\n", $problems));
    }

    /**
     * Everything that makes $payload differ from $schema: a required property
     * missing, an undocumented one present, a timestamp or date not in its
     * documented format, or a nested schema that doesn't match.
     *
     * @param array<mixed> $schema
     * @param array<mixed> $payload
     * @return list<string>
     */
    private function schemaProblems(array $schema, array $payload): array
    {
        if (isset($schema['$ref'])) {
            $ref = (string) $schema['$ref'];
            $schema = self::spec()['components']['schemas'][basename($ref)] ?? null;
            if (!is_array($schema)) {
                return ["no schema {$ref}"];
            }
        }

        if (isset($schema['allOf'])) {
            // Every member applies at once, so check against them merged: alone,
            // each would call the others' fields undocumented.
            $merged = ['properties' => [], 'required' => []];
            foreach ($schema['allOf'] as $member) {
                if (isset($member['$ref'])) {
                    $ref = (string) $member['$ref'];
                    $member = self::spec()['components']['schemas'][basename($ref)] ?? null;
                    if (!is_array($member)) {
                        return ["no schema {$ref}"];
                    }
                }
                $merged['properties'] += $member['properties'] ?? [];
                $merged['required'] = [...$merged['required'], ...$member['required'] ?? []];
            }
            $schema = $merged;
        }

        if (($schema['type'] ?? null) === 'array') {
            if (!array_is_list($payload)) {
                return ['an object where a list is documented'];
            }
            $problems = [];
            foreach ($payload as $i => $item) {
                foreach ($this->schemaProblems($schema['items'] ?? [], is_array($item) ? $item : []) as $problem) {
                    $problems[] = "[{$i}].{$problem}";
                }
            }
            return $problems;
        }

        $properties = $schema['properties'] ?? [];
        $problems = [];
        foreach (array_diff($schema['required'] ?? [], array_keys($payload)) as $missing) {
            $problems[] = "missing {$missing}";
        }
        foreach (array_diff(array_keys($payload), array_keys($properties)) as $extra) {
            $problems[] = "undocumented {$extra}";
        }
        foreach ($properties as $property => $definition) {
            $pattern = self::FORMATS[$definition['format'] ?? ''] ?? null;
            $value = $payload[$property] ?? null;
            if ($pattern !== null && is_string($value) && preg_match($pattern, $value) !== 1) {
                $problems[] = "{$property} '{$value}' is not a {$definition['format']}";
            }
            $nested = isset($definition['$ref']) || isset($definition['items']['$ref']);
            if (!$nested || !is_array($payload[$property] ?? null)) {
                continue;
            }
            foreach ($this->schemaProblems($definition, $payload[$property]) as $problem) {
                $problems[] = "{$property}.{$problem}";
            }
        }
        return $problems;
    }

    /** @return array<string,mixed> */
    private static function spec(): array
    {
        if (self::$spec === []) {
            $spec = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
            self::$spec = is_array($spec) ? $spec : [];
        }
        return self::$spec;
    }

    /**
     * The app, built as index.php builds it: in production when APP_ENV says so
     * (setEnv()).
     *
     * @return App<ContainerInterface|null>
     */
    private function app(): App
    {
        return $this->app ??= (require dirname(__DIR__, 2) . '/api/app.php')($this->container, Env::isProduction());
    }

    /**
     * Every route the app answers, as "METHOD /path" without the optional trailing slash.
     *
     * @return list<string>
     */
    protected function appRoutes(): array
    {
        $routes = [];
        foreach ($this->app()->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $routes[] = $method . ' ' . str_replace('[/]', '', $route->getPattern());
            }
        }

        return $routes;
    }

    /**
     * What PHP does when a request ends: write and close the session. The browser
     * keeps whatever id it ended on (a login or logout regenerates it).
     */
    private function endRequest(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $id = session_id();
            $this->sessionId = $id === false || $id === '' ? null : $id;
            session_write_close();
        }
        $_SESSION = [];
    }
}
