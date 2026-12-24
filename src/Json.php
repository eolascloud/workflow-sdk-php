<?php

namespace Eolas\Workflow;

/** @internal */
class Json
{
    /** @param mixed $value */
    public static function encode($value): string
    {
        // Text that isn't valid UTF-8 is repaired instead of failing the whole message.
        $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new EolasException('These values can\'t be sent as JSON: ' . json_last_error_msg());
        }
        return $json;
    }

    public static function decode(string $json): ?array
    {
        $value = json_decode($json, true);
        return is_array($value) ? $value : null;
    }
}
