<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Sanitizer;

/**
 * One instance serves one tool call: it caches each host's addresses and caps distinct hosts.
 * The host is resolved once here and refused if any address is not public. That does not
 * stop DNS rebinding or a redirect at download time: the fork's core checks the connected IP
 * then, stock OkayCMS 4.5.3 does not and follows redirects anywhere.
 */
class ImageUrlValidator
{
    public const int MAX_LENGTH = 2048;

    // The shop stores the file under the URL's own extension and serves it from its origin.
    private const array EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    // Apache's mod_mime maps every dotted part after the first, so a.php.jpg can still run as PHP.
    // php\d* covers every versioned handler name (php5, php8, php81) a server config might map.
    private const string FORBIDDEN_INNER = '/^(?:php\d*|phps|phtml|phar|pht|svgz?|s?html?|xhtml|xht|js|cgi|pl)$/i';
    // One call is 50 items of 10 images; without a cap that is 500 DNS lookups in one request.
    public const int MAX_HOSTS = 10;

    /** @var array<string, list<string>|null> host => addresses, for this call only */
    private array $resolved = [];

    /** @var \Closure(string): (list<string>|null) */
    private \Closure $resolver;

    /** @param (\Closure(string): (list<string>|null))|null $resolver host => its A and AAAA addresses, null if it does not resolve */
    public function __construct(?\Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::resolve(...);
    }

    private const array BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    private const array INTERNAL_SUFFIXES = [
        'internal', 'local', 'lan', 'home.arpa', 'localhost', 'test', 'invalid', 'example',
    ];

    private const array BLOCKED_V6 = [
        '::/128', '::1/128', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
        '2001:db8::/32', '100::/64', '::ffff:0:0:0/96', '2001::/32',
    ];

    /**
     * The same image URL written in another case or with an explicit :443. Call only for a URL
     * that passed check(); anything else comes back unchanged.
     */
    public static function normalize(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || strtolower($parts['scheme']) !== 'https') {
            return $url;
        }

        return 'https://' . strtolower(rtrim($parts['host'], '.'))
            . self::canonicalEncoding($parts['path'] ?? '')
            . (isset($parts['query']) ? '?' . self::canonicalEncoding($parts['query']) : '')
            . (isset($parts['fragment']) ? '#' . self::canonicalEncoding($parts['fragment']) : '');
    }

    /** RFC 3986 6.2.2: unreserved characters decoded, everything else as upper-case %XX. */
    private static function canonicalEncoding(string $part): string
    {
        return preg_replace_callback('/%[0-9A-Fa-f]{2}|[^\x21-\x7E]/', static function (array $m): string {
            if ($m[0][0] !== '%' || strlen($m[0]) === 1) {
                return sprintf('%%%02X', ord($m[0]));
            }
            $char = chr((int) hexdec(substr($m[0], 1)));

            return preg_match('/^[A-Za-z0-9\-._~]$/', $char) === 1 ? $char : strtoupper($m[0]);
        }, $part) ?? $part;
    }

    /** For a URL the shop will store under its own file name: also checks that name. */
    public function check(string $url): ?string
    {
        return $this->error($url, true);
    }

    /**
     * The address to connect to for a download whose file name comes from the content, not the URL.
     * Every resolved address must be public; the caller pins the connection to the one returned.
     *
     * @throws \InvalidArgumentException with the same wording as check()
     */
    public function pinnedAddress(string $url): string
    {
        $error = $this->error($url, false);
        if ($error !== null) {
            throw new \InvalidArgumentException($error);
        }

        $host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));
        if (self::isIpLiteral($host)) {
            return trim($host, '[]');
        }
        $addresses = $this->resolved[$host] ?? [];
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $address;
            }
        }

        return $addresses[0] ?? throw new \InvalidArgumentException('host does not resolve; check the domain name');
    }

    private function error(string $url, bool $storedUnderUrlName): ?string
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH) {
            return 'must be a non-empty URL of at most ' . self::MAX_LENGTH . ' characters';
        }
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            return 'must not contain whitespace, control characters or backslashes';
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return 'must be an absolute https URL';
        }
        if (strtolower($parts['scheme']) !== 'https') {
            return 'must use https';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'must not contain a user name or password';
        }

        if (isset($parts['port']) && $parts['port'] !== 443) {
            return 'must use port 443';
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        $error = self::hostError($host) ?? ($storedUnderUrlName ? self::pathError($parts) : null);
        if ($error !== null || self::isIpLiteral($host)) {
            return $error;
        }

        return $this->resolvedHostError($host);
    }

    /**
     * The core names the stored file after everything past the last slash, query included,
     * so the query must not change that name.
     *
     * @param array<string, mixed> $parts
     */
    private static function pathError(array $parts): ?string
    {
        if (preg_match('/%(2f|5c)/i', (string) ($parts['path'] ?? ''))) {
            return 'path must not contain encoded slashes';
        }
        $path = rawurldecode((string) ($parts['path'] ?? ''));
        $tail = rawurldecode((string) ($parts['query'] ?? '') . (string) ($parts['fragment'] ?? ''));
        if (str_contains($path, '..') || str_contains($path, '%') || preg_match('/[\x00-\x1F\x7F\\\\]/', $path . $tail)) {
            return 'path must not contain "..", double percent-encoding or control characters';
        }
        if (preg_match('~[./]~', $tail)) {
            return 'query and fragment must not contain "." or "/"';
        }
        $name = substr($path, (int) strrpos($path, '/') + 1);
        $dot = strrpos($name, '.');
        if ($dot === false || !in_array(strtolower(substr($name, $dot + 1)), self::EXTENSIONS, true)) {
            return 'must end in .jpg, .jpeg, .png, .gif or .webp';
        }
        // The URL itself lands in images.filename and in core templates until the download.
        if (preg_match('/^[\p{L}\p{N} ._\-()+,]+$/u', $name) !== 1) {
            return 'file name may contain only letters, digits, spaces and . _ - ( ) + ,';
        }
        // The core writes the file under correctFilename() of the raw basename, which transliterates
        // and drops characters, so a.p(h)p.jpg would land on disk as a.php.jpg.
        $raw = (string) ($parts['path'] ?? '');
        $raw = substr($raw, (int) strrpos($raw, '/') + 1);
        foreach ([$name, self::coreFileName($name), self::coreFileName($raw)] as $form) {
            if (preg_grep(self::FORBIDDEN_INNER, array_slice(explode('.', $form), 1)) !== []) {
                return 'file name must not carry a script or markup extension such as .php or .svg';
            }
        }

        return null;
    }

    /**
     * Same result as Image::correctFilename() of stock 4.5.3 and the fork, without its extender hook.
     * ImageUrlValidatorTest compares the two.
     */
    public static function coreFileName(string $name): string
    {
        $cyrillic = explode('-', 'А-а-Б-б-В-в-Ґ-ґ-Г-г-Д-д-Е-е-Ё-ё-Є-є-Ж-ж-З-з-И-и-І-і-Ї-ї-Й-й-К-к-Л-л-М-м-Н-н-О-о-П-п-Р-р-С-с-Т-т-У-у-Ф-ф-Х-х-Ц-ц-Ч-ч-Ш-ш-Щ-щ-Ъ-ъ-Ы-ы-Ь-ь-Э-э-Ю-ю-Я-я');
        $latin = explode('-', 'A-a-B-b-V-v-G-g-G-g-D-d-E-e-E-e-E-e-ZH-zh-Z-z-I-i-I-i-I-i-J-j-K-k-L-l-M-m-N-n-O-o-P-p-R-r-S-s-T-t-U-u-F-f-H-h-TS-ts-CH-ch-SH-sh-SCH-sch---Y-y---E-e-YU-yu-YA-ya');
        $name = str_replace($cyrillic, $latin, $name);
        $name = preg_replace('/[\s]+/ui', '-', $name) ?? '';
        $name = preg_replace('/[^a-zA-Z0-9.\-_]+/ui', '', $name) ?? '';

        return strtolower($name);
    }

    private static function isIpLiteral(string $host): bool
    {
        return str_starts_with($host, '[') || preg_match('/^[0-9.]+$/', $host) === 1;
    }

    private function resolvedHostError(string $host): ?string
    {
        if (!array_key_exists($host, $this->resolved)) {
            if (count($this->resolved) >= self::MAX_HOSTS) {
                return 'at most ' . self::MAX_HOSTS . ' different image hosts per call; split the batch';
            }
            $this->resolved[$host] = ($this->resolver)($host);
        }
        $addresses = $this->resolved[$host];
        if ($addresses === null || $addresses === []) {
            return 'host does not resolve; check the domain name';
        }
        foreach ($addresses as $address) {
            $packed = @inet_pton($address);
            $public = match ($packed === false ? 0 : strlen($packed)) {
                4 => self::isPublicV4($packed),
                16 => self::isPublicV6($packed),
                default => false,
            };
            if (!$public) {
                return 'host resolves to a private or reserved address; use a public image host';
            }
        }

        return null;
    }

    /** @return list<string>|null */
    private static function resolve(string $host): ?array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records)) {
            return null;
        }
        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    private static function hostError(string $host): ?string
    {
        if ($host === '') {
            return 'must have a host';
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $packed = @inet_pton(substr($host, 1, -1));
            if ($packed === false || strlen($packed) !== 16) {
                return 'has an invalid IPv6 address';
            }

            return self::isPublicV6($packed) ? null : 'points to a private or reserved address';
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return 'must not point to localhost';
        }
        if (!preg_match('/^[a-z0-9._-]+$/', $host)) {
            return 'host must be ASCII (use punycode for internationalised domains)';
        }

        // A numeric last label makes browsers and inet_aton read the whole host as an IPv4
        // address in forms like 2130706433, 0x7f.1 or 127.1, so only a plain dotted quad passes.
        $labels = explode('.', $host);
        if (preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', end($labels))) {
            $packed = self::strictDottedQuad($host);

            return $packed !== null && self::isPublicV4($packed) ? null : 'points to a private or reserved address, or writes the IP in a non-standard form';
        }

        if (count($labels) < 2) {
            return 'host must be a public domain name';
        }
        foreach (self::INTERNAL_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return 'host must not be in an internal or reserved domain';
            }
        }

        return null;
    }

    private static function strictDottedQuad(string $host): ?string
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,2})(\.(0|[1-9][0-9]{0,2})){3}$/', $host)) {
            return null;
        }
        $packed = @inet_pton($host);

        return $packed === false ? null : $packed;
    }

    private static function isPublicV4(string $packed): bool
    {
        foreach (self::BLOCKED_V4 as $cidr) {
            if (self::inCidr($packed, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private static function isPublicV6(string $packed): bool
    {
        foreach (self::BLOCKED_V6 as $cidr) {
            if (self::inCidr($packed, $cidr)) {
                return false;
            }
        }

        // IPv4-mapped, IPv4-compatible, NAT64 and 6to4 addresses carry an IPv4 address that reaches that host.
        $embedded = match (true) {
            self::inCidr($packed, '::ffff:0:0/96'), self::inCidr($packed, '::/96'),
            self::inCidr($packed, '64:ff9b::/96') => substr($packed, 12, 4),
            self::inCidr($packed, '2002::/16') => substr($packed, 2, 4),
            default => null,
        };
        if ($embedded !== null) {
            return self::isPublicV4($embedded);
        }

        return !self::inCidr($packed, '64:ff9b:1::/48');
    }

    private static function inCidr(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $networkPacked = inet_pton($network);
        if ($networkPacked === false || strlen($networkPacked) !== strlen($packed)) {
            return false;
        }

        $bits = (int) $bits;
        $fullBytes = intdiv($bits, 8);
        if (substr($packed, 0, $fullBytes) !== substr($networkPacked, 0, $fullBytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$fullBytes]) & $mask) === (ord($networkPacked[$fullBytes]) & $mask);
    }
}
