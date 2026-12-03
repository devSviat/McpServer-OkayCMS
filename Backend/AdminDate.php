<?php

namespace Okay\Modules\Sviat\McpServer\Backend;

/** Однаковий показ дат на сторінках токенів і журналу. */
final class AdminDate
{
    private const string STORED_FORMAT = 'Y-m-d H:i:s';
    private const string DISPLAY_FORMAT = 'd.m.Y H:i';

    private function __construct() {}

    /** @return string порожній рядок для порожнього чи нерозпізнаного значення */
    public static function display(mixed $value): string
    {
        if (empty($value)) {
            return '';
        }
        $moment = \DateTimeImmutable::createFromFormat(self::STORED_FORMAT, (string) $value);

        return $moment === false ? '' : $moment->format(self::DISPLAY_FORMAT);
    }
}
