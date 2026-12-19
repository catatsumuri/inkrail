<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('the dashboard lists the top viewed articles and referrers of the user only', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $low = $user->articles()->create(['title' => 'Low', 'slug' => 'low', 'content' => 'x', 'is_published' => true]);
    $high = $user->articles()->create(['title' => 'High', 'slug' => 'high', 'content' => 'x', 'is_published' => true]);
    $user->articles()->create(['title' => 'Unseen', 'slug' => 'unseen', 'content' => 'x']);
    $foreign = $other->articles()->create(['title' => 'Foreign', 'slug' => 'foreign', 'content' => 'x', 'is_published' => true]);
    $low->forceFill(['page_views' => 2])->save();
    $high->forceFill(['page_views' => 9])->save();
    $foreign->forceFill(['page_views' => 99])->save();
    foreach ([[$low, 'a.example', 2], [$high, 'a.example', 3], [$high, 'b.example', 1], [$foreign, 'c.example', 50]] as [$article, $host, $count]) {
        $article->referrers()->create(['host' => $host, 'count' => $count]);
    }

    $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn ($page) => $page
        ->where('analytics.topArticles.0.title', 'High')
        ->where('analytics.topArticles.1.title', 'Low')
        ->has('analytics.topArticles', 2)
        ->where('analytics.topReferrers', [['host' => 'a.example', 'count' => 5], ['host' => 'b.example', 'count' => 1]]));
});

test('top articles are loaded without article bodies', function () {
    $user = User::factory()->create();
    $article = $user->articles()->create(['title' => 'Heavy', 'slug' => 'heavy', 'content' => 'BODY', 'is_published' => true]);
    $article->forceFill(['page_views' => 1])->save();

    DB::enableQueryLog();
    $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('analytics.topArticles.0.title', 'Heavy'));
    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'from "article_translations"') || str_contains($sql, 'from `article_translations`'));

    expect($queries->contains(fn ($sql) => ! str_contains($sql, 'content') && str_contains($sql, 'title')))->toBeTrue();
});
