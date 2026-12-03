<?php

use App\Health\Checks\MediaStorageCheck;
use App\Models\Category;
use App\Models\City;
use App\Models\Store;
use App\Models\User;
use App\Services\MediaDiskService;
use App\Services\StoreImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Health\Enums\Status;

/*
 * On the VPS nothing mounts storage/app, so a `local`-driver disk there is the
 * container's writable layer: uploads work until the next rebuild, then vanish.
 */

function runAs(string $environment): void
{
    app()['env'] = $environment;
}

test('uploads use the configured disk while developing', function () {
    config(['filesystems.default' => 'public']);

    expect(app(MediaDiskService::class)->forUploads())->toBe('public');
});

test('a deployed app refuses to write uploads inside the container', function (string $environment, string $disk) {
    runAs($environment);
    config(['filesystems.default' => $disk]);

    app(MediaDiskService::class)->forUploads();
})->with(['production', 'staging'])->with(['public', 'local'])
    ->throws(RuntimeException::class, 'FILESYSTEM_DISK=seaweedfs');

test('a deployed app writes uploads to SeaweedFS', function () {
    runAs('production');
    config(['filesystems.default' => 'seaweedfs']);

    expect(app(MediaDiskService::class)->forUploads())->toBe('seaweedfs');
});

test('a refused upload leaves no file behind and keeps the old photo', function () {
    Storage::fake('public');
    runAs('production');
    config(['filesystems.default' => 'public']);

    $store = Store::create([
        'user_id' => User::factory()->create(['role' => 'seller'])->id,
        'store_name' => 'Atelier Disque',
        'slug' => 'atelier-disque',
        'category_id' => Category::create([
            'slug' => 'poterie',
            'name' => ['fr' => 'Poterie', 'ar' => 'فخار', 'en' => 'Pottery'],
        ])->id,
        'city_id' => City::create(['name' => 'Safi'])->id,
        'logo' => 'https://hirfaty.com/media/stores/1/old.png',
    ]);

    expect(fn () => app(StoreImageService::class)->replace(
        $store,
        UploadedFile::fake()->createWithContent('new.png', 'png'),
        'logo',
    ))->toThrow(RuntimeException::class);

    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and($store->refresh()->logo)->toBe('https://hirfaty.com/media/stores/1/old.png');
});

test('the health panel flags media stored inside the container', function () {
    runAs('production');
    config(['filesystems.default' => 'public']);

    expect(MediaStorageCheck::new()->run()->status)->toBe(Status::failed());

    config(['filesystems.default' => 'seaweedfs']);

    expect(MediaStorageCheck::new()->run()->status)->toBe(Status::ok());
});

test('the health panel stays green on a local disk while developing', function () {
    config(['filesystems.default' => 'public']);

    expect(MediaStorageCheck::new()->run()->status)->toBe(Status::ok());
});
