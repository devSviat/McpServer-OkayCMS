<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Sanitizer;

use RuntimeException;

final class AngleBracketReference extends RuntimeException
{
    public const string PROBLEM = 'must not contain &lt;, &gt; or another character reference to "<" or ">"';

    public function __construct()
    {
        parent::__construct(self::PROBLEM);
    }
}
