<?php

namespace Eolas\Workflow;

/** Anything that goes wrong between this server and Eolas Cloud. */
class EolasException extends \Exception
{
    /** @var int HTTP status when Eolas Cloud refused a connection or a webhook (401, 402, 403, 404, 429…), else 0. */
    public $httpStatus = 0;

    public static function http(int $status, string $message): self
    {
        $error = new self($message);
        $error->httpStatus = $status;
        return $error;
    }
}
