<?php

declare(strict_types=1);

namespace Wispr\Quarry;

/** A stable code, so a caller can branch without reading a message. */
final class OrmError extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $fix = null,
    ) {
        parent::__construct($message);
    }
}
