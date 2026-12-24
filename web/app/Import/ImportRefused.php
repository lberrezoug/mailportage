<?php

namespace App\Import;

use RuntimeException;

/** The whole file is refused; the message is a code that the pages translate. */
final class ImportRefused extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(string $code, public readonly array $details = [])
    {
        parent::__construct($code);
    }
}
