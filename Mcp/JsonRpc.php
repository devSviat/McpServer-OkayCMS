<?php

namespace Okay\Modules\Sviat\McpServer\Mcp;

final class JsonRpc
{
    public const int PARSE_ERROR = -32700;
    public const int INVALID_REQUEST = -32600;
    public const int METHOD_NOT_FOUND = -32601;
    public const int INVALID_PARAMS = -32602;
    public const int INTERNAL_ERROR = -32603;

    private const int MAX_DEPTH = 32;

    /** @return array<string, mixed>|JsonRpcError */
    public static function decode(string $body): array|JsonRpcError
    {
        try {
            $decoded = json_decode($body, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonRpcError(self::PARSE_ERROR, 'Parse error');
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            return new JsonRpcError(self::INVALID_REQUEST, 'Invalid Request: a single JSON object is expected');
        }

        return $decoded;
    }

    /**
     * @param array<mixed> $result
     * @return array<string, mixed>
     */
    public static function result(int|string $id, array|\stdClass $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    public static function error(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
