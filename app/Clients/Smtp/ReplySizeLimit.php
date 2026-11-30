<?php

namespace App\Clients\Smtp;

/** Bounds the wire bytes and lines consumed by a single SMTP or LMTP reply. */
final class ReplySizeLimit
{
    private int $lines = 0;

    private int $bytes = 0;

    public function accepts(string $line): bool
    {
        $this->lines++;
        $this->bytes += strlen($line);

        return $this->lines <= 1024 && $this->bytes <= 65536;
    }
}
