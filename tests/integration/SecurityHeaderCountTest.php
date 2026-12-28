<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * #2722: the local Apache must send each security header one time, as
 * production does. PHP and .htaccess both set these headers. Run inside the
 * app container.
 */
#[Group('integration')]
#[Group('security')]
final class SecurityHeaderCountTest extends TestCase
{
    private const BASE = 'http://localhost';

    private const REBUILD_HINT = 'Rebuild the app container: docker compose up -d --build app';

    /** The values in the root .htaccess, which production sends. */
    private const EXPECTED_HEADERS = [
        'x-frame-options' => 'SAMEORIGIN',
        'x-content-type-options' => 'nosniff',
        'referrer-policy' => 'strict-origin-when-cross-origin',
        'permissions-policy' => 'geolocation=(self), camera=(), microphone=(), payment=()',
    ];

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function pathProvider(): array
    {
        return [
            'home page' => ['/', 200],
            'join page' => ['/usersc/join.php', 200],
            'static file' => ['/robots.txt', 200],
            'missing page' => ['/no-such-page-2722', 404],
        ];
    }

    #[DataProvider('pathProvider')]
    public function testEachSecurityHeaderIsSentOneTime(string $path, int $expectedStatus): void
    {
        $ch = curl_init(self::BASE . $path);
        $this->assertNotFalse($ch, 'curl_init() failed');

        /** @var array<string, list<string>> $headers */
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))][] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);

        $this->assertIsString(curl_exec($ch), "Request to {$path} failed: " . curl_error($ch));
        $this->assertSame($expectedStatus, curl_getinfo($ch, CURLINFO_RESPONSE_CODE), "Status for {$path}");

        foreach (self::EXPECTED_HEADERS as $name => $value) {
            $this->assertSame([$value], $headers[$name] ?? [], "{$name} on {$path}. " . self::REBUILD_HINT);
        }
    }
}
