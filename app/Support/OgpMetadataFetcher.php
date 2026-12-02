<?php

namespace App\Support;

use DOMDocument;
use DOMXPath;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Fetches Open Graph metadata for link cards. The target is user-controlled, so every hop is
 * restricted to public http(s) hosts and the connection is pinned to the validated address.
 */
class OgpMetadataFetcher
{
    private const MAX_REDIRECTS = 3;

    private const MAX_BODY_BYTES = 524288;

    private const TOTAL_SECONDS = 8;

    /**
     * @return array{title: string, description: ?string, image: ?string}|null
     */
    public function fetch(string $url): ?array
    {
        $deadline = microtime(true) + self::TOTAL_SECONDS;

        try {
            for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                $address = $this->resolvePublicAddress($url);

                if ($address === null) {
                    return null;
                }

                $remaining = $deadline - microtime(true);

                if ($remaining <= 0.5) {
                    return null;
                }

                $response = $this->request($url, $address, $remaining);

                if ($response === null) {
                    return null;
                }

                if ($response['status'] >= 300 && $response['status'] < 400) {
                    $url = $this->absoluteUrl($url, $response['location']);

                    if ($url === null) {
                        return null;
                    }

                    continue;
                }

                if ($response['status'] < 200 || $response['status'] >= 300 || ! preg_match('#^(text/html|application/xhtml\+xml)\b#i', $response['type'])) {
                    return null;
                }

                return $this->parse($url, $response['body']);
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return null;
    }

    /**
     * Returns the address to connect to, or null when the URL is not a public http(s) URL on a web port.
     */
    protected function resolvePublicAddress(string $url): ?string
    {
        $parts = parse_url($url) ?: [];
        $host = Str::lower(trim($parts['host'] ?? '', '[]'));
        $scheme = $parts['scheme'] ?? null;

        if (! extension_loaded('curl') || ! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        if (isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80)) {
            return null;
        }

        if (in_array($host, ['localhost', 'localhost.localdomain'], true) || str_ends_with($host, '.localhost')) {
            return null;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->lookup($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (! $this->isGloballyReachable($address)) {
                return null;
            }
        }

        return $addresses[0];
    }

    private function isGloballyReachable(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $packed = inet_pton($address);

        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }

        $prefix = substr($packed, 0, 12);

        return $prefix !== "\x00\x64\xff\x9b".str_repeat("\0", 8)
            && $prefix !== str_repeat("\0", 10)."\xff\xff";
    }

    /**
     * @return list<string>
     */
    protected function lookup(string $host): array
    {
        $records = dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }

    /**
     * Sends one request pinned to the validated address. A page larger than the cap is cut off
     * by aborting the transfer, and the part received so far is still used.
     *
     * @return array{status: int, type: string, location: ?string, body: string}|null
     */
    private function request(string $url, string $address, float $seconds): ?array
    {
        $parts = parse_url($url) ?: [];
        $host = trim($parts['host'] ?? '', '[]');
        $port = $parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 80);
        $sink = new CappedStream(self::MAX_BODY_BYTES);
        $received = null;
        $options = [
            'sink' => $sink,
            'on_headers' => function (ResponseInterface $response) use (&$received): void {
                $received = $response;
            },
            'proxy' => '',
            'curl' => [],
        ];

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $pinned = str_contains($address, ':') ? "[{$address}]" : $address;
            $options['curl'][CURLOPT_RESOLVE] = ["{$host}:{$port}:{$pinned}"];
        }

        try {
            $response = Http::connectTimeout(min(5, $seconds))->timeout($seconds)->withoutRedirecting()->withOptions($options)
                ->withUserAgent('Mozilla/5.0 (compatible; InkRail-LinkCard/1.0)')
                ->accept('text/html,application/xhtml+xml')
                ->get($url)->toPsrResponse();
            $body = $sink->isFull() ? $sink->contents() : (string) $response->getBody();
        } catch (ConnectionException) {
            if ($received === null || ! $sink->isFull()) {
                return null;
            }

            $response = $received;
            $body = $sink->contents();
        }

        return [
            'status' => $response->getStatusCode(),
            'type' => $response->getHeaderLine('Content-Type'),
            'location' => $response->getHeaderLine('Location') ?: null,
            'body' => substr($body, 0, self::MAX_BODY_BYTES),
        ];
    }

    private function absoluteUrl(string $base, ?string $reference): ?string
    {
        if ($reference === null || $reference === '') {
            return null;
        }

        try {
            $resolved = UriResolver::resolve(new Uri($base), new Uri($reference));
        } catch (Throwable) {
            return null;
        }

        return in_array($resolved->getScheme(), ['http', 'https'], true) ? (string) $resolved : null;
    }

    /**
     * @return array{title: string, description: ?string, image: ?string}|null
     */
    private function parse(string $url, string $html): ?array
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR);
        libxml_clear_errors();

        if (! $loaded) {
            return null;
        }

        $xpath = new DOMXPath($dom);
        $title = $this->meta($xpath, 'property', 'og:title') ?? $this->text($xpath, '//title');

        if ($title === null) {
            return null;
        }

        $image = $this->meta($xpath, 'property', 'og:image');
        $image = $image === null ? null : $this->absoluteUrl($url, $image);

        return [
            'title' => Str::limit($title, 200, ''),
            'description' => ($description = $this->meta($xpath, 'property', 'og:description') ?? $this->meta($xpath, 'name', 'description')) === null ? null : Str::limit($description, 300, ''),
            'image' => $image,
        ];
    }

    private function meta(DOMXPath $xpath, string $attribute, string $value): ?string
    {
        $nodes = $xpath->query("//meta[@{$attribute}='{$value}']/@content");

        return $this->clean($nodes === false ? null : $nodes->item(0)?->nodeValue);
    }

    private function text(DOMXPath $xpath, string $expression): ?string
    {
        $nodes = $xpath->query($expression);

        return $this->clean($nodes === false ? null : $nodes->item(0)?->nodeValue);
    }

    private function clean(?string $value): ?string
    {
        $value = Str::squish((string) $value);

        return $value === '' ? null : $value;
    }
}
