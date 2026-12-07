<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\Translit;
use Okay\Entities\BlogEntity;
use Okay\Entities\BrandsEntity;
use Okay\Entities\CategoriesEntity;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ImagePayload;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\StoredImage;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use Psr\Log\LoggerInterface;

/**
 * Takes an image from an agent (https URL or base64), checks the content and writes it into the
 * entity's originals directory, which the web server serves as is. store() is the only writer and
 * discardPrevious() the only remover.
 *
 * Own downloader instead of the core's: stock 4.5.3 has no connect-time address check and follows
 * redirects, so here the connection is pinned to the address ImageUrlValidator approved.
 */
class McpImageStore
{
    public const int MAX_BYTES = 5242880;
    public const int TIMEOUT = 20;
    private const int CONNECT_TIMEOUT = 5;
    private const int MAX_BASE_NAME = 100;
    private const int MAX_SUFFIX = 1000;
    // The core resizes originals lazily on the first page view; a tiny file with huge dimensions
    // would make GD allocate gigabytes there.
    public const int MAX_PIXELS = 40_000_000;
    // 50 items at TIMEOUT seconds each would hold one PHP worker for 15+ minutes.
    public const int MAX_DOWNLOADS_PER_CALL = 10;

    private const array EXTENSIONS = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_GIF => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];

    /** entity => [entity class, originals dir config key, resized dir config key] */
    private const array TARGETS = [
        'post' => [BlogEntity::class, 'original_blog_dir', 'resized_blog_dir'],
        'category' => [CategoriesEntity::class, 'original_categories_dir', 'resized_categories_dir'],
        'brand' => [BrandsEntity::class, 'original_brands_dir', 'resized_brands_dir'],
    ];

    /** @var \Closure(string, string): array{status:int, location:?string, body:string} */
    private \Closure $fetch;
    private string $rootDir;
    private int $downloads = 0;

    /**
     * @param (\Closure(string $url, string $ip): array{status:int, location:?string, body:string})|null $fetch
     *        downloads $url connecting only to $ip; may return a body cut just past MAX_BYTES
     * @param string|null $rootDir shop root with a trailing slash
     */
    public function __construct(
        private readonly Config $config,
        private readonly EntityFactory $entityFactory,
        private readonly Translit $translit,
        private readonly ImageUrlValidator $urlValidator,
        private readonly LoggerInterface $logger,
        ?\Closure $fetch = null,
        ?string $rootDir = null,
    ) {
        $this->fetch = $fetch ?? $this->download(...);
        $this->rootDir = $rootDir ?? dirname(__DIR__, 5) . '/';
    }

    /** Starts a new tool call: the download budget is per call, the store lives for the whole request. */
    public function beginCall(): void
    {
        $this->downloads = 0;

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /** @throws WriteRejected with a message for the agent */
    public function payloadFromUrl(string $url): ImagePayload
    {
        if (++$this->downloads > self::MAX_DOWNLOADS_PER_CALL) {
            throw new WriteRejected(['too many image downloads in one call (max ' . self::MAX_DOWNLOADS_PER_CALL . '); split the batch']);
        }
        try {
            $ip = $this->urlValidator->pinnedAddress($url);
        } catch (\InvalidArgumentException $e) {
            throw new WriteRejected(['image url ' . $e->getMessage()]);
        }

        $response = ($this->fetch)($url, $ip);
        if ($response['status'] >= 300 && $response['status'] < 400) {
            throw new WriteRejected(['image url answered with a redirect: pass the final image URL']);
        }
        if ($response['status'] !== 200) {
            throw new WriteRejected(['image url answered HTTP ' . $response['status'] . ', expected 200']);
        }

        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $payload = $this->payload($response['body'], $path, self::urlSource($url));

        return ExtenderFacade::execute(__METHOD__, $payload, func_get_args());
    }

    /**
     * @param array<string, mixed> $source {url} or {data_base64, filename}
     * @throws WriteRejected with a message for the agent
     */
    public function payloadFor(array $source): ImagePayload
    {
        $url = $source['url'] ?? null;
        $data = $source['data_base64'] ?? null;
        $filename = $source['filename'] ?? null;
        if (is_string($url) && $url !== '' && $data === null && $filename === null) {
            $payload = $this->payloadFromUrl($url);
        } elseif ($url === null && is_string($data) && $data !== '' && is_string($filename) && $filename !== '') {
            $payload = $this->payloadFromBase64($data, $filename);
        } else {
            throw new WriteRejected(['image: give exactly one source, either "url" or "data_base64" together with "filename"']);
        }

        return ExtenderFacade::execute(__METHOD__, $payload, func_get_args());
    }

    /** @throws WriteRejected with a message for the agent */
    public function payloadFromBase64(string $data, string $filename): ImagePayload
    {
        if (strlen($data) > intdiv(self::MAX_BYTES + 2, 3) * 4 + 1024) {
            throw new WriteRejected(['image is larger than 5 MB']);
        }
        $bytes = base64_decode($data, true);
        if ($bytes === false || $bytes === '') {
            throw new WriteRejected(['image data_base64 is not valid base64']);
        }

        return ExtenderFacade::execute(__METHOD__, $this->payload($bytes, $filename, 'file, ' . strlen($bytes) . ' bytes'), func_get_args());
    }

    /**
     * Writes the file and points the entity's `image` at it. The previous file stays on disk: the
     * caller's transaction may still roll the row back to it, so the caller removes it with
     * discardPrevious() after the commit. If the update fails, the new file is removed.
     *
     * @param string $entity post, category or brand
     * @throws WriteRejected
     */
    public function store(string $entity, int $id, ImagePayload $p): StoredImage
    {
        [$class, $originalKey] = self::target($entity);
        $entities = $this->entityFactory->get($class);
        $current = $entities->get($id);
        if (empty($current)) {
            throw new WriteRejected(["{$entity} {$id} not found"]);
        }
        $previous = (string) ($current->image ?? '');

        $base = $p->baseName !== '' ? $p->baseName : "{$entity}-{$id}";
        [$name, $path] = $this->writeNew($this->rootDir . $this->config->get($originalKey), $base, $p, $previous);

        // The extender runs inside the try too: attach() gets no StoredImage when it throws, so it cannot clean up.
        try {
            $entities->update($id, ['image' => $name]);

            return ExtenderFacade::execute(__METHOD__, new StoredImage($name, $previous), func_get_args());
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
    }

    /**
     * Removes a replaced image and its resizes the way Image::deleteImage() does, unless a row of the
     * same entity still uses that name. Call only after the transaction that replaced it has committed.
     *
     * @param string $entity post, category or brand
     */
    public function discardPrevious(string $entity, string $previous): void
    {
        [$class, $originalKey, $resizedKey] = self::target($entity);
        // The name comes from the database; one with a path part or a leading dot is not unlinked.
        if ($previous === '' || $previous !== basename($previous) || str_starts_with($previous, '.')) {
            ExtenderFacade::execute(__METHOD__, null, func_get_args());

            return;
        }
        if ((int) $this->entityFactory->get($class)->count(['image' => $previous]) > 0) {
            ExtenderFacade::execute(__METHOD__, null, func_get_args());

            return;
        }

        $stem = pathinfo($previous, PATHINFO_FILENAME);
        $extension = pathinfo($previous, PATHINFO_EXTENSION);
        $resizedDir = $this->rootDir . $this->config->get($resizedKey);
        // glob() has no escaping; core names never contain these, so such a name only loses its resizes.
        if (preg_match('/[*?\[\]{}]/', $previous) !== 1) {
            $resized = [
                ...(glob($resizedDir . $stem . '.*x*.' . $extension) ?: []),
                ...(glob($resizedDir . $stem . '.*x*.' . $extension . '.webp') ?: []),
            ];
            foreach ($resized as $file) {
                @unlink($file);
            }
        }
        @unlink($this->rootDir . $this->config->get($originalKey) . $previous);

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /**
     * Runs one write that sets an entity's image, then removes the file that lost: the replaced one
     * after a commit, the new one after a rollback. $write gets a callback that stores the image for
     * an entity id; it must call it inside its transaction, once the row exists.
     *
     * @param string $entity post, category or brand
     * @param callable(\Closure(int): StoredImage): ItemResult $write
     */
    public function attach(string $entity, ImagePayload $p, callable $write): ItemResult
    {
        $stored = null;
        $storeFor = function (int $id) use ($entity, $p, &$stored): StoredImage {
            return $stored = $this->store($entity, $id, $p);
        };
        try {
            $result = $write($storeFor);
        } catch (\Throwable $e) {
            // Whether the transaction committed is unknown here; discardPrevious() keeps a name a row still uses.
            if ($stored instanceof StoredImage) {
                $this->discardQuietly($entity, $stored->name);
            }
            throw $e;
        }

        if ($stored instanceof StoredImage) {
            if ($result->status === ItemResult::ERROR) {
                $this->discardQuietly($entity, $stored->name);
            } elseif ($stored->previous !== $stored->name) {
                $this->discardQuietly($entity, $stored->previous);
            }
        }

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @return string|null the entity's current image name, null when the row does not exist */
    public function currentImage(string $entity, int $id): ?string
    {
        [$class] = self::target($entity);
        $entities = $this->entityFactory->get($class);
        // CategoriesEntity::get() reads a per-request tree that may predate the caller's lock.
        if ($entities instanceof CategoriesEntity) {
            $entities->initCategories();
        }
        $row = $entities->get($id);

        return ExtenderFacade::execute(__METHOD__, empty($row) ? null : (string) ($row->image ?? ''), func_get_args());
    }

    /** A committed write must not turn into an error because an old file could not be removed. */
    private function discardQuietly(string $entity, string $name): void
    {
        try {
            $this->discardPrevious($entity, $name);
        } catch (\Throwable $e) {
            $this->logger->warning('McpServer: image cleanup failed for ' . $entity . ' image ' . $name . ': ' . $e->getMessage());
        }
    }

    /** Host and path only: the query string and user info may carry access tokens. */
    private static function urlSource(string $url): string
    {
        $normalized = ImageUrlValidator::normalize($url);

        return substr((string) parse_url($normalized, PHP_URL_HOST) . (string) parse_url($normalized, PHP_URL_PATH), 0, 500);
    }

    /** @return array{class-string, string, string} entity class, originals dir key, resized dir key */
    private static function target(string $entity): array
    {
        return self::TARGETS[$entity] ?? throw new WriteRejected(['image entity must be post, category or brand']);
    }

    /**
     * Same naming as Image::uploadImage() (name, name_1, name_2...), but created with 'x' so two
     * writers cannot take one name. The entity's current name is skipped even when its file is
     * gone: discardPrevious() of that name would otherwise unlink the new file.
     *
     * @return array{string, string} file name and full path
     */
    private function writeNew(string $dir, string $base, ImagePayload $p, string $current): array
    {
        for ($n = 0; $n <= self::MAX_SUFFIX; $n++) {
            $name = ($n === 0 ? $base : "{$base}_{$n}") . '.' . $p->extension;
            if ($name === $current) {
                continue;
            }
            $path = $dir . $name;
            $handle = @fopen($path, 'xb');
            if ($handle === false) {
                if (file_exists($path)) {
                    continue;
                }
                break;
            }
            $written = fwrite($handle, $p->bytes);
            $closed = fclose($handle);
            if ($written !== strlen($p->bytes) || !$closed) {
                @unlink($path);
                break;
            }

            return [$name, $path];
        }

        throw new WriteRejected(['image: could not save the file on the server']);
    }

    private function payload(string $bytes, string $name, string $source): ImagePayload
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new WriteRejected(['image is larger than 5 MB']);
        }
        // The extension comes from the content, so an HTML or SVG body behind a .jpg URL is refused here.
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || !isset(self::EXTENSIONS[$info[2]]) || $info[0] < 1 || $info[1] < 1) {
            throw new WriteRejected(['image is not an image: use JPEG, PNG, GIF or WebP']);
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new WriteRejected(['image is larger than 40 megapixels']);
        }
        // Matters only on a server that runs image extensions as PHP; the real control is the
        // extension taken from the content type. Cheap enough to keep as a second line.
        if (stripos($bytes, '<?php') !== false) {
            throw new WriteRejected(['image contains PHP code']);
        }

        return new ImagePayload($bytes, self::EXTENSIONS[$info[2]], $this->baseName($name), $source);
    }

    private function baseName(string $name): string
    {
        $name = substr($name, (int) strrpos(strtr($name, '\\', '/'), '/'));
        $name = ltrim($name, '/');
        $dot = strrpos($name, '.');
        if ($dot !== false) {
            $name = substr($name, 0, $dot);
        }
        $slug = preg_replace('/[^a-z0-9_-]+/', '-', $this->translit::translit($name)) ?? '';
        $slug = trim(preg_replace('/-{2,}/', '-', $slug) ?? '', '-_');

        return rtrim(substr($slug, 0, self::MAX_BASE_NAME), '-_');
    }

    /**
     * @return array{status:int, location:?string, body:string}
     * @throws WriteRejected
     */
    private function download(string $url, string $ip): array
    {
        // The host as curl sees it, so the CURLOPT_RESOLVE entry matches and DNS is never asked.
        $url = ImageUrlValidator::normalize($url);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = (int) (parse_url($url, PHP_URL_PORT) ?? 443);

        $body = '';
        $tooLarge = false;
        $curl = curl_init($url);
        if ($curl === false) {
            throw new WriteRejected(['image url could not be downloaded']);
        }
        $options = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // An http(s)_proxy from the environment would resolve the host itself and bypass the pin.
            CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => ['Accept: image/jpeg, image/png, image/gif, image/webp'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
                $body .= $chunk;
                if (strlen($body) > self::MAX_BYTES) {
                    $tooLarge = true;

                    return 0;
                }

                return strlen($chunk);
            },
        ];
        $address = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false) {
            $options[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$address}"];
        }
        // An empty host and port match whatever curl parses out of the URL, so a parser mismatch
        // with parse_url() still cannot reach another address.
        $options[CURLOPT_CONNECT_TO] = ["::{$address}:{$port}"];
        curl_setopt_array($curl, $options);

        $completed = curl_exec($curl) !== false;
        if ($tooLarge || curl_errno($curl) === CURLE_FILESIZE_EXCEEDED) {
            throw new WriteRejected(['image is larger than 5 MB']);
        }
        if (!$completed) {
            // curl's text names addresses and TLS details of the far side; the agent gets a plain refusal.
            $this->logger->warning('McpServer: image download failed', ['host' => $host, 'error' => curl_error($curl)]);
            throw new WriteRejected(['image url could not be downloaded; check that it opens in a browser']);
        }
        $connected = (string) curl_getinfo($curl, CURLINFO_PRIMARY_IP);
        if (@inet_pton($connected) !== @inet_pton($ip)) {
            throw new WriteRejected(['image url connected to an address that was not checked']);
        }
        $location = curl_getinfo($curl, CURLINFO_REDIRECT_URL);

        return [
            'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'location' => is_string($location) && $location !== '' ? $location : null,
            'body' => $body,
        ];
    }
}
