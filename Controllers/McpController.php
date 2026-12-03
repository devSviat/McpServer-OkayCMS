<?php

namespace Okay\Modules\Sviat\McpServer\Controllers;

use Okay\Core\Response;
use Okay\Modules\Sviat\McpServer\Mcp\Http\IncomingRequest;
use Okay\Modules\Sviat\McpServer\Mcp\Http\OutgoingResponse;
use Okay\Modules\Sviat\McpServer\Mcp\Pipeline;

/** Не наслідує AbstractController: точка входу не ініціалізує дизайн, мови й валюти магазину. */
class McpController
{
    public function handle(Response $response, Pipeline $pipeline): void
    {
        $outgoing = $pipeline->handle(IncomingRequest::fromGlobals(), new \DateTimeImmutable());

        $this->send($response, $outgoing);
    }

    /**
     * Драйвер RESPONSE_JSON у sendContent() дописує Cache-Control: must-revalidate з replace=true
     * після заголовків викликача (а на стоку й Content-Type). Тому після sendHeaders() ці два
     * заголовки виставляються напряму, а тіло йде через sendStream(), що глушить sendContent().
     */
    private function send(Response $response, OutgoingResponse $outgoing): void
    {
        $response->setStatusCode($outgoing->status)->setContentType(RESPONSE_JSON);
        foreach ($outgoing->headers as $name => $value) {
            $response->addHeader($name . ': ' . $value);
        }
        $response->sendHeaders();

        foreach (['Cache-Control', 'Content-Type'] as $name) {
            if (isset($outgoing->headers[$name])) {
                header($name . ': ' . $outgoing->headers[$name], true);
            }
        }

        $response->sendStream($outgoing->body ?? '');
    }
}
