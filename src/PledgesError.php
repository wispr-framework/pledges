<?php

declare(strict_types=1);

namespace Wispr\Pledges;

/** A stable code, so a caller can react without reading a message. */
final class PledgesError extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $fix = null,
    ) {
        parent::__construct($message);
    }
}
