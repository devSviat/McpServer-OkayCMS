<?php

namespace Modules\Sviat\McpServer;

use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Entities\BlogEntity;
use Okay\Core\Translit;
use Okay\Modules\Sviat\McpServer\Helpers\McpImageStore;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ImagePayload;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Завантаження й перевірка вмісту без мережі й бази: $fetch підмінено; store() — лише зі стабом сутності в тимчасовій теці. */
class ImageStoreTest extends TestCase
{
    public const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    public const string WEBP = 'UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==';
    public const string GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private int $fetches = 0;

    /**
     * @param array{status:int, location:?string, body:string}|null $response
     * @param array<string, list<string>> $hosts
     */
    private function store(?array $response = null, array $hosts = ['cdn.example.com' => ['93.184.216.34']]): McpImageStore
    {
        $fetch = function (string $url, string $ip) use ($response): array {
            $this->fetches++;

            return $response ?? ['status' => 200, 'location' => null, 'body' => base64_decode(self::PNG)];
        };

        return new McpImageStore(
            $this->createStub(Config::class),
            $this->createStub(EntityFactory::class),
            new Translit(),
            new ImageUrlValidator(static fn(string $host): ?array => $hosts[$host] ?? null),
            new NullLogger(),
            $fetch,
            sys_get_temp_dir() . '/',
        );
    }

    private function rejection(callable $call): string
    {
        try {
            $call();
        } catch (WriteRejected $e) {
            return $e->getMessage();
        }
        $this->fail('expected WriteRejected');
    }

    public static function refusedAddresses(): iterable
    {
        yield 'http' => ['http://cdn.example.com/a.jpg'];
        yield 'loopback literal' => ['https://127.0.0.1/a.jpg'];
        yield 'private literal' => ['https://10.0.0.1/a.jpg'];
        yield 'host resolving to a private address' => ['https://inside.example.net/a.jpg'];
        yield 'host resolving to public and private' => ['https://mixed.example.net/a.jpg'];
        yield 'host that does not resolve' => ['https://nowhere.example.net/a.jpg'];
        yield 'user info' => ['https://u:p@cdn.example.com/a.jpg'];
        yield 'other port' => ['https://cdn.example.com:8443/a.jpg'];
    }

    #[DataProvider('refusedAddresses')]
    public function testRefusesUnsafeAddressWithoutFetching(string $url): void
    {
        $store = $this->store(hosts: [
            'cdn.example.com' => ['93.184.216.34'],
            'inside.example.net' => ['192.168.1.10'],
            'mixed.example.net' => ['93.184.216.34', '10.1.1.1'],
        ]);

        $message = $this->rejection(static fn() => $store->payloadFromUrl($url));

        $this->assertStringStartsWith('image url', $message);
        $this->assertSame(0, $this->fetches);
    }

    public function testFetchGetsTheValidatedAddress(): void
    {
        $seen = null;
        $store = new McpImageStore(
            $this->createStub(Config::class),
            $this->createStub(EntityFactory::class),
            new Translit(),
            new ImageUrlValidator(static fn(string $host): ?array => ['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34']),
            new NullLogger(),
            static function (string $url, string $ip) use (&$seen): array {
                $seen = [$url, $ip];

                return ['status' => 200, 'location' => null, 'body' => base64_decode(self::PNG)];
            },
            sys_get_temp_dir() . '/',
        );

        $store->payloadFromUrl('https://cdn.example.com/a.png');

        $this->assertSame(['https://cdn.example.com/a.png', '93.184.216.34'], $seen);
    }

    public function testUrlNeedsNoImageExtension(): void
    {
        $payload = $this->store()->payloadFromUrl('https://cdn.example.com/render?id=7');

        $this->assertSame('png', $payload->extension);
        $this->assertSame('render', $payload->baseName);
    }

    public function testRedirectIsRefused(): void
    {
        $store = $this->store(['status' => 302, 'location' => 'https://10.0.0.1/a.png', 'body' => '']);

        $this->assertStringContainsString('redirect', $this->rejection(static fn() => $store->payloadFromUrl('https://cdn.example.com/a.png')));
    }

    public function testErrorStatusIsRefused(): void
    {
        $store = $this->store(['status' => 404, 'location' => null, 'body' => 'not found']);

        $this->assertStringContainsString('404', $this->rejection(static fn() => $store->payloadFromUrl('https://cdn.example.com/a.png')));
    }

    public function testTooLargeBodyIsRefused(): void
    {
        $body = base64_decode(self::PNG) . str_repeat("\0", McpImageStore::MAX_BYTES);
        $store = $this->store(['status' => 200, 'location' => null, 'body' => $body]);

        $this->assertStringContainsString('5 MB', $this->rejection(static fn() => $store->payloadFromUrl('https://cdn.example.com/a.png')));
    }

    public function testHtmlBehindJpgAddressIsRefused(): void
    {
        $store = $this->store(['status' => 200, 'location' => null, 'body' => '<html><body><script>alert(1)</script></body></html>']);

        $this->assertStringContainsString('not an image', $this->rejection(static fn() => $store->payloadFromUrl('https://cdn.example.com/photo.jpg')));
    }

    public function testSvgIsRefused(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>';
        $store = $this->store(['status' => 200, 'location' => null, 'body' => $svg]);

        $this->assertStringContainsString('not an image', $this->rejection(static fn() => $store->payloadFromUrl('https://cdn.example.com/a.svg')));
    }

    public function testImageWithEmbeddedPhpIsRefused(): void
    {
        $store = $this->store(['status' => 200, 'location' => null, 'body' => base64_decode(self::PNG) . '<?PHP system($_GET["c"]);']);

        $this->assertStringContainsString('PHP', $this->rejection(static fn() => $store->payloadFromUrl('https://cdn.example.com/a.png')));
    }

    public function testExtensionComesFromContentAndNameFromPath(): void
    {
        $payload = $this->store()->payloadFromUrl('https://cdn.example.com/img/photo.jpg?x=1');

        $this->assertSame('png', $payload->extension);
        $this->assertSame('photo', $payload->baseName);
        $this->assertSame(base64_decode(self::PNG), $payload->bytes);
    }

    public function testGifFromUrl(): void
    {
        $store = $this->store(['status' => 200, 'location' => null, 'body' => base64_decode(self::GIF)]);

        $this->assertSame('gif', $store->payloadFromUrl('https://cdn.example.com/a.png')->extension);
    }

    public static function badBase64(): iterable
    {
        yield 'not base64' => ['@@@ not base64 @@@'];
        yield 'empty' => [''];
        yield 'base64 of text' => [base64_encode('hello, I am not an image')];
        yield 'base64 of svg' => [base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>')];
    }

    #[DataProvider('badBase64')]
    public function testBadBase64IsRefused(string $data): void
    {
        $store = $this->store();

        $this->rejection(static fn() => $store->payloadFromBase64($data, 'a.png'));
        $this->assertSame(0, $this->fetches);
    }

    public function testWebpFromBase64(): void
    {
        $payload = $this->store()->payloadFromBase64(self::WEBP, 'Обкладинка статті.JPG');

        $this->assertSame('webp', $payload->extension);
        $this->assertSame('obkladinka-statti', $payload->baseName);
    }

    public static function fileNames(): iterable
    {
        yield 'path and double extension' => ['../../a.php.png', 'a-php'];
        yield 'backslash path' => ['..\\..\\evil.png', 'evil'];
        yield 'only dots' => ['...', ''];
        yield 'no extension' => ['cover', 'cover'];
        yield 'symbols' => ['My Photo (2)+kit!.png', 'my-photo-2kit'];
        yield 'nothing usable' => ['@@@.png', ''];
    }

    #[DataProvider('fileNames')]
    public function testBaseNameIsASlug(string $filename, string $expected): void
    {
        $payload = $this->store()->payloadFromBase64(self::PNG, $filename);

        $this->assertSame($expected, $payload->baseName);
        $this->assertMatchesRegularExpression('/^[a-z0-9_-]*$/', $payload->baseName);
    }

    public function testLongNameIsCut(): void
    {
        $payload = $this->store()->payloadFromBase64(self::PNG, str_repeat('a', 300) . '.png');

        $this->assertSame(100, strlen($payload->baseName));
    }

    public function testHugeDimensionsAreRefused(): void
    {
        $ihdr = 'IHDR' . pack('NN', 10000, 4001) . "\x08\x02\x00\x00\x00";
        $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
        $this->assertSame([10000, 4001], array_slice((array) getimagesizefromstring($png), 0, 2));

        $message = $this->rejection(fn() => $this->store()->payloadFromBase64(base64_encode($png), 'bomb.png'));

        $this->assertStringContainsString('40 megapixels', $message);
    }

    public function testBase64LongerThanTheCapIsRefusedBeforeDecoding(): void
    {
        // Not base64 at all: without the length check before decoding this fails as invalid base64 instead.
        $data = str_repeat('!', intdiv(McpImageStore::MAX_BYTES + 2, 3) * 4 + 1028);

        $this->assertStringContainsString('5 MB', $this->rejection(fn() => $this->store()->payloadFromBase64($data, 'a.png')));
    }

    public function testUrlSourceKeepsHostAndPathButNoQuery(): void
    {
        $payload = $this->store()->payloadFromUrl('https://CDN.example.com/dir/a%20b.png?token=secret-value#frag');

        $this->assertSame('cdn.example.com/dir/a%20b.png', $payload->source);
    }

    public function testBase64SourceCountsDecodedBytes(): void
    {
        $payload = $this->store()->payloadFromBase64(self::PNG, 'a.png');

        $this->assertSame('file, ' . strlen(base64_decode(self::PNG)) . ' bytes', $payload->source);
    }

    public static function badSources(): iterable
    {
        yield 'url and data' => [['url' => 'https://cdn.example.com/a.png', 'data_base64' => self::PNG, 'filename' => 'a.png']];
        yield 'nothing' => [[]];
        yield 'data without filename' => [['data_base64' => self::PNG]];
        yield 'empty url' => [['url' => '']];
        yield 'url not a string' => [['url' => 5]];
    }

    #[DataProvider('badSources')]
    public function testPayloadForTakesExactlyOneSource(array $source): void
    {
        $store = $this->store();

        $this->assertStringContainsString('exactly one source', $this->rejection(static fn() => $store->payloadFor($source)));
        $this->assertSame(0, $this->fetches);
    }

    public function testPayloadForDispatchesBySource(): void
    {
        $store = $this->store();

        $this->assertSame('cdn.example.com/a.png', $store->payloadFor(['url' => 'https://cdn.example.com/a.png'])->source);
        $this->assertSame(1, $this->fetches);
        $this->assertSame('png', $store->payloadFor(['data_base64' => self::PNG, 'filename' => 'a.png'])->extension);
        $this->assertSame(1, $this->fetches);
    }

    public static function badPayloads(): iterable
    {
        yield 'script extension' => ['php', 'photo'];
        yield 'svg extension' => ['svg', 'photo'];
        yield 'upper-case extension' => ['PNG', 'photo'];
        yield 'path in the name' => ['png', '../photo'];
        yield 'dot in the name' => ['png', 'a.php'];
        yield 'trailing newline' => ['png', "photo\n"];
        yield 'too long' => ['png', str_repeat('a', 101)];
    }

    #[DataProvider('badPayloads')]
    public function testPayloadRefusesUnsafeFileNameParts(string $extension, string $baseName): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ImagePayload(base64_decode(self::PNG), $extension, $baseName);
    }

    public function testFailedUpdateRemovesTheNewFileAndKeepsTheOldOnes(): void
    {
        $root = sys_get_temp_dir() . '/mcp-image-store-' . bin2hex(random_bytes(6)) . '/';
        mkdir($root . 'orig', 0777, true);
        mkdir($root . 'resized', 0777, true);
        file_put_contents($root . 'orig/old.png', 'x');
        file_put_contents($root . 'resized/old.100x100.png', 'x');

        try {
            $config = $this->createStub(Config::class);
            $config->method('get')->willReturnMap([['original_blog_dir', 'orig/'], ['resized_blog_dir', 'resized/']]);
            $post = $this->createStub(BlogEntity::class);
            $post->method('get')->willReturn((object) ['id' => 7, 'image' => 'old.png']);
            $post->method('update')->willThrowException(new \RuntimeException('update failed'));
            $entities = $this->createStub(EntityFactory::class);
            $entities->method('get')->willReturn($post);
            $store = new McpImageStore($config, $entities, new Translit(), new ImageUrlValidator(), new NullLogger(), null, $root);

            try {
                $store->store('post', 7, new ImagePayload(base64_decode(self::PNG), 'png', 'photo'));
                $this->fail('expected the update failure');
            } catch (\RuntimeException $e) {
                $this->assertSame('update failed', $e->getMessage());
            }

            $this->assertSame(['old.png'], array_values(array_diff(scandir($root . 'orig'), ['.', '..'])));
            $this->assertFileExists($root . 'resized/old.100x100.png');
        } finally {
            array_map('unlink', [...glob($root . 'orig/*'), ...glob($root . 'resized/*')]);
            rmdir($root . 'orig');
            rmdir($root . 'resized');
            rmdir($root);
        }
    }
}
