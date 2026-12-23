<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\RemoteSwitches;

use AnilcanCakir\MagicStarter\Enums\ClientPlatform;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\ClientContext;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two client headers are untrusted: only an exact, known value is read, and anything else
 * counts as a header that was never sent.
 */
class ClientContextTest extends TestCase
{
    public function test_it_reads_a_known_platform_and_a_whole_build(): void
    {
        $client = $this->client('android', '2147483647');

        $this->assertSame(ClientPlatform::ANDROID, $client->platform);
        $this->assertSame(2147483647, $client->build);
    }

    public function test_missing_headers_are_absent(): void
    {
        $client = ClientContext::fromRequest(Request::create('/'));

        $this->assertNull($client->platform);
        $this->assertNull($client->build);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedPlatforms(): array
    {
        return [
            'empty' => [''],
            'unknown' => ['windows'],
            'another case' => ['iOS'],
            'two values' => ['ios, android'],
        ];
    }

    #[DataProvider('malformedPlatforms')]
    public function test_an_unknown_platform_counts_as_absent(string $platform): void
    {
        $client = $this->client($platform, '10');

        $this->assertNull($client->platform);
        $this->assertSame(10, $client->build);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedBuilds(): array
    {
        return [
            'empty' => [''],
            'zero' => ['0'],
            'negative' => ['-5'],
            'signed' => ['+5'],
            'decimal' => ['1.5'],
            'exponent' => ['1e3'],
            'leading zero' => ['007'],
            'text' => ['latest'],
            'trailing newline' => ["10\n"],
            'above the column' => ['2147483648'],
            'past the integer size' => ['99999999999999999999'],
            'two values' => ['10, 20'],
        ];
    }

    #[DataProvider('malformedBuilds')]
    public function test_a_malformed_build_counts_as_absent(string $build): void
    {
        $client = $this->client('ios', $build);

        $this->assertSame(ClientPlatform::IOS, $client->platform);
        $this->assertNull($client->build);
    }

    public function test_a_header_sent_twice_counts_as_absent(): void
    {
        $request = Request::create('/');
        $request->headers->set('X-Client-Platform', ['ios', 'android']);
        $request->headers->set('X-Client-Build', ['10', '20']);

        $client = ClientContext::fromRequest($request);

        $this->assertNull($client->platform);
        $this->assertNull($client->build);
    }

    private function client(string $platform, string $build): ClientContext
    {
        return ClientContext::fromRequest(Request::create('/', server: [
            'HTTP_X_CLIENT_PLATFORM' => $platform,
            'HTTP_X_CLIENT_BUILD' => $build,
        ]));
    }
}
