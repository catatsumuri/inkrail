<?php

use App\Support\CappedStream;
use App\Support\OgpMetadataFetcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Cache::flush());

function ogpPage(string $head): string
{
    return "<html><head>{$head}</head><body>Body</body></html>";
}

test('it returns open graph metadata and resolves a relative image against the page', function () {
    Http::fake(['*' => Http::response(ogpPage('<title>Plain</title><meta property="og:title" content="  Card  title "><meta property="og:description" content="Summary"><meta property="og:image" content="/img/card.png">'), 200, ['Content-Type' => 'text/html; charset=utf-8'])]);

    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/blog/post']))
        ->assertOk()->assertExactJson(['title' => 'Card title', 'description' => 'Summary', 'image' => 'https://93.184.216.34/img/card.png']);
});

test('it falls back to the title tag and meta description', function () {
    Http::fake(['*' => Http::response(ogpPage('<title>Plain title</title><meta name="description" content="Plain summary">'), 200, ['Content-Type' => 'text/html'])]);

    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/']))
        ->assertOk()->assertExactJson(['title' => 'Plain title', 'description' => 'Plain summary', 'image' => null]);
});

test('it drops images that are not http or https', function () {
    Http::fake(['*' => Http::response(ogpPage('<title>T</title><meta property="og:image" content="javascript:alert(1)">'), 200, ['Content-Type' => 'text/html'])]);

    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/']))->assertOk()->assertJsonPath('image', null);
});

test('it refuses non-public and malformed targets without sending a request', function (string $url) {
    Http::fake();

    $this->getJson(route('ogp', ['url' => $url]))->assertNotFound();

    Http::assertNothingSent();
})->with([
    'localhost' => 'http://localhost/',
    'subdomain of localhost' => 'http://app.localhost/',
    'loopback' => 'http://127.0.0.1/',
    'private range' => 'http://10.0.0.5/',
    'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
    'ipv6 loopback' => 'http://[::1]/',
    'embedded credentials' => 'http://user:pass@93.184.216.34/',
]);

test('it rejects missing, non-http and oversized urls', function (array $query) {
    Http::fake();

    $this->getJson(route('ogp', $query))->assertUnprocessable()->assertJsonValidationErrors('url');

    Http::assertNothingSent();
})->with([
    'missing' => [[]],
    'ftp' => [['url' => 'ftp://93.184.216.34/file']],
    'javascript' => [['url' => 'javascript:alert(1)']],
    'too long' => [['url' => 'https://93.184.216.34/'.str_repeat('a', 2050)]],
]);

test('it refuses a hostname that resolves to a private address', function () {
    Http::fake();
    app()->bind(OgpMetadataFetcher::class, fn () => new class extends OgpMetadataFetcher
    {
        protected function lookup(string $host): array
        {
            return ['93.184.216.34', '10.0.0.7'];
        }
    });

    $this->getJson(route('ogp', ['url' => 'https://rebind.example.test/']))->assertNotFound();

    Http::assertNothingSent();
});

test('it follows a redirect to a public host but refuses one to a private host', function () {
    Http::fake([
        '93.184.216.34/old' => Http::response('', 301, ['Location' => 'https://93.184.216.35/new']),
        '93.184.216.35/new' => Http::response(ogpPage('<title>Moved</title>'), 200, ['Content-Type' => 'text/html']),
        '93.184.216.34/internal' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']),
    ]);

    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/old']))->assertOk()->assertJsonPath('title', 'Moved');
    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/internal']))->assertNotFound();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254.169.254'));
});

test('it stops after too many redirects', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://93.184.216.34/loop'])]);

    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/loop']))->assertNotFound();

    Http::assertSentCount(4);
});

test('it returns 404 for non-html or failing responses', function (int $status, string $type) {
    Http::fake(['*' => Http::response('{"a":1}', $status, ['Content-Type' => $type])]);

    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/x']))->assertNotFound();
})->with([
    'json' => [200, 'application/json'],
    'server error' => [500, 'text/html'],
]);

test('it caches successful and failed lookups', function () {
    Http::fake(['93.184.216.34/ok' => Http::response(ogpPage('<title>Ok</title>'), 200, ['Content-Type' => 'text/html']), '*' => Http::response('', 500)]);

    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/ok']))->assertOk();
    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/ok']))->assertOk();
    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/bad']))->assertNotFound();
    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/bad']))->assertNotFound();

    Http::assertSentCount(2);
});

test('it is rate limited', function () {
    Http::fake(['*' => Http::response('', 500)]);

    foreach (range(1, 60) as $i) {
        $this->getJson(route('ogp', ['url' => "https://93.184.216.34/{$i}"]))->assertNotFound();
    }

    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/over']))->assertTooManyRequests();
});

test('the response sink keeps only the first bytes of an oversized body', function () {
    $sink = new CappedStream(10);

    expect($sink->write('0123456'))->toBe(7)->and($sink->write('789abcdef'))->toBe(9);
    $sink->rewind();

    expect($sink->getContents())->toBe('0123456789');
});

test('it still answers when the cache is unavailable', function () {
    Http::fake(['*' => Http::response(ogpPage('<title>Cache down</title>'), 200, ['Content-Type' => 'text/html'])]);
    Cache::shouldReceive('get')->andThrow(new RuntimeException('database is locked'));
    Cache::shouldReceive('put')->andThrow(new RuntimeException('database is locked'));
    Exceptions::fake();

    $this->getJson(route('ogp', ['url' => 'https://93.184.216.34/']))->assertOk()->assertJsonPath('title', 'Cache down');

    Exceptions::assertReported(RuntimeException::class);
});
