<?php

namespace App\Support;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A response sink that keeps only the first bytes written, so an oversized page cannot exhaust memory.
 */
class CappedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    private int $stored = 0;

    public function __construct(private readonly int $limit)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'r+'));
    }

    public function write(string $string): int
    {
        $room = max(0, $this->limit - $this->stored);

        if ($room > 0) {
            $this->stream->write(substr($string, 0, $room));
            $this->stored += min($room, strlen($string));
        }

        return strlen($string);
    }
}
