<?php

namespace Okay\Modules\Sviat\McpServer\Mcp;

use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\AuthenticatorInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\TokenCodec;
use Okay\Modules\Sviat\McpServer\Mcp\Http\IncomingRequest;
use Okay\Modules\Sviat\McpServer\Mcp\Http\OutgoingResponse;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use Psr\Log\LoggerInterface;

/** Порядок перевірок і коди відповідей зафіксовані в специфікації, розділ «Конвеєр запиту». */
class Pipeline
{
    private const string DEFAULT_PROTOCOL_VERSION = '2025-06-18';

    public function __construct(
        private readonly ModuleSettings $settings,
        private readonly AuthenticatorInterface $authenticator,
        private readonly McpTokensHelper $tokens,
        private readonly RateLimiter $limiter,
        private readonly Protocol $protocol,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(IncomingRequest $request, \DateTimeImmutable $now): OutgoingResponse
    {
        $requestId = bin2hex(random_bytes(8));

        try {
            return $this->process($request, $now, $requestId);
        } catch (\Throwable $e) {
            $this->logger->error('MCP request pipeline failed', ['requestId' => $requestId, 'exception' => $e]);

            return self::json(500, ['error' => 'Internal error. Reference: ' . $requestId]);
        }
    }

    private function process(IncomingRequest $request, \DateTimeImmutable $now, string $requestId): OutgoingResponse
    {
        if (!$this->settings->enabled()) {
            return self::plain(404);
        }
        if (!$request->https && !$this->settings->allowHttp()) {
            return self::json(403, ['error' => 'HTTPS is required']);
        }
        if ($request->method !== 'POST') {
            return self::json(405, ['error' => 'Method not allowed'], ['Allow' => 'POST']);
        }

        $origin = $request->headers['origin'] ?? null;
        if ($origin !== null && !in_array($origin, $this->settings->allowedOrigins(), true)) {
            return self::json(403, ['error' => 'Origin not allowed']);
        }

        if (!self::isJson($request->headers['content-type'] ?? '')) {
            return self::json(415, ['error' => 'Content-Type must be application/json']);
        }
        $declared = $request->headers['content-length'] ?? '';
        if (strlen($request->body) > IncomingRequest::MAX_BODY_BYTES
            || (ctype_digit($declared) && (int) $declared > IncomingRequest::MAX_BODY_BYTES)
        ) {
            return self::json(413, ['error' => 'Request body is too large']);
        }

        $timestamp = $now->getTimestamp();
        $token = TokenCodec::extract($request->headers);
        // Бюджет невдач на IP не блокує справжній токен (256 біт, підбір марний): з того ж NAT
        // хтось інший міг його вичерпати. Рішення лише з атомарного hit(), окремого читання немає.
        $reason = 'malformed';
        $principal = TokenCodec::isWellFormed($token) ? $this->authenticator->authenticate($token, $request->ip, $now, $reason) : null;
        if ($principal === null) {
            try {
                $retryAfter = $this->limiter->hit('ipfail:' . $request->ip, $this->settings->rateFailedPerIp(), $timestamp);
            } catch (\Throwable $e) {
                return $this->unavailable($requestId, $e);
            }
            // Поза бюджетом IP рядок у журнал не пишемо: інакше перебір з однієї адреси заливає журнал.
            if ($retryAfter === 0) {
                $this->logger->debug('MCP: автентифікацію відхилено', ['reason' => $reason, 'ip' => $request->ip]);
            }

            return $retryAfter > 0
                ? self::tooManyRequests($retryAfter)
                : self::json(401, ['error' => 'Unauthorized'], ['WWW-Authenticate' => 'Bearer']);
        }

        try {
            $retryAfter = $this->limiter->hit('t:' . $principal->tokenId, $this->settings->ratePerToken(), $timestamp);
        } catch (\Throwable $e) {
            return $this->unavailable($requestId, $e);
        }
        if ($retryAfter > 0) {
            return self::tooManyRequests($retryAfter);
        }

        try {
            return $this->dispatch($request, $principal, $now, $requestId);
        } catch (\Throwable $e) {
            $this->logger->error('MCP request failed', ['requestId' => $requestId, 'exception' => $e]);

            return self::json(200, JsonRpc::error(null, JsonRpc::INTERNAL_ERROR, 'Internal error. Reference: ' . $requestId));
        }
    }

    private function dispatch(IncomingRequest $request, Principal $principal, \DateTimeImmutable $now, string $requestId): OutgoingResponse
    {
        $this->tokens->touch($principal->tokenId, $request->ip, $now);

        $message = JsonRpc::decode($request->body);
        if ($message instanceof JsonRpcError) {
            return self::json(200, JsonRpc::error($message->id, $message->code, $message->message));
        }

        $version = $request->headers['mcp-protocol-version'] ?? self::DEFAULT_PROTOCOL_VERSION;
        if (($message['method'] ?? null) !== 'initialize' && !in_array($version, Protocol::SUPPORTED_VERSIONS, true)) {
            return self::json(400, ['error' => 'Unsupported MCP-Protocol-Version']);
        }

        $reply = $this->protocol->handle($message, $principal, new CallContext($requestId, $request->ip));
        if ($reply === null) {
            return new OutgoingResponse(202, ['Cache-Control' => 'no-store']);
        }

        return self::json(200, $reply);
    }

    private function unavailable(string $requestId, \Throwable $e): OutgoingResponse
    {
        $this->logger->error('MCP rate limiter failed', ['requestId' => $requestId, 'exception' => $e]);

        return self::json(503, ['error' => 'Service unavailable. Reference: ' . $requestId]);
    }

    private static function tooManyRequests(int $retryAfter): OutgoingResponse
    {
        return self::json(429, ['error' => 'Too many requests'], ['Retry-After' => (string) $retryAfter]);
    }

    private static function isJson(string $contentType): bool
    {
        return strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }

    private static function plain(int $status): OutgoingResponse
    {
        return new OutgoingResponse($status, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    private static function json(int $status, array $payload, array $headers = []): OutgoingResponse
    {
        return new OutgoingResponse(
            $status,
            $headers + ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
