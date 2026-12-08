<?php
declare(strict_types=1);

namespace Leads;

/** A Telnyx API error: HTTP status and Telnyx error code (for example 40300 = the recipient opted out). */
final class TelnyxError extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly string $telnyxCode)
    {
        parent::__construct($message);
    }
}
