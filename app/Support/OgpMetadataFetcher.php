<?php

namespace App\Support;

use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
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

                if ($response->redirect()) {
                    $url = $this->absoluteUrl($url, $response->header('Location'));

                    if ($url === null) {
                        return null;
                    }

                    continue;
                }

                if (! $response->successful() || ! preg_match('#^(text/html|application/xhtml\+xml)\b#i', $response->header('Content-Type'))) {
                    return null;
                }

                return $this->parse($url, substr($response->body(), 0, self::MAX_BODY_BYTES));
            }
        } catch (ConnectionException) {
            return null;
        } catch (Throwable $exception) {
            report($exception);
        }

        return null;
    }

    /**
     * Returns the address to connect to, or null when the URL is not a public http(s) URL.
     */
    protected function resolvePublicAddress(string $url): ?string
    {
        $parts = parse_url($url);
        $host = Str::lower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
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
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return null;
            }
        }

        return $addresses[0];
    }

    /**
     * @return list<string>
     */
    protected function lookup(string $host): array
    {
        $records = dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }

    private function request(string $url, string $address, float $seconds): Response
    {
        $parts = parse_url($url) ?: [];
        $host = trim($parts['host'] ?? '', '[]');
        $port = $parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 80);
        $options = ['sink' => new CappedStream(self::MAX_BODY_BYTES)];

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:{$address}"]];
        }

        return Http::connectTimeout(min(5, $seconds))->timeout($seconds)->withoutRedirecting()->withOptions($options)
            ->withUserAgent('Mozilla/5.0 (compatible; InkRail-LinkCard/1.0)')
            ->accept('text/html,application/xhtml+xml')
            ->get($url);
    }

    private function absoluteUrl(string $base, ?string $location): ?string
    {
        if ($location === null || $location === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $parts = parse_url($base) ?: [];
        $scheme = $parts['scheme'] ?? 'https';
        $origin = $scheme.'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        return preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) ? null : $origin.rtrim(dirname($parts['path'] ?? '/'), '/').'/'.$location;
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
