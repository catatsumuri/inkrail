<?php

use App\Actions\Backup\CreateArticleBackup;
use App\Models\ArticleImage;
use App\Models\User;
use App\Support\RepositoryImageStore;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->backupDirectory = sys_get_temp_dir().'/backup-write-failure-'.Str::uuid();
    File::ensureDirectoryExists($this->backupDirectory);
    $this->backupPath = $this->backupDirectory.'/backup.zip';
});

afterEach(function () {
    File::deleteDirectory($this->backupDirectory);
});

test('an entry write failure fails the backup without replacing an existing output or leaving temporary files', function (string $entry) {
    Storage::fake('backup-images');
    config(['articles.image_disk' => 'backup-images']);
    $owner = User::factory()->create();
    $image = ArticleImage::factory()->for($owner)->create(['path' => 'tracked.png']);
    $untracked = hash('sha256', 'untracked').'.png';
    $owner->articles()->create([])->replaceTranslations(['en' => ['title' => 'Note', 'content' => "![image](/images/{$untracked})"]]);
    $disk = Storage::disk('backup-images');
    $disk->put($image->storagePath(), 'tracked');
    $disk->put(ArticleImage::DIRECTORY.'/'.$untracked, 'untracked');
    $disk->put(RepositoryImageStore::DIRECTORY.'/diagram.png', 'repository');
    File::put($this->backupPath, 'existing backup');
    $zip = Mockery::mock(ZipArchive::class)->makePartial();
    $zip->shouldReceive('addFromString')->with($entry, Mockery::any())->once()->andReturn(false);
    $this->instance(ZipArchive::class, $zip);

    $this->artisan('articles:backup', ['--output' => $this->backupPath])
        ->expectsOutputToContain('Failed to add zip entry: '.$entry)
        ->assertFailed();

    expect(File::get($this->backupPath))->toBe('existing backup');
    expect(array_map('basename', File::allFiles($this->backupDirectory)))->toBe(['backup.zip']);
})->with([
    'uploaded image' => ['_files/tracked.png'],
    'untracked image' => ['_files/'.hash('sha256', 'untracked').'.png'],
    'repository image' => ['_repository_files/diagram.png'],
    'manifest' => ['manifest.json'],
    'data' => ['data.json'],
]);

test('a ZIP finalization failure fails the command and removes the unfinished archive', function () {
    $zip = Mockery::mock(ZipArchive::class)->makePartial();
    $zip->shouldReceive('close')->andReturn(false);
    $this->instance(ZipArchive::class, $zip);

    $this->artisan('articles:backup', ['--output' => $this->backupPath])
        ->expectsOutputToContain('Failed to save zip: '.$this->backupPath)
        ->assertFailed();

    expect(File::exists($this->backupPath))->toBeFalse();
    expect(File::allFiles($this->backupDirectory))->toBeEmpty();
});

test('cleanup failures do not hide the original entry write failure', function () {
    $zip = Mockery::mock(ZipArchive::class)->makePartial();
    $zip->shouldReceive('addFromString')->with('manifest.json', Mockery::any())->once()->andReturn(false);
    $zip->shouldReceive('close')->andThrow(new RuntimeException('Cleanup failed'));
    $this->instance(ZipArchive::class, $zip);

    expect(fn () => app(CreateArticleBackup::class)($this->backupPath))
        ->toThrow(RuntimeException::class, 'Failed to add zip entry: manifest.json');

    expect(File::allFiles($this->backupDirectory))->toBeEmpty();
});

test('a ZIP open failure removes the temporary file without changing the output', function () {
    File::put($this->backupPath, 'existing backup');
    $zip = Mockery::mock(ZipArchive::class)->makePartial();
    $zip->shouldReceive('open')->once()->andReturn(ZipArchive::ER_OPEN);
    $this->instance(ZipArchive::class, $zip);

    $this->artisan('articles:backup', ['--output' => $this->backupPath])
        ->expectsOutputToContain('Failed to create zip: '.$this->backupPath)
        ->assertFailed();

    expect(File::get($this->backupPath))->toBe('existing backup');
    expect(array_map('basename', File::allFiles($this->backupDirectory)))->toBe(['backup.zip']);
});

test('a failure to publish the completed ZIP fails the command and removes the temporary file', function () {
    File::ensureDirectoryExists($this->backupPath);

    $this->artisan('articles:backup', ['--output' => $this->backupPath])
        ->expectsOutputToContain('Failed to publish zip: '.$this->backupPath)
        ->assertFailed();

    expect(File::isDirectory($this->backupPath))->toBeTrue();
    expect(File::allFiles($this->backupDirectory))->toBeEmpty();
});

test('a failed ZIP is not stored or audited as a successful web backup', function () {
    Storage::fake('backup-archives');
    config(['articles.backup_disk' => 'backup-archives']);
    $owner = User::factory()->create();
    $zip = Mockery::mock(ZipArchive::class)->makePartial();
    $zip->shouldReceive('close')->andReturn(false);
    $this->instance(ZipArchive::class, $zip);

    $this->actingAs($owner)->post(route('backups.store'))
        ->assertRedirect(route('dashboard'))
        ->assertInertiaFlash('toast.type', 'error');

    expect(Storage::disk('backup-archives')->allFiles())->toBeEmpty();
    $this->assertDatabaseMissing('activity_log', ['event' => 'articles.backup_created']);
});
