<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two rules of the site's Apache configuration, read as text and tried as patterns: which
 * requests are logged without their query and referring page, and which files in the
 * uploads' folder are never run. Apache itself isn't started here.
 */
#[CoversNothing]
final class ApacheVhostTest extends TestCase
{
    #[DataProvider('requests')]
    public function testARequestWithASecretInItsAddressIsLoggedWithoutIt(string $query, string $referer, bool $secret): void
    {
        $vhost = self::vhost();
        $found = preg_match('#SetEnvIfExpr "%\{QUERY_STRING\} =~ /(.+?)/ \|\| %\{HTTP_REFERER\} =~ /(.+?)/" secretlink\n#', $vhost, $rule);
        $this->assertSame(1, $found, 'deploy/apache-vhost.conf has no rule for the addresses that carry a secret.');

        $this->assertSame($secret, preg_match("~{$rule[1]}~", $query) === 1 || preg_match("~{$rule[2]}~", $referer) === 1);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function requests(): iterable
    {
        yield 'an activation link' => ['token=abc123', '', true];
        yield 'a reset link with more in it' => ['utm=mail&token=abc123', '', true];
        yield 'the way back from Google' => ['state=s&code=4%2Fabc', '', true];
        yield 'a file the activation page fetches' => ['', 'https://tarotgen.test/activate?token=abc123', true];
        yield 'a page of a list' => ['page=2&decode=1&tokens=3', 'https://tarotgen.test/decks?page=1', false];
        yield 'a plain page' => ['', '', false];
    }

    public function testEachRequestIsLoggedOnceWithItsQueryOnlyWhenNothingInItIsSecret(): void
    {
        $vhost = self::vhost();

        $this->assertSame(1, preg_match('~LogFormat "(.+)" secretlink\n~', $vhost, $format));
        // The whole request line, its query and the referring page.
        foreach (['%r', '%q', 'Referer'] as $address) {
            $this->assertStringNotContainsString($address, $format[1]);
        }
        preg_match_all('~^\s*CustomLog \S+ (.+)$~m', $vhost, $logs);
        $this->assertSame(['combined env=!secretlink', 'secretlink env=secretlink'], $logs[1]);
    }

    public function testNothingPhpRunsIsServedFromTheImages(): void
    {
        $found = preg_match('~<Directory "__WEB_ROOT__/public/assets">.*?<FilesMatch "(.+?)">\s+Require all denied~s', self::vhost(), $rule);
        $this->assertSame(1, $found);

        foreach (['a.php', 'a.phtml', 'a.phar', 'a.png.php'] as $file) {
            $this->assertMatchesRegularExpression("~{$rule[1]}~", $file);
        }
        foreach (['a.png', 'a.webp', 'a.php.png'] as $file) {
            $this->assertDoesNotMatchRegularExpression("~{$rule[1]}~", $file);
        }
    }

    private static function vhost(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../../deploy/apache-vhost.conf');
    }
}
