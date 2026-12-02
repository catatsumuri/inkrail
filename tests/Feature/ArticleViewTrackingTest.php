<?php

use App\Models\Article;
use App\Models\ArticleReferrer;
use App\Models\User;
use App\Support\ArticleViewTracker;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function publishedArticle(?User $owner = null, string $slug = 'tracked'): Article
{
    return ($owner ?? User::factory()->create())->articles()->create([
        'title' => 'Tracked', 'slug' => $slug, 'content' => 'Body', 'is_published' => true,
    ]);
}

test('a public view is counted and sets a 60 minute cookie for that article', function () {
    $article = publishedArticle();

    $response = $this->get(route('public.articles.show', $article->slug))->assertOk();

    expect($article->fresh()->page_views)->toBe(1);
    $response->assertCookie('article_viewed_'.$article->id);
    $cookie = $response->getCookie('article_viewed_'.$article->id, false);
    expect($cookie->getExpiresTime())->toBeGreaterThan(now()->addMinutes(59)->getTimestamp());
});

test('a repeat view within the window is not counted but another article still is', function () {
    $article = publishedArticle();
    $other = publishedArticle(slug: 'other');

    $this->withCookie('article_viewed_'.$article->id, '1')
        ->get(route('public.articles.show', $article->slug))->assertOk();
    $this->withCookie('article_viewed_'.$article->id, '1')
        ->get(route('public.articles.show', $other->slug))->assertOk();

    expect($article->fresh()->page_views)->toBe(0)->and($other->fresh()->page_views)->toBe(1);
});

test('views are not counted for bots or prefetch requests', function (array $headers) {
    $article = publishedArticle();

    $this->withHeaders($headers)->get(route('public.articles.show', $article->slug))->assertOk();

    expect($article->fresh()->page_views)->toBe(0);
})->with([
    'bot' => [['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']],
    'curl' => [['User-Agent' => 'curl/8.0']],
    'sec-purpose prefetch' => [['Sec-Purpose' => 'prefetch;prerender']],
    'purpose prefetch' => [['Purpose' => 'prefetch']],
]);

test('the owner viewing their own article is not counted', function () {
    $owner = User::factory()->create();
    $article = publishedArticle($owner);

    $this->actingAs($owner)->get(route('public.articles.show', $article->slug))->assertOk();
    expect($article->fresh()->page_views)->toBe(0);

    $this->actingAs(User::factory()->create())->get(route('public.articles.show', $article->slug))->assertOk();
    expect($article->fresh()->page_views)->toBe(1);
});

test('markdown downloads and drafts are not counted', function () {
    config(['articles.markdown_download_enabled' => true]);
    $article = publishedArticle();
    $draft = User::factory()->create()->articles()->create(['title' => 'Draft', 'slug' => 'draft', 'content' => 'x']);

    $this->get(route('public.articles.markdown', $article->slug))->assertOk();
    $this->get(route('public.articles.show', $draft->slug))->assertNotFound();

    expect($article->fresh()->page_views)->toBe(0)->and($draft->fresh()->page_views)->toBe(0);
});

test('a counted view does not touch the article updated_at', function () {
    $article = publishedArticle();
    $before = $article->fresh()->updated_at->getTimestamp();
    $this->travel(2)->hours();

    $this->get(route('public.articles.show', $article->slug))->assertOk();

    expect($article->fresh()->page_views)->toBe(1)->and($article->fresh()->updated_at->getTimestamp())->toBe($before);
});

test('the referrer host is recorded and incremented without duplicating rows', function () {
    $article = publishedArticle();

    $this->withHeaders(['Referer' => 'https://News.Example.com/some/path?x=1'])->get(route('public.articles.show', $article->slug))->assertOk();
    $this->withHeaders(['Referer' => 'https://news.example.com/other'])->get(route('public.articles.show', $article->slug))->assertOk();
    $this->withHeaders(['Referer' => 'https://blog.example.org/'])->get(route('public.articles.show', $article->slug))->assertOk();

    expect($article->fresh()->page_views)->toBe(3);
    expect(ArticleReferrer::where('article_id', $article->id)->pluck('count', 'host')->all())
        ->toEqual(['news.example.com' => 2, 'blog.example.org' => 1]);
});

test('views without a usable referrer are counted but record no referrer', function (?string $referer) {
    $article = publishedArticle();

    $this->withHeaders($referer === null ? [] : ['Referer' => $referer])
        ->get(route('public.articles.show', $article->slug))->assertOk();

    expect($article->fresh()->page_views)->toBe(1)->and(ArticleReferrer::count())->toBe(0);
})->with([
    'absent' => [null],
    'malformed' => ['not a url'],
    'non-http scheme' => ['ftp://files.example.com/x'],
    'javascript scheme' => ['javascript://evil.example.com/%0Aalert(1)'],
    'invalid host characters' => ['https://exa_mple<script>.com/'],
]);

test('new referrer hosts stop being recorded at the per-article cap but existing ones still count', function () {
    $article = publishedArticle();
    ArticleReferrer::factory()->count(ArticleViewTracker::MAX_REFERRER_HOSTS - 1)->create(['article_id' => $article->id]);
    ArticleReferrer::factory()->create(['article_id' => $article->id, 'host' => 'known.example.com', 'count' => 1]);

    $this->withHeaders(['Referer' => 'https://new.example.com/'])->get(route('public.articles.show', $article->slug))->assertOk();
    $this->withHeaders(['Referer' => 'https://known.example.com/'])->get(route('public.articles.show', $article->slug))->assertOk();

    expect($article->fresh()->page_views)->toBe(2)
        ->and(ArticleReferrer::where('article_id', $article->id)->count())->toBe(ArticleViewTracker::MAX_REFERRER_HOSTS)
        ->and(ArticleReferrer::where('host', 'new.example.com')->exists())->toBeFalse()
        ->and(ArticleReferrer::where('host', 'known.example.com')->value('count'))->toBe(2);
});

test('a referrer from this site itself is ignored', function () {
    $article = publishedArticle();

    $this->withHeaders(['Referer' => url('/p/another')])->get(route('public.articles.show', $article->slug))->assertOk();

    expect($article->fresh()->page_views)->toBe(1)->and(ArticleReferrer::count())->toBe(0);
});

test('the owner sees view totals and top referrer hosts but others cannot', function () {
    $owner = User::factory()->create();
    $article = publishedArticle($owner);
    $article->forceFill(['page_views' => 7])->save();
    ArticleReferrer::factory()->create(['article_id' => $article->id, 'host' => 'a.example.com', 'count' => 2]);
    ArticleReferrer::factory()->create(['article_id' => $article->id, 'host' => 'b.example.com', 'count' => 5]);

    $this->actingAs($owner)->get(route('articles.show', $article))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('stats.page_views', 7)
            ->where('stats.referrers.0.host', 'b.example.com')->where('stats.referrers.0.count', 5)
            ->where('stats.referrers.1.host', 'a.example.com'));

    $this->actingAs(User::factory()->create())->get(route('articles.show', $article))->assertForbidden();
});

test('deleting an article removes its referrer rows', function () {
    $article = publishedArticle();
    ArticleReferrer::factory()->create(['article_id' => $article->id]);

    $article->delete();

    expect(ArticleReferrer::count())->toBe(0);
});

test('a tracking failure is reported but the article is still shown, uncounted and without a cookie', function () {
    Exceptions::fake();
    $article = publishedArticle();
    Schema::drop('article_referrers');

    $response = $this->withHeaders(['Referer' => 'https://news.example.com/'])
        ->get(route('public.articles.show', $article->slug))->assertOk();

    Exceptions::assertReported(QueryException::class);
    $response->assertCookieMissing('article_viewed_'.$article->id);
    expect($article->fresh()->page_views)->toBe(0);
});
