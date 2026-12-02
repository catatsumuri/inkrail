<?php

namespace App\Support;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A response sink that accepts at most a fixed number of bytes. Once full it reports a short write,
 * which makes cURL abort the transfer instead of downloading the rest of an oversized page.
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
        $room = $this->limit - $this->stored;

        if ($room <= 0) {
            return 0;
        }

        $this->stream->write(substr($string, 0, $room));
        $this->stored += min($room, strlen($string));

        return strlen($string) <= $room ? strlen($string) : $room;
    }

    public function isFull(): bool
    {
        return $this->stored >= $this->limit;
    }

    public function contents(): string
    {
        $this->stream->rewind();

        return $this->stream->getContents();
    }
}
