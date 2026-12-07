<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImageUrlValidatorTest extends TestCase
{
    public static function accepted(): iterable
    {
        yield 'plain cdn' => ['https://cdn.example.com/a.jpg'];
        yield 'with port 443 and query' => ['https://cdn.example.com:443/a.jpg?x=1'];
        yield 'upper-case scheme' => ['HTTPS://cdn.example.com/a.jpg'];
        yield 'public v4' => ['https://93.184.216.34/a.jpg'];
        yield 'public v6' => ['https://[2606:2800:220:1:248:1893:25c8:1946]/a.jpg'];
        yield 'just below CGNAT' => ['https://100.63.255.255/a.jpg'];
        yield 'just above CGNAT' => ['https://100.128.0.1/a.jpg'];
        yield 'domain ending in digits-containing label' => ['https://img1.cdn2.example.com/a.jpg'];
        yield 'length 2048' => ['https://e.example.com/' . str_repeat('a', 2048 - 26) . '.jpg'];
        yield 'jpeg upper case' => ['https://cdn.example.com/A.JPEG'];
        yield 'png' => ['https://cdn.example.com/a.png'];
        yield 'gif' => ['https://cdn.example.com/a.gif'];
        yield 'webp' => ['https://cdn.example.com/a.webp'];
        yield 'underscore and dash in the name' => ['https://cdn.example.com/img/my_photo-1.jpg'];
        yield 'stem that looks like an extension' => ['https://cdn.example.com/php.png'];
        yield 'unusual characters in directories only' => ['https://cdn.example.com/%D1%84%D0%BE%D1%82%D0%BE/a.jpg'];
        yield 'encoded spaces in the name' => ['https://cdn.example.com/my%20photo.jpg'];
        yield 'cyrillic name with a space' => ['https://cdn.example.com/%D0%A4%D0%BE%D1%82%D0%BE%20%D1%87%D0%B0%D0%B9%D0%BD%D0%B8%D0%BA%D0%B0.jpg'];
        yield 'raw cyrillic name' => ['https://cdn.example.com/Чайник-Їжак_1.jpg'];
        yield 'brackets, plus and comma' => ['https://cdn.example.com/%D0%A7%D0%B0%D0%B9%D0%BD%D0%B8%D0%BA%20(2)%2Bkit,%20white.webp'];
        yield 'dots in the name' => ['https://cdn.example.com/photo.2024.01.jpg'];
        yield 'query without dots' => ['https://cdn.example.com/a.webp?w=800&fm=webp'];
    }

    public static function rejected(): iterable
    {
        yield 'http' => ['http://cdn.example.com/a.jpg'];
        yield 'ftp' => ['ftp://cdn.example.com/a.jpg'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:image/png;base64,AAAA'];
        yield 'no scheme' => ['cdn.example.com/a.jpg'];
        yield 'protocol-relative' => ['//cdn.example.com/a.jpg'];
        yield 'empty' => [''];
        yield 'too long' => ['https://e.example.com/' . str_repeat('a', 2048 - 25) . '.jpg'];
        yield 'loopback v4' => ['https://127.0.0.1/a.jpg'];
        yield 'loopback v4 other' => ['https://127.255.0.9/a.jpg'];
        yield 'private 10' => ['https://10.0.0.1/'];
        yield 'private 172.16' => ['https://172.16.5.5/'];
        yield 'private 172.31' => ['https://172.31.255.255/'];
        yield 'private 192.168' => ['https://192.168.1.1/'];
        yield 'link-local metadata' => ['https://169.254.169.254/'];
        yield 'CGNAT low' => ['https://100.64.0.1/'];
        yield 'CGNAT high' => ['https://100.127.255.255/'];
        yield 'unspecified' => ['https://0.0.0.0/'];
        yield 'this network' => ['https://0.1.2.3/'];
        yield 'multicast' => ['https://224.0.0.1/'];
        yield 'reserved 240' => ['https://240.0.0.1/'];
        yield 'broadcast' => ['https://255.255.255.255/'];
        yield 'loopback v6' => ['https://[::1]/'];
        yield 'unspecified v6' => ['https://[::]/'];
        yield 'unique local v6' => ['https://[fd12:3456::1]/'];
        yield 'link-local v6' => ['https://[fe80::1]/'];
        yield 'multicast v6' => ['https://[ff02::1]/'];
        yield 'mapped loopback' => ['https://[::ffff:127.0.0.1]/'];
        yield 'mapped loopback hex' => ['https://[::ffff:7f00:1]/'];
        yield 'mapped metadata' => ['https://[::ffff:169.254.169.254]/'];
        yield 'compatible loopback' => ['https://[::127.0.0.1]/'];
        yield 'NAT64 private' => ['https://[64:ff9b::10.0.0.1]/'];
        yield '6to4 private' => ['https://[2002:7f00:1::]/'];
        yield 'bad v6' => ['https://[::zz]/'];
        yield 'localhost' => ['https://localhost/'];
        yield 'localhost upper' => ['https://LOCALHOST/'];
        yield 'localhost trailing dot' => ['https://localhost./'];
        yield 'subdomain of localhost' => ['https://foo.localhost/'];
        yield 'decimal ip' => ['https://2130706433/'];
        yield 'hex ip' => ['https://0x7f000001/'];
        yield 'hex dotted' => ['https://0x7f.1/'];
        yield 'short form' => ['https://127.1/'];
        yield 'octal form' => ['https://0177.0.0.1/'];
        yield 'leading zeros' => ['https://010.0.0.1/'];
        yield 'public-looking decimal' => ['https://134744072/'];
        yield 'userinfo' => ['https://user@cdn.example.com/a.jpg'];
        yield 'userinfo with password' => ['https://user:pw@cdn.example.com/a.jpg'];
        yield 'userinfo trick' => ['https://cdn.example.com@127.0.0.1/a.jpg'];
        yield 'backslash trick' => ['https://cdn.example.com\\@127.0.0.1/a.jpg'];
        yield 'whitespace' => ['https://cdn.example.com/a b.jpg'];
        yield 'newline' => ["https://cdn.example.com/a\n.jpg"];
        yield 'non-ascii host' => ['https://cdn.exämple.com/a.jpg'];
        yield 'single label redis' => ['https://redis/a.jpg'];
        yield 'single label mariadb' => ['https://mariadb/a.jpg'];
        yield 'internal port' => ['https://php-fpm:9000/a.jpg'];
        yield 'port 22' => ['https://cdn.example.com:22/a.jpg'];
        yield 'port 8443' => ['https://cdn.example.com:8443/a.jpg'];
        yield 'gcp metadata' => ['https://metadata.google.internal/a.jpg'];
        yield 'dot local' => ['https://foo.local/a.jpg'];
        yield 'dot lan' => ['https://nas.lan/a.jpg'];
        yield 'home arpa' => ['https://x.home.arpa/a.jpg'];
        yield 'dot test' => ['https://shop.test/a.jpg'];
        yield 'dot invalid' => ['https://a.invalid/a.jpg'];
        yield 'dot example' => ['https://a.example/a.jpg'];
        yield 'bare internal tld' => ['https://internal./a.jpg'];
        yield 'SIIT' => ['https://[::ffff:0:7f00:1]/'];
        yield 'Teredo' => ['https://[2001:0:4136:e378:8000:63bf:3fff:fdd2]/'];
        yield 'no host' => ['https:///a.jpg'];
        yield 'svg' => ['https://example.com/a.svg'];
        yield 'php' => ['https://example.com/a.php'];
        yield 'no extension' => ['https://example.com/image'];
        yield 'directory' => ['https://example.com/img/'];
        yield 'double extension ending in php' => ['https://example.com/a.jpg.php'];
        yield 'double extension ending in phtml' => ['https://example.com/a.png.PHTML'];
        yield 'encoded dot before forbidden extension' => ['https://example.com/a%2ephp'];
        yield 'encoded dot-dot' => ['https://example.com/x/%2e%2e/a.jpg'];
        yield 'encoded dot-dot upper' => ['https://example.com/x/%2E%2E/a.jpg'];
        yield 'plain dot-dot' => ['https://example.com/x/../a.jpg'];
        yield 'encoded slash hides the real name' => ['https://example.com/a.php%2fb.jpg'];
        yield 'double encoding' => ['https://example.com/a%252ephp'];
        yield 'encoded null byte' => ['https://example.com/a.php%00.jpg'];
        yield 'query changes the name the shop derives' => ['https://example.com/a.jpg?x=.php'];
        yield 'query with a slash' => ['https://example.com/a.jpg?x=/b.php'];
        yield 'fragment changes the name the shop derives' => ['https://example.com/a.jpg#.php'];
        yield 'html' => ['https://example.com/a.html'];
        yield 'php before the image extension' => ['https://example.com/a.php.jpg'];
        yield 'empty stem before php' => ['https://example.com/.php.jpg'];
        yield 'php with a semicolon' => ['https://example.com/a.php;.jpg'];
        yield 'php upper case inside' => ['https://example.com/a.PhP.png'];
        yield 'phtml inside' => ['https://example.com/a.phtml.gif'];
        yield 'phar inside' => ['https://example.com/a.phar.webp'];
        yield 'pht inside' => ['https://example.com/a.pht.jpeg'];
        yield 'svg inside' => ['https://example.com/a.svg.png'];
        yield 'svgz inside' => ['https://example.com/a.svgz.jpg'];
        yield 'htm inside' => ['https://example.com/a.htm.jpg'];
        yield 'shtml inside' => ['https://example.com/a.shtml.jpg'];
        yield 'js inside' => ['https://example.com/a.js.jpg'];
        yield 'encoded quote in the name' => ['https://example.com/a%22onerror%3D1.jpg'];
        yield 'apostrophe in the name' => ["https://example.com/it's.jpg"];
        yield 'encoded angle bracket in the name' => ['https://example.com/%3Cimg%3E.jpg'];
        yield 'php5 inside' => ['https://example.com/a.php5.jpg'];
        yield 'php3, php4, php7, phps inside' => ['https://example.com/a.php3.php4.php7.phps.jpg'];
        yield 'php8 inside' => ['https://example.com/a.php8.jpg'];
        yield 'any php with digits inside' => ['https://example.com/a.PHP81.png'];
        yield 'xhtml inside' => ['https://example.com/a.xhtml.jpg'];
        yield 'xht inside' => ['https://example.com/a.xht.png'];
        yield 'cgi inside' => ['https://example.com/a.cgi.gif'];
        yield 'pl inside' => ['https://example.com/a.pl.webp'];
        yield 'encoded backtick in the name' => ['https://example.com/a%60b.jpg'];
        yield 'encoded greater-than in the name' => ['https://example.com/a%3E.jpg'];
        yield 'encoded control character in the name' => ['https://example.com/a%01b.jpg'];
        yield 'semicolon in the name' => ['https://example.com/a;b.jpg'];
        yield 'cyrillic letter the core transliterates into php' => ['https://example.com/a.p%D1%85p.jpg'];
        yield 'brackets the core strips to form php' => ['https://example.com/a.p(h)p.jpg'];
        yield 'plus the core strips to form phtml' => ['https://example.com/a.ph%2Btml.png'];
        yield 'space the core turns into a dash is harmless but a letter it drops is not' => ['https://example.com/a.ph%C5%82p.jpg'];
    }

    /** @param list<string>|null $addresses */
    private static function validator(?array $addresses = ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']): ImageUrlValidator
    {
        return new ImageUrlValidator(static fn(string $host): ?array => $addresses);
    }

    #[DataProvider('accepted')]
    public function testAccepts(string $url): void
    {
        $this->assertNull(self::validator()->check($url));
    }

    #[DataProvider('rejected')]
    public function testRejects(string $url): void
    {
        $this->assertIsString(self::validator()->check($url));
    }

    #[DataProvider('rejected')]
    public function testRejectionReasonIsEnglishForTheAgent(string $url): void
    {
        $this->assertMatchesRegularExpression('/^[a-z][\x20-\x7E]*$/', (string) self::validator()->check($url));
    }

    public function testRejectionReasonsNameTheProblem(): void
    {
        $this->assertSame('must use https', self::validator()->check('http://cdn.example.com/a.jpg'));
        $this->assertSame('must use port 443', self::validator()->check('https://cdn.example.com:8443/a.jpg'));
        $this->assertSame('points to a private or reserved address', self::validator()->check('https://[::1]/a.jpg'));
        $this->assertSame('must end in .jpg, .jpeg, .png, .gif or .webp', self::validator()->check('https://cdn.example.com/a.svg'));
        $this->assertSame('file name may contain only letters, digits, spaces and . _ - ( ) + ,', self::validator()->check('https://cdn.example.com/a%22b.jpg'));
        $this->assertSame('file name must not carry a script or markup extension such as .php or .svg', self::validator()->check('https://cdn.example.com/a.php.jpg'));
    }

    /** The extension rule must hold for the name the core actually writes to disk. */
    public function testStoredNameMatchesTheCoreCorrectFilename(): void
    {
        // correctFilename не читає стану сервісу, а його конструктор тягне з'єднання з базою, якої в CI немає.
        $image = new \ReflectionClass(\Okay\Core\Image::class)->newInstanceWithoutConstructor();
        foreach (['Фото чайника (2)+kit, white.jpg', 'a.pхp.jpg', 'Їжак ЩУКА ё Ґ.png', 'a.ph(t)ml.jpg', 'x  y.webp', 'a.phłp.jpg'] as $name) {
            $this->assertSame($image->correctFilename($name), ImageUrlValidator::coreFileName($name), $name);
        }
    }

    public function testNormalizeGivesOneFormForEveryPercentEncoding(): void
    {
        $forms = [
            'https://cdn.example.com/фото/Чайник 1.jpg?x=1',
            'https://cdn.example.com/%D1%84%D0%BE%D1%82%D0%BE/%D0%A7%D0%B0%D0%B9%D0%BD%D0%B8%D0%BA%201.jpg?x=1',
            'HTTPS://CDN.example.com:443/%d1%84%d0%be%d1%82%d0%be/%d0%a7%d0%b0%d0%b9%d0%bd%d0%b8%d0%ba%201.jpg?%78=1',
        ];
        $normal = array_map(ImageUrlValidator::normalize(...), $forms);
        $this->assertSame([$normal[0], $normal[0]], [$normal[1], $normal[2]]);
        $this->assertSame('https://cdn.example.com/%D1%84%D0%BE%D1%82%D0%BE/%D0%A7%D0%B0%D0%B9%D0%BD%D0%B8%D0%BA%201.jpg?x=1', $normal[0]);
        $this->assertSame('https://cdn.example.com/a~b-c.jpg', ImageUrlValidator::normalize('https://cdn.example.com/a%7Eb%2Dc.jpg'));
        $this->assertNotSame(ImageUrlValidator::normalize('https://cdn.example.com/a.jpg?x=%26'), ImageUrlValidator::normalize('https://cdn.example.com/a.jpg?x=&'));
    }

    public function testEachHostIsResolvedOncePerCall(): void
    {
        $asked = [];
        $validator = new ImageUrlValidator(static function (string $host) use (&$asked): ?array {
            $asked[] = $host;

            return $host === 'gone.example.com' ? null : ['93.184.216.34'];
        });

        foreach (['a', 'b', 'c'] as $name) {
            $this->assertNull($validator->check("https://cdn.example.com/$name.jpg"));
            $this->assertSame('host does not resolve; check the domain name', $validator->check("https://gone.example.com/$name.jpg"));
        }
        $this->assertSame(['cdn.example.com', 'gone.example.com'], $asked);
    }

    public function testMoreThanTenDistinctHostsPerCallAreRefused(): void
    {
        $asked = 0;
        $validator = new ImageUrlValidator(static function (string $host) use (&$asked): array {
            $asked++;

            return ['93.184.216.34'];
        });

        for ($i = 1; $i <= 10; $i++) {
            $this->assertNull($validator->check("https://h$i.example.com/a.jpg"));
        }
        $this->assertSame('at most 10 different image hosts per call; split the batch', $validator->check('https://h11.example.com/a.jpg'));
        $this->assertNull($validator->check('https://h3.example.com/b.jpg'));
        $this->assertNull($validator->check('https://93.184.216.34/a.jpg'));
        $this->assertSame(10, $asked);
    }

    public static function inwardAddresses(): iterable
    {
        yield 'loopback' => [['127.0.0.1']];
        yield 'private among public' => [['93.184.216.34', '10.0.0.5']];
        yield 'link-local metadata' => [['169.254.169.254']];
        yield 'CGNAT' => [['100.64.0.1']];
        yield 'v6 loopback' => [['::1']];
        yield 'v6 unique local next to public v4' => [['93.184.216.34', 'fd00::1']];
        yield 'v6 link-local' => [['fe80::1']];
        yield 'v4-mapped loopback' => [['::ffff:127.0.0.1']];
        yield 'NAT64 private' => [['64:ff9b::a00:1']];
        yield 'garbage from the resolver' => [['not-an-ip']];
    }

    /** @param list<string> $addresses */
    #[DataProvider('inwardAddresses')]
    public function testHostResolvingInwardIsRejected(array $addresses): void
    {
        $this->assertSame(
            'host resolves to a private or reserved address; use a public image host',
            self::validator($addresses)->check('https://127.0.0.1.nip.example.com/a.jpg'),
        );
    }

    public function testUnresolvableHostIsRejected(): void
    {
        $this->assertSame('host does not resolve; check the domain name', self::validator(null)->check('https://cdn.example.com/a.jpg'));
        $this->assertSame('host does not resolve; check the domain name', self::validator([])->check('https://cdn.example.com/a.jpg'));
    }

    public function testResolverIsAskedForTheHostOnlyAfterStaticChecksPass(): void
    {
        $asked = [];
        $validator = new ImageUrlValidator(static function (string $host) use (&$asked): array {
            $asked[] = $host;

            return ['93.184.216.34'];
        });

        $this->assertNull($validator->check('https://CDN.Example.com./a.jpg'));
        $this->assertIsString($validator->check('https://cdn.example.com/a.svg'));
        $this->assertNull($validator->check('https://93.184.216.34/a.jpg'));
        $this->assertSame(['cdn.example.com'], $asked);
    }

    public function testPinnedAddressNeedsNoImageExtensionButKeepsHostRules(): void
    {
        $this->assertSame('93.184.216.34', self::validator(['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34'])->pinnedAddress('https://cdn.example.com/render?id=7'));
        $this->assertSame('2606:2800:220:1:248:1893:25c8:1946', self::validator(['2606:2800:220:1:248:1893:25c8:1946'])->pinnedAddress('https://cdn.example.com/a'));
        $this->assertSame('93.184.216.34', self::validator(null)->pinnedAddress('https://93.184.216.34/a.php'));
        $this->assertSame('2606:2800:220:1:248:1893:25c8:1946', self::validator(null)->pinnedAddress('https://[2606:2800:220:1:248:1893:25c8:1946]/x'));
    }

    public static function unpinnable(): iterable
    {
        yield 'http' => ['http://cdn.example.com/a', 'must use https'];
        yield 'other port' => ['https://cdn.example.com:8443/a', 'must use port 443'];
        yield 'loopback' => ['https://127.0.0.1/a', 'points to a private or reserved address, or writes the IP in a non-standard form'];
        yield 'internal suffix' => ['https://cdn.internal/a', 'host must not be in an internal or reserved domain'];
        yield 'one private address among public ones' => ['https://cdn.example.com/a', 'host resolves to a private or reserved address; use a public image host'];
    }

    #[DataProvider('unpinnable')]
    public function testPinnedAddressRefusesWithTheCheckWording(string $url, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        self::validator(['93.184.216.34', '10.0.0.5'])->pinnedAddress($url);
    }
}
