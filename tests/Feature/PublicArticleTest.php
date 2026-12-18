<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('the public index lists only published articles from all owners in descending id order with pagination', function () {
    config(['articles.public_index_enabled' => true]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    for ($i = 1; $i <= 21; $i++) {
        ($i % 2 === 0 ? $owner : $other)->articles()->create([
            'title' => "Article $i", 'slug' => "article-$i", 'content' => 'Body', 'is_published' => true,
        ]);
    }
    $owner->articles()->create(['title' => 'Draft', 'content' => 'Secret']);

    $this->get(route('public.articles.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('articles/public-index')
            ->has('articles.data', 20)->where('articles.total', 21)
            ->where('articles.data.0.title', 'Article 21')->where('articles.data.0.slug', 'article-21')
            ->where('articles.data.19.slug', 'article-2')
            ->where('articles.current_page', 1));
    $this->get(route('public.articles.index', ['page' => 2]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('articles.data', 1)
            ->where('articles.data.0.slug', 'article-1')->where('articles.current_page', 2));
});

test('the public index supports an empty list', function () {
    config(['articles.public_index_enabled' => true]);
    $this->get(route('public.articles.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('articles/public-index')->has('articles.data', 0));
});

test('disabling the public index returns 404 but keeps published article URLs available', function () {
    config(['articles.public_index_enabled' => false]);
    $owner = User::factory()->create();
    $article = $owner->articles()->create(['title' => 'Public', 'content' => '', 'is_published' => true]);

    $this->get(route('public.articles.index'))->assertNotFound();
    $this->actingAs($owner)->get(route('public.articles.index'))->assertNotFound();
    $this->get(route('public.articles.show', $article->slug))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('publicIndexEnabled', false));

    config(['articles.public_index_enabled' => true]);
    $this->get(route('public.articles.show', $article->slug))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('publicIndexEnabled', true));
});

test('visitors can read a published article by slug with only public article fields', function () {
    $article = User::factory()->create()->articles()->create([
        'title' => 'Public article', 'content' => '<script>alert(1)</script>',
        'slug' => 'public-article', 'is_published' => true,
    ]);
    $assertPublicArticle = fn (Assert $page) => $page->component('articles/public-show')
        ->where('article.title', 'Public article')->where('article.content', '<script>alert(1)</script>')->where('article.slug', 'public-article')->missing('article.user_id')->missing('article.translations');

    $this->get(route('public.articles.show', $article->slug))->assertOk()->assertInertia($assertPublicArticle);
    $this->actingAs(User::factory()->unverified()->create())
        ->get(route('public.articles.show', $article->slug))->assertOk()->assertInertia($assertPublicArticle);
});

test('draft articles return 404 to guests other users and their owner', function () {
    $owner = User::factory()->create();
    $article = $owner->articles()->create([
        'title' => 'Private draft', 'content' => 'Secret draft body', 'slug' => 'private-draft',
    ]);
    $url = route('public.articles.show', $article->slug);

    $this->get($url)->assertNotFound()->assertDontSee('Secret draft body');
    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    $this->actingAs($owner)->get($url)->assertNotFound();
});

test('unknown article slugs return 404', function () {
    $this->get(route('public.articles.show', 'missing-article'))->assertNotFound();
});

test('only the owner receives the edit destination on a public article page', function () {
    $owner = User::factory()->create();
    $article = $owner->articles()->create([
        'title' => 'Public article', 'content' => '', 'is_published' => true,
    ]);
    $url = route('public.articles.show', $article->slug);

    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('auth.user', null)->where('editableArticleId', null));
    $this->actingAs(User::factory()->create())->get($url)
        ->assertInertia(fn (Assert $page) => $page->where('editableArticleId', null));
    $this->actingAs($owner)->get($url)
        ->assertInertia(fn (Assert $page) => $page->where('editableArticleId', $article->id));
});

test('publishing renaming unpublishing and deletion immediately change public availability', function () {
    $owner = User::factory()->create();
    $article = $owner->articles()->create([
        'title' => 'Article', 'content' => 'Body', 'slug' => 'original-slug',
    ]);
    $originalUrl = route('public.articles.show', 'original-slug');
    $renamedUrl = route('public.articles.show', 'renamed-slug');

    $this->actingAs($owner)->patch(route('articles.update', $article), ['edit_version' => $article->fresh()->edit_version,
        'title' => 'Article', 'content' => 'Body', 'is_published' => true,
    ])->assertRedirect();
    $this->get($originalUrl)->assertOk();

    $this->patch(route('articles.update', $article), ['edit_version' => $article->fresh()->edit_version,
        'title' => 'Article', 'content' => 'Updated body', 'slug' => 'renamed-slug',
    ])->assertRedirect();
    $this->get($originalUrl)->assertNotFound();
    $this->get($renamedUrl)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('article.content', 'Updated body'));

    $this->patch(route('articles.update', $article), ['edit_version' => $article->fresh()->edit_version,
        'title' => 'Article', 'is_published' => false,
    ])->assertRedirect();
    $this->get($renamedUrl)->assertNotFound();
    expect($article->fresh()->is_published)->toBeFalse();

    $this->patch(route('articles.update', $article), ['edit_version' => $article->fresh()->edit_version,
        'title' => 'Article', 'is_published' => true,
    ])->assertRedirect();
    $this->get($renamedUrl)->assertOk();
    $this->delete(route('articles.destroy', $article))->assertRedirect();
    $this->assertModelMissing($article);
    $this->get($renamedUrl)->assertNotFound();
});

test('public readers cannot edit update or delete the article', function () {
    $article = User::factory()->create()->articles()->create([
        'title' => 'Public', 'content' => 'Original', 'slug' => 'public', 'is_published' => true,
    ]);
    $this->get(route('articles.edit', $article))->assertRedirect(route('login'));
    $this->patch(route('articles.update', $article), ['edit_version' => $article->fresh()->edit_version, 'title' => 'Changed'])->assertRedirect(route('login'));
    $this->delete(route('articles.destroy', $article))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create());
    $this->get(route('articles.edit', $article))->assertForbidden();
    $this->patch(route('articles.update', $article), ['edit_version' => $article->fresh()->edit_version, 'title' => 'Changed'])->assertForbidden();
    $this->delete(route('articles.destroy', $article))->assertForbidden();
    expect($article->fresh())->title->toBe('Public')->content->toBe('Original');
});

test('scheduled articles become public exactly at their publication time', function () {
    config(['articles.public_index_enabled' => true]);
    $this->travelTo(now()->startOfMinute());
    $article = User::factory()->create()->articles()->create([
        'title' => 'Scheduled', 'content' => 'Secret', 'is_published' => true,
        'published_at' => now()->addMinute(),
    ]);
    $this->get(route('public.articles.show', $article->slug))->assertNotFound();
    $this->get(route('public.articles.index'))->assertInertia(fn (Assert $page) => $page->where('articles.total', 0));
    $this->travel(1)->minutes();
    $this->get(route('public.articles.show', $article->slug))->assertOk();
    $this->get(route('public.articles.index'))->assertInertia(fn (Assert $page) => $page->where('articles.total', 1));
});

test('publication dates submitted in Japan time are saved in UTC', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('articles.store'), [
        'title' => 'Scheduled', 'is_published' => true, 'published_at' => '2030-01-02T00:30',
    ])->assertSessionHasNoErrors();
    expect($user->articles()->firstOrFail()->published_at->format('Y-m-d H:i'))->toBe('2030-01-01 15:30');
});

test('publication dates are interpreted in the configured business time zone', function () {
    config()->set('app.business_timezone', 'America/New_York');
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('articles.store'), [
        'title' => 'Scheduled', 'is_published' => true, 'published_at' => '2030-01-02T00:30',
    ])->assertSessionHasNoErrors();

    expect($user->articles()->firstOrFail()->published_at->format('Y-m-d H:i'))->toBe('2030-01-02 05:30');
    $this->get(route('articles.index'))->assertInertia(fn (Assert $page) => $page->where('businessTimezone', 'America/New_York'));
});

test('publication rejects skipped and repeated local times', function (string $zone, string $input) {
    config(['app.business_timezone' => $zone]);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('articles.store'), [
        'title' => 'Scheduled', 'is_published' => true, 'published_at' => $input,
    ])->assertSessionHasErrors('published_at');

    expect($user->articles()->exists())->toBeFalse();
})->with([
    'spring gap' => ['America/New_York', '2030-03-10T02:30'],
    'autumn overlap' => ['America/New_York', '2030-11-03T01:30'],
    'half-hour overlap' => ['Australia/Lord_Howe', '2030-04-07T01:45'],
]);

test('editing content preserves either occurrence of an unchanged repeated publication minute', function (string $utc) {
    $user = User::factory()->create();
    $article = $user->articles()->create([
        'title' => 'Article', 'is_published' => true, 'published_at' => $utc,
    ])->refresh();
    config(['app.business_timezone' => 'America/New_York']);
    $data = [
        'title' => 'Article', 'content' => 'Updated body', 'is_published' => true, 'edit_version' => $article->edit_version,
    ];

    $this->actingAs($user)->put(route('articles.update', $article), $data + [
        'published_at' => '2030-11-03T01:31',
    ])->assertSessionHasErrors('published_at');

    $this->put(route('articles.update', $article), $data + [
        'published_at' => '2030-11-03T01:30',
    ])->assertSessionHasNoErrors();

    expect($article->refresh()->content)->toBe('Updated body')
        ->and($article->published_at->format('Y-m-d H:i:s'))->toBe($utc);
})->with(['2030-11-03 05:30:17', '2030-11-03 06:30:42']);

test('publication accepts unique minutes bordering DST transitions', function (string $input, string $utc) {
    config(['app.business_timezone' => 'America/New_York']);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('articles.store'), [
        'title' => 'Scheduled', 'is_published' => true, 'published_at' => $input,
    ])->assertSessionHasNoErrors();

    expect($user->articles()->firstOrFail()->published_at->format('Y-m-d H:i'))->toBe($utc);
})->with([
    ['2030-03-10T01:59', '2030-03-10 06:59'],
    ['2030-03-10T03:00', '2030-03-10 07:00'],
    ['2030-11-03T00:59', '2030-11-03 04:59'],
    ['2030-11-03T02:00', '2030-11-03 07:00'],
]);

test('rescheduling and cancelling publication preserve version protection', function () {
    $user = User::factory()->create();
    $article = $user->articles()->create(['title' => 'Article', 'is_published' => true]);
    $initialVersion = $article->fresh()->edit_version;
    $this->actingAs($user)->put(route('articles.update', $article), [
        'title' => 'Article', 'is_published' => true, 'published_at' => '2035-01-01T09:00', 'edit_version' => $initialVersion,
    ])->assertSessionHasNoErrors();
    $this->get(route('public.articles.show', $article->slug))->assertNotFound();
    $version = $article->fresh()->edit_version;
    expect($version)->toBeGreaterThan(0);
    $this->put(route('articles.update', $article), [
        'title' => 'Article', 'is_published' => false, 'published_at' => '', 'edit_version' => 0,
    ])->assertSessionHasErrors('edit_version');
    $this->put(route('articles.update', $article), [
        'title' => 'Article', 'is_published' => false, 'published_at' => '', 'edit_version' => $version,
    ])->assertSessionHasNoErrors();
    expect($article->fresh()->published_at)->toBeNull();
});

test('invalid publication dates are rejected', function () {
    $this->actingAs(User::factory()->create())->post(route('articles.store'), [
        'title' => 'Invalid', 'is_published' => true, 'published_at' => '2030-02-31T10:00',
    ])->assertSessionHasErrors('published_at');
});

test('the lang query string forces the displayed translation without changing the session locale', function () {
    $article = User::factory()->create()->articles()->create(['title' => 'English title', 'slug' => 'bilingual', 'content' => 'English body', 'is_published' => true]);
    $article->replaceTranslations([
        'en' => ['title' => 'English title', 'content' => 'English body'],
        'ja' => ['title' => '日本語タイトル', 'content' => '日本語本文'],
    ]);

    $this->get(route('public.articles.show', ['article' => 'bilingual', 'lang' => 'ja']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('article.title', '日本語タイトル')->where('article.resolvedLocale', 'ja')->where('locale', 'ja')
            ->where('social.url', route('public.articles.show', ['article' => 'bilingual', 'lang' => 'ja'])));
    $this->get(route('public.articles.show', ['article' => 'bilingual', 'lang' => 'en']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('article.title', 'English title')->where('article.resolvedLocale', 'en')->where('locale', 'en'));
    $this->get(route('public.articles.show', ['article' => 'bilingual', 'lang' => 'fr']))->assertSessionHasErrors('lang');
});
