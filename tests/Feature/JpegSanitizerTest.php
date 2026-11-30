<?php

use App\Actions\Backup\CreateArticleBackup;
use App\Actions\Backup\RestoreArticleBackup;
use App\Models\ArticleImage;
use App\Models\User;
use App\Support\JpegSanitizer;
use App\Support\RepositoryImageStore;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

/** An asymmetric JPEG with distinct corners and a complete TIFF orientation entry. */
function privacyJpeg(int $orientation = 1, bool $little = true): string
{
    $image = imagecreatetruecolor(80, 40);
    foreach ([[0, 0, 0xFF0000], [40, 0, 0x00FF00], [0, 20, 0x0000FF], [40, 20, 0xFFFF00]] as [$x, $y, $color]) {
        imagefilledrectangle($image, $x, $y, $x + 39, $y + 19, $color);
    }
    ob_start();
    imagejpeg($image, null, 95);
    $jpeg = (string) ob_get_clean();
    $tiff = $little
        ? 'II'.pack('vVv', 42, 8, 1).pack('vvVvvV', 0x112, 3, 1, $orientation, 0, 0)
        : 'MM'.pack('nNn', 42, 8, 1).pack('nnNnnN', 0x112, 3, 1, $orientation, 0, 0);
    $payload = "Exif\0\0".$tiff;

    return substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($payload) + 2).$payload.substr($jpeg, 2);
}

function privacyWithoutExif(string $jpeg): string
{
    $size = unpack('n', substr($jpeg, 4, 2))[1];

    return substr($jpeg, 0, 2).substr($jpeg, 4 + $size);
}

test('removes EXIF without recompressing an upright JPEG and keeps other segments', function () {
    $jpeg = privacyJpeg();
    $icc = "\xff\xe2".pack('n', 18)."ICC_PROFILE\0\x01\x01xx";
    $jpeg = substr($jpeg, 0, 2).$icc.substr($jpeg, 2);
    $expected = substr(privacyWithoutExif(privacyJpeg()), 0, 2).$icc.substr(privacyWithoutExif(privacyJpeg()), 2);

    expect(app(JpegSanitizer::class)->sanitize($jpeg))->toBe($expected);
    expect(app(JpegSanitizer::class)->sanitize($expected))->toBe($expected);
});

test('preserves visual orientation including mirrored orientations', function (int $orientation, array $corners, int $width, int $height, bool $little) {
    $result = app(JpegSanitizer::class)->sanitize(privacyJpeg($orientation, $little));
    expect($result)->not->toContain("Exif\0\0");
    $image = imagecreatefromstring($result);
    expect([imagesx($image), imagesy($image)])->toBe([$width, $height]);
    $actual = [];
    foreach ([[10, 10], [$width - 11, 10], [10, $height - 11], [$width - 11, $height - 11]] as [$x, $y]) {
        $rgb = imagecolorat($image, $x, $y);
        $actual[] = [($rgb >> 16 & 255) > 128, ($rgb >> 8 & 255) > 128, ($rgb & 255) > 128];
    }
    $colors = ['r' => [true, false, false], 'g' => [false, true, false], 'b' => [false, false, true], 'y' => [true, true, false]];
    expect($actual)->toBe(array_map(fn (string $color): array => $colors[$color], $corners));
})->with([
    [1, ['r', 'g', 'b', 'y'], 80, 40, true],
    [2, ['g', 'r', 'y', 'b'], 80, 40, false],
    [3, ['y', 'b', 'g', 'r'], 80, 40, true],
    [4, ['b', 'y', 'r', 'g'], 80, 40, false],
    [5, ['r', 'b', 'g', 'y'], 40, 80, true],
    [6, ['b', 'r', 'y', 'g'], 40, 80, false],
    [7, ['y', 'g', 'b', 'r'], 40, 80, true],
    [8, ['g', 'y', 'r', 'b'], 40, 80, false],
]);

test('uploads JPEG content with a different filename extension without EXIF', function () {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $user = User::factory()->create();
    $this->actingAs($user)->postJson(route('article-images.store'), ['image' => UploadedFile::fake()->createWithContent('photo.png', privacyJpeg())])->assertCreated();
    $image = ArticleImage::query()->sole();
    expect(Storage::disk('public')->get($image->storagePath()))->toBe(privacyWithoutExif(privacyJpeg()));
    expect($image->mime)->toBe('image/jpeg');
});

test('rejects invalid orientation with 422 without writing an image', function () {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $this->actingAs(User::factory()->create())->postJson(route('article-images.store'), ['image' => UploadedFile::fake()->createWithContent('photo.jpg', privacyJpeg(9))])->assertUnprocessable()->assertJsonValidationErrors('image');
    Storage::disk('public')->assertEmpty();
    expect(ArticleImage::query()->count())->toBe(0);
});

test('repository imports sanitize before comparing and never overwrite on sanitization failure', function () {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $store = app(RepositoryImageStore::class);
    expect($store->put('photo.jpg', privacyJpeg()))->toBe('created');
    expect($store->put('photo.jpg', privacyJpeg()))->toBe('unchanged');
    $result = $store->importFiles([['path' => 'images/photo.jpg', 'sha' => 'unused', 'content' => privacyJpeg(9)]], function (): void {});
    expect($result['invalid'])->toBe(1);
    expect(Storage::disk('public')->get('repository-images/photo.jpg'))->toBe(privacyWithoutExif(privacyJpeg()));
});

test('rejects EXIF in a backup before restoring any data', function (bool $repository) {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $owner = User::factory()->create();
    $jpeg = privacyJpeg();
    if ($repository) {
        Storage::disk('public')->put('repository-images/photo.jpg', $jpeg);
    } else {
        $image = ArticleImage::factory()->for($owner)->create(['path' => hash('sha256', $jpeg).'.jpg', 'mime' => 'image/jpeg', 'size' => strlen($jpeg)]);
        Storage::disk('public')->put($image->storagePath(), $jpeg);
    }
    $path = tempnam(sys_get_temp_dir(), 'exif-backup');
    try {
        app(CreateArticleBackup::class)($path);
        ArticleImage::query()->delete();
        Storage::disk('public')->deleteDirectory('repository-images');
        Storage::disk('public')->deleteDirectory(ArticleImage::DIRECTORY);
        expect(fn () => app(RestoreArticleBackup::class)($path, $owner))->toThrow(RuntimeException::class, 'contains EXIF');
        Storage::disk('public')->assertEmpty();
        expect(ArticleImage::query()->count())->toBe(0);
    } finally {
        unlink($path);
    }
})->with([false, true]);

test('rejects truncated segments, truncated scans and data appended after EOI', function (string $bytes) {
    expect(fn () => app(JpegSanitizer::class)->sanitize($bytes))->toThrow(InvalidArgumentException::class);
})->with([
    fn () => "\xff\xd8\xff\xe1\xff\xffExif\0\0",
    fn () => substr(privacyJpeg(), 0, -2),
    fn () => privacyJpeg()."Exif\0\0private",
]);

test('removes GPS capture timestamp device and embedded thumbnail data with EXIF', function () {
    $base = privacyWithoutExif(privacyJpeg());
    $date = "2026:11:27 12:34:56\0";
    $device = "Private Camera\0";
    $tiff = 'II'.pack('vVv', 42, 8, 4)
        .pack('vvVvv', 0x112, 3, 1, 1, 0)
        .pack('vvVV', 0x132, 2, strlen($date), 62)
        .pack('vvVV', 0x110, 2, strlen($device), 62 + strlen($date))
        .pack('vvVV', 0x8825, 4, 1, 62 + strlen($date) + strlen($device))
        .pack('V', 0).$date.$device
        .pack('v', 1).pack('vvV', 1, 2, 2)."N\0\0\0".pack('V', 0).'private-thumbnail';
    $payload = "Exif\0\0".$tiff;
    $jpeg = substr($base, 0, 2)."\xff\xe1".pack('n', strlen($payload) + 2).$payload.substr($base, 2);
    $exif = exif_read_data('data://image/jpeg;base64,'.base64_encode($jpeg));
    expect($exif)->toHaveKeys(['GPSLatitudeRef', 'DateTime', 'Model']);

    expect(app(JpegSanitizer::class)->sanitize($jpeg))->toBe($base);
});

test('keeps ICC segments when rotating and resizing JPEGs', function () {
    $jpeg = privacyJpeg(6);
    $icc = "\xff\xe2".pack('n', 18)."ICC_PROFILE\0\x01\x01xx";
    $jpeg = substr($jpeg, 0, 2).$icc.substr($jpeg, 2);
    $result = app(JpegSanitizer::class)->sanitize($jpeg, 40);

    expect($result)->toContain($icc)->not->toContain("Exif\0\0");
    $info = getimagesizefromstring($result);
    expect([$info[0], $info[1]])->toBe([20, 40]);
});

test('sanitizes API uploads used as article covers', function () {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $user = User::factory()->create();
    $headers = ['Authorization' => 'Bearer '.$user->createToken('upload', ['articles:write'])->plainTextToken];
    $response = $this->postJson('/api/v1/article-images', ['image' => UploadedFile::fake()->createWithContent('photo.jpg', privacyJpeg(6))], $headers)->assertCreated();
    $image = ArticleImage::query()->sole();
    $this->postJson('/api/v1/articles', [
        'slug' => 'private-cover', 'eyecatch' => $response->json('url'),
        'translations' => ['ja' => ['title' => 'Cover', 'content' => 'Body']],
    ], $headers)->assertCreated()->assertJsonPath('data.eyecatch', $image->path);
    expect(Storage::disk('public')->get($image->storagePath()))->not->toContain("Exif\0\0");
});

test('reports sanitization failures without leaving a partial upload', function () {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $this->mock(JpegSanitizer::class)->shouldReceive('sanitize')->once()->andThrow(new InvalidArgumentException('The JPEG could not be encoded.'));
    $this->actingAs(User::factory()->create())->postJson(route('article-images.store'), ['image' => UploadedFile::fake()->createWithContent('photo.jpg', privacyJpeg())])
        ->assertUnprocessable()->assertJsonValidationErrors(['image' => 'The JPEG could not be encoded.']);
    Storage::disk('public')->assertEmpty();
    expect(ArticleImage::query()->count())->toBe(0);
});

test('sanitizes progressive JPEGs and EXIF between scans', function () {
    $source = imagecreatefromstring(privacyWithoutExif(privacyJpeg()));
    imageinterlace($source, true);
    ob_start();
    imagejpeg($source);
    $base = (string) ob_get_clean();
    $withExif = privacyJpeg();
    $size = unpack('n', substr($withExif, 4, 2))[1];
    $exif = substr($withExif, 2, $size + 2);
    $end = strrpos($base, "\xff\xd9");
    $jpeg = substr($base, 0, $end).$exif.substr($base, $end);

    expect(app(JpegSanitizer::class)->sanitize($jpeg))->toBe($base);
});

test('restores EXIF-free JPEG backups without changing paths or content', function (bool $repository) {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $owner = User::factory()->create();
    $jpeg = privacyWithoutExif(privacyJpeg());
    $storagePath = 'repository-images/photo.jpg';
    if (! $repository) {
        $image = ArticleImage::factory()->for($owner)->create(['path' => hash('sha256', $jpeg).'.jpg', 'mime' => 'image/jpeg', 'size' => strlen($jpeg)]);
        $storagePath = $image->storagePath();
    }
    Storage::disk('public')->put($storagePath, $jpeg);
    $path = tempnam(sys_get_temp_dir(), 'safe-backup');
    try {
        app(CreateArticleBackup::class)($path);
        ArticleImage::query()->delete();
        Storage::disk('public')->delete($storagePath);

        expect(app(RestoreArticleBackup::class)($path, $owner)['images'])->toBe(1);
        expect(Storage::disk('public')->get($storagePath))->toBe($jpeg);
    } finally {
        unlink($path);
    }
})->with([false, true]);

test('removes every EXIF segment while retaining XMP and rejects conflicting orientations', function () {
    $jpeg = privacyJpeg();
    $size = unpack('n', substr($jpeg, 4, 2))[1];
    $exif = substr($jpeg, 2, $size + 2);
    $xmp = "\xff\xe1".pack('n', 10).'XMP-data';
    $repeated = substr($jpeg, 0, 2).$exif.$xmp.substr($jpeg, 2);
    $base = privacyWithoutExif($jpeg);
    expect(app(JpegSanitizer::class)->sanitize($repeated))->toBe(substr($base, 0, 2).$xmp.substr($base, 2));
    $rotated = privacyJpeg(6);
    expect(fn () => app(JpegSanitizer::class)->sanitize(substr($rotated, 0, 2).$exif.substr($rotated, 2)))->toThrow(InvalidArgumentException::class, 'Conflicting');
});

test('rejects oversized sanitized repository JPEGs without creating or overwriting files', function (bool $existing) {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $original = privacyWithoutExif(privacyJpeg());
    if ($existing) {
        Storage::disk('public')->put('repository-images/photo.jpg', $original);
    }
    $this->mock(JpegSanitizer::class)->shouldReceive('sanitize')->once()->with(privacyJpeg())
        ->andReturn(str_repeat('x', RepositoryImageStore::MAX_BYTES + 1));

    $result = app(RepositoryImageStore::class)->importFiles([
        ['path' => 'images/photo.jpg', 'sha' => 'unused', 'content' => privacyJpeg()],
    ], function (): void {});

    expect($result['invalid'])->toBe(1);
    expect($result['items'])->toBe([['path' => 'images/photo.jpg', 'status' => 'invalid']]);
    if ($existing) {
        expect(Storage::disk('public')->get('repository-images/photo.jpg'))->toBe($original);
    } else {
        Storage::disk('public')->assertEmpty();
    }
})->with([false, true]);

test('accepts a sanitized repository image at the exact byte limit', function () {
    Storage::fake('public');
    config(['articles.image_disk' => 'public']);
    $sanitized = str_repeat('x', RepositoryImageStore::MAX_BYTES);
    $this->mock(JpegSanitizer::class)->shouldReceive('sanitize')->once()->with(privacyJpeg())->andReturn($sanitized);

    expect(app(RepositoryImageStore::class)->put('photo.jpg', privacyJpeg()))->toBe('created');
    expect(Storage::disk('public')->get('repository-images/photo.jpg'))->toBe($sanitized);
});
