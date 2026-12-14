<?php

use App\Actions\Backup\CreateArticleBackup;
use App\Actions\Backup\CreateArticlePackage;
use App\Actions\Backup\RestoreArticleBackup;
use App\Models\Activity;
use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\ArticleNamespace;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    app()->setLocale('en');
    Storage::fake('package-images');
    config(['articles.image_disk' => 'package-images', 'inertia.ssr.enabled' => false]);
    $this->owner = User::factory()->withUsername('owner')->create();
});

afterEach(function () {
    foreach (temporaryPackages() as $path) {
        @unlink($path);
    }
    temporaryPackages(clear: true);
});

/** @return list<string> */
function temporaryPackages(?string $add = null, bool $clear = false): array
{
    static $paths = [];

    if ($clear) {
        $paths = [];
    }
    if ($add !== null) {
        $paths[] = $add;
    }

    return $paths;
}

function packageOf(Article $article): string
{
    $path = tempnam(sys_get_temp_dir(), 'package-test-');
    app(CreateArticlePackage::class)($article, $path);
    temporaryPackages($path);

    return $path;
}

function uploadOf(string $path): UploadedFile
{
    return new UploadedFile($path, 'package.zip', 'application/zip', null, true);
}

function pngBytes(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
}

function editedPackage(string $path, Closure $edit): string
{
    $copy = tempnam(sys_get_temp_dir(), 'package-edit-');
    copy($path, $copy);
    temporaryPackages($copy);
    $zip = new ZipArchive;
    $zip->open($copy);
    $edit($zip);
    $zip->close();

    return $copy;
}

function editedData(string $path, Closure $edit): string
{
    return editedPackage($path, function (ZipArchive $zip) use ($edit): void {
        $data = json_decode($zip->getFromName('data.json'), true);
        $edit($data);
        $zip->addFromString('data.json', json_encode($data));
    });
}

function ownedArticle(User $owner, array $attributes = []): Article
{
    $article = $owner->articles()->create(['slug' => 'my-article', 'is_published' => true, 'published_at' => now()->subDay(), ...$attributes]);
    $article->replaceTranslations([
        'en' => ['title' => 'English title', 'content' => 'English body'],
        'ja' => ['title' => '日本語タイトル', 'content' => '日本語本文'],
    ]);

    return $article->fresh();
}

function importPackage(User $user, string $path): TestResponse
{
    return test()->actingAs($user)->post(route('articles.package.import'), ['package' => uploadOf($path)]);
}

test('guests cannot export or import a package', function () {
    $article = ownedArticle($this->owner);

    $this->get(route('articles.package.export', $article))->assertRedirect(route('login'));
    $this->post(route('articles.package.import'), ['package' => uploadOf(packageOf($article))])->assertRedirect(route('login'));
});

test('only the owner can export an article package', function () {
    $article = ownedArticle($this->owner);

    $this->actingAs(User::factory()->withUsername('stranger')->create())->get(route('articles.package.export', $article))->assertForbidden();
    $this->actingAs($this->owner)->get(route('articles.package.export', $article))->assertOk()->assertDownload();

    expect(Activity::query()->where('event', 'articles.package_exported')->count())->toBe(1);
});

test('a package holds one article without environment links or the owner', function () {
    $article = ownedArticle($this->owner);
    $article->forceFill(['zenn_repository' => 'me/zenn', 'zenn_branch' => 'main', 'zenn_path' => 'articles/x.md', 'zenn_sha' => str_repeat('a', 40)])->save();

    $zip = new ZipArchive;
    $zip->open(packageOf($article));
    $manifest = json_decode($zip->getFromName('manifest.json'), true);
    $data = json_decode($zip->getFromName('data.json'), true);

    expect($manifest['scope'])->toBe('article')
        ->and($data['articles'])->toHaveCount(1)
        ->and($data['articles'][0])->toMatchArray(['slug' => 'my-article', 'owner' => null, 'zenn_repository' => null, 'zenn_path' => null, 'github_source' => null])
        ->and($data['repository_images'])->toBe([]);
});

test('importing a package into an empty installation creates the article for the importer', function () {
    $article = ownedArticle($this->owner);
    $path = packageOf($article);
    $importer = User::factory()->withUsername('importer')->create();
    Article::query()->delete();

    importPackage($importer, $path)->assertRedirect();

    $imported = Article::query()->where('slug', 'my-article')->sole();
    expect($imported->user_id)->toBe($importer->id)
        ->and($imported->sync_id)->toBe($article->sync_id)
        ->and($imported->is_published)->toBeTrue()
        ->and($imported->translations->pluck('title', 'locale')->all())->toBe(['en' => 'English title', 'ja' => '日本語タイトル'])
        ->and(DB::table('article_revisions')->where('article_id', $imported->id)->count())->toBeGreaterThan(0)
        ->and($imported->zenn_path)->toBeNull();
    expect(Activity::query()->where('event', 'articles.package_imported')->count())->toBe(1);
});

test('a package whose sync id already exists is rejected and nothing changes', function () {
    $article = ownedArticle($this->owner);

    importPackage($this->owner, packageOf($article))->assertSessionHasErrors(['package' => 'This article already exists here. Nothing was imported.']);

    expect(Article::count())->toBe(1)
        ->and(Activity::query()->where('event', 'articles.package_import_rejected')->count())->toBe(1);
});

test('a package whose slug belongs to another article is rejected and nothing changes', function () {
    $path = packageOf(ownedArticle($this->owner));
    Article::query()->delete();
    $other = ownedArticle($this->owner);

    importPackage($this->owner, $path)->assertSessionHasErrors(['package' => 'The slug "my-article" is already used by another article. Nothing was imported.']);

    expect(Article::count())->toBe(1)
        ->and(Article::query()->sole()->id)->toBe($other->id)
        ->and(DB::table('article_revisions')->where('article_id', '!=', $other->id)->count())->toBe(0);
});

test('the importer cannot publish when sandbox-flagged and other namespaces are ignored', function () {
    $article = ownedArticle($this->owner);
    $path = editedData(packageOf($article), function (array &$data): void {
        $data['articles'][0]['namespace'] = 'docs';
    });
    Article::query()->delete();
    $importer = User::factory()->withUsername('limited')->create(['is_sandbox' => true]);

    importPackage($importer, $path)->assertRedirect();

    $imported = Article::query()->sole();
    expect($imported->is_published)->toBeFalse()
        ->and($imported->published_at)->toBeNull()
        ->and($imported->namespace_id)->toBeNull()
        ->and(ArticleNamespace::query()->where('slug', 'docs')->exists())->toBeFalse();
});

test('a sandbox document stays a sandbox draft', function () {
    $article = $this->owner->articles()->create(['slug' => 'sandbox-note']);
    $article->namespace()->associate(ArticleNamespace::query()->where('slug', 'sandbox')->sole())->save();
    $article->replaceTranslations(['ja' => ['title' => 'Note', 'content' => 'Body']]);
    $path = packageOf($article->fresh());
    Article::query()->delete();

    importPackage($this->owner, $path)->assertRedirect();

    $imported = Article::query()->sole();
    expect($imported->isSandbox())->toBeTrue()
        ->and($imported->is_published)->toBeFalse();
});

test('images used by the article travel with the package', function () {
    $bytes = pngBytes();
    $name = hash('sha256', $bytes).'.png';
    Storage::disk('package-images')->put('article-images/'.$name, $bytes);
    ArticleImage::factory()->create(['user_id' => $this->owner->id, 'path' => $name, 'size' => strlen($bytes)]);
    $article = ownedArticle($this->owner);
    $article->replaceTranslations(['en' => ['title' => 'With image', 'content' => "![x](/images/{$name})"]]);
    $path = packageOf($article->fresh());
    Article::query()->delete();
    ArticleImage::query()->delete();
    Storage::disk('package-images')->delete('article-images/'.$name);
    $importer = User::factory()->withUsername('importer')->create();

    importPackage($importer, $path)->assertRedirect();

    expect(Storage::disk('package-images')->get('article-images/'.$name))->toBe($bytes)
        ->and(ArticleImage::query()->where('path', $name)->sole()->user_id)->toBe($importer->id);
});

test('a damaged image rejects the import before anything is written', function () {
    $bytes = pngBytes();
    $name = hash('sha256', $bytes).'.png';
    Storage::disk('package-images')->put('article-images/'.$name, $bytes);
    ArticleImage::factory()->create(['user_id' => $this->owner->id, 'path' => $name, 'size' => strlen($bytes)]);
    $article = ownedArticle($this->owner);
    $article->replaceTranslations(['en' => ['title' => 'With image', 'content' => "![x](/images/{$name})"]]);
    $path = editedPackage(packageOf($article->fresh()), fn (ZipArchive $zip) => $zip->addFromString('_files/'.$name, 'tampered'));
    Article::query()->delete();
    ArticleImage::query()->delete();
    Storage::disk('package-images')->delete('article-images/'.$name);

    importPackage($this->owner, $path)->assertSessionHasErrors('package');

    expect(Article::count())->toBe(0)
        ->and(Storage::disk('package-images')->allFiles())->toBe([]);
});

test('a failure while writing leaves no article and no image files behind', function () {
    $bytes = pngBytes();
    $name = hash('sha256', $bytes).'.png';
    Storage::disk('package-images')->put('article-images/'.$name, $bytes);
    ArticleImage::factory()->create(['user_id' => $this->owner->id, 'path' => $name, 'size' => strlen($bytes)]);
    $article = ownedArticle($this->owner);
    $article->replaceTranslations(['en' => ['title' => 'With image', 'content' => "![x](/images/{$name})"]]);
    $path = packageOf($article->fresh());
    Article::query()->delete();
    ArticleImage::query()->delete();
    Storage::disk('package-images')->delete('article-images/'.$name);
    DB::unprepared('CREATE TRIGGER fail_image BEFORE INSERT ON article_images BEGIN SELECT RAISE(ABORT, "boom"); END');

    importPackage($this->owner, $path)->assertSessionHasErrors(['package' => 'The article package could not be imported.']);

    expect(Article::count())->toBe(0)
        ->and(Storage::disk('package-images')->allFiles())->toBe([]);
});

test('invalid packages are rejected before anything is written', function (Closure $mutate) {
    $path = $mutate(packageOf(ownedArticle($this->owner)));
    Article::query()->delete();

    importPackage($this->owner, $path)->assertSessionHasErrors(['package' => 'The file is not a valid InkRail article package.']);

    expect(Article::count())->toBe(0);
})->with([
    'invalid slug' => [fn (string $path) => editedData($path, function (array &$data): void {
        $data['articles'][0]['slug'] = '../Bad Slug';
    })],
    'unknown locale' => [fn (string $path) => editedData($path, function (array &$data): void {
        $data['articles'][0]['translations'][0]['locale'] = 'fr';
    })],
    'two articles' => [fn (string $path) => editedData($path, function (array &$data): void {
        $data['articles'][] = $data['articles'][0];
    })],
    'repository images' => [fn (string $path) => editedData($path, function (array &$data): void {
        $data['repository_images'] = [['path' => 'a.png']];
    })],
    'bad sync id' => [fn (string $path) => editedData($path, function (array &$data): void {
        $data['articles'][0]['sync_id'] = 'not-a-uuid';
    })],
    'malformed data' => [fn (string $path) => editedPackage($path, fn (ZipArchive $zip) => $zip->addFromString('data.json', '{nope'))],
    'a full backup scope' => [fn (string $path) => editedPackage($path, function (ZipArchive $zip): void {
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $manifest['scope'] = 'all';
        $zip->addFromString('manifest.json', json_encode($manifest));
    })],
]);

test('an archive with an unexpected entry name is rejected', function () {
    $path = editedPackage(packageOf(ownedArticle($this->owner)), fn (ZipArchive $zip) => $zip->addFromString('../evil.php', 'x'));
    Article::query()->delete();

    importPackage($this->owner, $path)->assertSessionHasErrors(['package' => 'The article package contains an unexpected file.']);

    expect(Article::count())->toBe(0);
});

test('a file that is not a zip is rejected', function () {
    $path = tempnam(sys_get_temp_dir(), 'package-test-');
    file_put_contents($path, 'plain text');
    temporaryPackages($path);

    importPackage($this->owner, $path)->assertSessionHasErrors('package');
});

test('a full backup cannot be imported as a package and a package cannot be restored as a backup', function () {
    $article = ownedArticle($this->owner);
    $package = packageOf($article);
    $backup = tempnam(sys_get_temp_dir(), 'package-backup-');
    app(CreateArticleBackup::class)($backup);
    temporaryPackages($backup);
    Article::query()->delete();

    importPackage($this->owner, $backup)->assertSessionHasErrors('package');
    expect(fn () => app(RestoreArticleBackup::class)($package))->toThrow(RuntimeException::class, 'single-article package');
    expect(Article::count())->toBe(0);
});

test('an oversized or crowded archive is rejected', function () {
    $path = editedPackage(packageOf(ownedArticle($this->owner)), function (ZipArchive $zip): void {
        for ($i = 0; $i <= 500; $i++) {
            $zip->addFromString('_files/'.hash('sha256', (string) $i).'.png', 'x');
        }
    });
    Article::query()->delete();

    importPackage($this->owner, $path)->assertSessionHasErrors(['package' => 'The article package has too many files.']);
});

function packageWithImage(User $owner): array
{
    $bytes = pngBytes();
    $name = hash('sha256', $bytes).'.png';
    Storage::disk('package-images')->put('article-images/'.$name, $bytes);
    ArticleImage::factory()->create(['user_id' => $owner->id, 'path' => $name, 'size' => strlen($bytes)]);
    $article = ownedArticle($owner);
    $article->replaceTranslations(['en' => ['title' => 'With image', 'content' => "![x](/images/{$name})"]]);
    $path = packageOf($article->fresh());
    Article::query()->delete();

    return [$path, $name, $bytes];
}

test('importing never changes an image that already exists', function () {
    [$path, $name] = packageWithImage($this->owner);
    $original = ArticleImage::query()->where('path', $name)->sole();
    $original->forceFill(['updated_at' => '2020-01-01 00:00:00'])->saveQuietly();
    $importer = User::factory()->withUsername('importer')->create();

    importPackage($importer, $path)->assertRedirect();

    $image = ArticleImage::query()->where('path', $name)->sole();
    expect($image->user_id)->toBe($this->owner->id)
        ->and($image->updated_at->toDateTimeString())->toBe('2020-01-01 00:00:00');
});

test('an image that disagrees with its declared type, size or extension is rejected', function (Closure $mutate) {
    [$path, $name, $bytes] = packageWithImage($this->owner);
    $path = $mutate($path, $name, $bytes);
    ArticleImage::query()->delete();

    importPackage($this->owner, $path)->assertSessionHasErrors('package');

    expect(Article::count())->toBe(0);
})->with([
    'declared mime' => [fn (string $path) => editedData($path, function (array &$data): void {
        $data['images'][0]['mime'] = 'image/jpeg';
    })],
    'declared size' => [fn (string $path) => editedData($path, function (array &$data): void {
        $data['images'][0]['size'] = 1;
    })],
    'extension' => [fn (string $path, string $name, string $bytes) => editedPackage($path, function (ZipArchive $zip) use ($name, $bytes): void {
        $renamed = str_replace('.png', '.jpg', $name);
        $zip->addFromString('_files/'.$renamed, $bytes);
        $data = json_decode($zip->getFromName('data.json'), true);
        $data['images'][0]['path'] = $renamed;
        $zip->addFromString('data.json', json_encode($data));
    })],
]);

test('an oversized data file is rejected', function () {
    $path = editedPackage(packageOf(ownedArticle($this->owner)), fn (ZipArchive $zip) => $zip->addFromString('data.json', str_repeat(' ', 10_485_761)));
    Article::query()->delete();

    importPackage($this->owner, $path)->assertSessionHasErrors(['package' => 'The article text and edit history are 10.01 MiB, over the 10 MiB limit.']);
});

test('the data file limit follows the configuration', function () {
    $path = packageOf(ownedArticle($this->owner));
    Article::query()->delete();

    config(['articles.package_max_data_bytes' => 100]);
    importPackage($this->owner, $path)->assertSessionHasErrors('package');
    expect(Article::count())->toBe(0);

    config(['articles.package_max_data_bytes' => 52_428_800]);
    $large = editedPackage($path, function (ZipArchive $zip): void {
        $zip->addFromString('data.json', $zip->getFromName('data.json').str_repeat(' ', 10_485_760));
    });
    importPackage($this->owner, $large)->assertSessionHasNoErrors();
    expect(Article::count())->toBe(1);
});

test('a package with oversized images names the limit it exceeds', function (int $count, int $bytes, string $message) {
    $path = editedPackage(packageOf(ownedArticle($this->owner)), function (ZipArchive $zip) use ($count, $bytes): void {
        foreach (range(1, $count) as $index) {
            $zip->addFromString('_files/'.hash('sha256', (string) $index).'.png', str_repeat("\0", $bytes));
        }
    });
    Article::query()->delete();

    importPackage($this->owner, $path)->assertSessionHasErrors(['package' => $message]);

    expect(Article::count())->toBe(0);
})->with([
    'one image' => [1, 5_242_881, 'An image in the article package is 5.01 MiB, over the 5 MiB limit.'],
    'everything unpacked' => [21, 5_242_880, 'The article package unpacks to 105.01 MiB, over the 100 MiB limit.'],
]);

test('revision authors named in a package are not matched to local users', function () {
    $path = editedData(packageOf(ownedArticle($this->owner)), function (array &$data): void {
        $data['articles'][0]['revisions'][0]['user'] = 'owner';
    });
    Article::query()->delete();

    importPackage(User::factory()->withUsername('importer')->create(), $path)->assertRedirect();

    expect(DB::table('article_revisions')->whereNotNull('user_id')->count())->toBe(0);
});

test('a package carries no usernames for revisions', function () {
    $article = ownedArticle($this->owner);
    DB::table('article_revisions')->where('article_id', $article->id)->update(['user_id' => $this->owner->id]);

    $zip = new ZipArchive;
    $zip->open(packageOf($article));
    $revisions = json_decode($zip->getFromName('data.json'), true)['articles'][0]['revisions'];

    expect(array_filter(array_column($revisions, 'user')))->toBe([]);
});
