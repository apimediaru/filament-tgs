<?php

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Livewire\TgsCanvas;
use ApiMedia\Tgs\Models\Block;
use ApiMedia\Tgs\Models\BlockMedia;
use ApiMedia\Tgs\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Workbench\App\Models\TgsDemo;
use Workbench\App\Models\User;

use function hash;
use function ksort;

class TgsCanvasMediaRollbackTest extends TestCase
{
    use DatabaseMigrations;

    private const CONVERSIONS = ['tiny', 'thumb', 'medium', 'large'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(\Orchestra\Testbench\default_migration_path());
        $this->loadMigrationsFrom(__DIR__.'/../../../workbench/database/migrations');
        $this->artisan('migrate');

        Gate::define('tgs.manageLibrary', fn ($user): bool => true);
        Gate::define('tgs.deleteEverywhere', fn ($user): bool => true);
        Gate::define('tgs.manageLocks', fn ($user): bool => false);
        $this->actingAs(User::create([
            'name' => 'Editor',
            'email' => 'editor@example.test',
            'password' => 'test-password',
        ]));
    }

    #[Test]
    public function rolling_back_a_picture_replacement_restores_the_original_media_and_files(): void
    {
        config(['tgs.models.block_media' => ConfiguredBlockMedia::class]);

        [$demo, $block, $originalMedia] = $this->savedPicture();
        $originalBlockUuid = $block->data['uuid'];
        $originalMediaUuid = $originalMedia->uuid;
        $originalRows = $this->mediaRows();
        $originalFiles = $this->fileHashes();
        $originalUrls = $this->mediaUrls($originalMedia);
        $connection = DB::connection();

        $this->assertCount(1, $originalRows);
        $this->assertCount(5, $originalFiles);
        $this->assertMediaFilesExist($originalMedia);
        $this->assertSame(0, $connection->transactionLevel());

        $connection->beginTransaction();
        try {
            Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
                ->mountAction('editBlockAction', ['block' => $block->id, 'type' => 'picture', 'isRoot' => true])
                ->set('mountedActions.0.data.image', [])
                ->fillForm(['image' => [UploadedFile::fake()->image('replacement.jpg', 80, 60)]])
                ->callMountedAction()
                ->assertHasNoErrors();

            $replacementMedia = BlockMedia::query()->sole();
            $this->assertSame(1, $connection->transactionLevel());
            $this->assertNotSame($originalMediaUuid, $replacementMedia->uuid);
            $this->assertSame($originalBlockUuid, $replacementMedia->getCustomProperty('uuid'));
            $this->assertSame($block->id, $replacementMedia->model_id);
            $this->assertMediaFilesExist($replacementMedia);
        } finally {
            $connection->rollBack();
        }

        $restoredBlock = $block->fresh();
        $restoredMedia = BlockMedia::query()->sole();

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame($originalBlockUuid, $restoredBlock->data['uuid']);
        $this->assertSame($originalMediaUuid, $restoredMedia->uuid);
        $this->assertSame($originalRows, $this->mediaRows());
        $this->assertSame($originalUrls, $this->mediaUrls($restoredMedia));
        $this->assertSame($originalFiles, $this->fileHashes());
        $this->assertMediaFilesExist($restoredMedia);
    }

    #[Test]
    public function committing_a_picture_replacement_keeps_only_the_new_media_and_files(): void
    {
        [$demo, $block, $originalMedia] = $this->savedPicture();
        $originalBlockUuid = $block->data['uuid'];
        $originalMediaUuid = $originalMedia->uuid;
        $originalRows = $this->mediaRows();
        $originalFiles = $this->fileHashes();
        $originalUrls = $this->mediaUrls($originalMedia);
        $originalPath = ltrim($originalMedia->getPathRelativeToRoot(), '/');
        $connection = DB::connection();

        $connection->beginTransaction();
        try {
            Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
                ->mountAction('editBlockAction', ['block' => $block->id, 'type' => 'picture', 'isRoot' => true])
                ->set('mountedActions.0.data.image', [])
                ->fillForm(['image' => [UploadedFile::fake()->image('replacement.jpg', 80, 60)]])
                ->callMountedAction()
                ->assertHasNoErrors();

            $replacementMedia = BlockMedia::query()->sole();
            $this->assertSame(1, $connection->transactionLevel());
            $this->assertNotSame($originalMediaUuid, $replacementMedia->uuid);
            $this->assertSame($originalBlockUuid, $replacementMedia->getCustomProperty('uuid'));
            $this->assertSame($block->id, $replacementMedia->model_id);
            $this->assertMediaFilesExist($replacementMedia);
            $connection->commit();
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }

        $committedBlock = $block->fresh();
        $committedMedia = BlockMedia::query()->sole();
        $committedFiles = $this->fileHashes();

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame($originalBlockUuid, $committedBlock->data['uuid']);
        $this->assertNotSame($originalMediaUuid, $committedMedia->uuid);
        $this->assertNotSame($originalRows, $this->mediaRows());
        $this->assertNotSame($originalUrls, $this->mediaUrls($committedMedia));
        $this->assertCount(5, $committedFiles);
        $this->assertArrayNotHasKey($originalPath, $committedFiles);
        $this->assertNotSame(
            $originalFiles[$originalPath],
            $committedFiles[ltrim($committedMedia->getPathRelativeToRoot(), '/')],
        );
        $this->assertMediaFilesExist($committedMedia);
    }

    #[Test]
    public function rolling_back_one_gallery_image_replacement_restores_both_original_images(): void
    {
        [$demo, $block, $originalMedia] = $this->savedGallery();
        $originalBlockUuid = $block->data['uuid'];
        $originalRows = $this->mediaRows();
        $originalFiles = $this->fileHashes();
        $originalUrls = $originalMedia
            ->mapWithKeys(fn (Media $media): array => [$media->uuid => $this->mediaUrls($media)])
            ->all();
        $replacedMedia = $originalMedia->first();
        $keptMedia = $originalMedia->last();
        $connection = DB::connection();

        $this->assertCount(2, $originalRows);
        $this->assertCount(10, $originalFiles);

        $connection->beginTransaction();
        try {
            Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
                ->mountAction('editBlockAction', ['block' => $block->id, 'type' => 'gallery', 'isRoot' => true])
                ->fillForm(['image' => [UploadedFile::fake()->image('replacement.jpg', 80, 60)]])
                ->set("mountedActions.0.data.image.{$keptMedia->uuid}", $keptMedia->uuid)
                ->callMountedAction()
                ->assertHasNoErrors();

            $transactionMedia = BlockMedia::query()->orderBy('order_column')->get();
            $this->assertSame(1, $connection->transactionLevel());
            $this->assertCount(2, $transactionMedia);
            $this->assertFalse($transactionMedia->contains('uuid', $replacedMedia->uuid));
            $this->assertTrue($transactionMedia->contains('uuid', $keptMedia->uuid));
            $this->assertSame(
                [$originalBlockUuid],
                $transactionMedia->pluck('custom_properties.uuid')->unique()->values()->all(),
            );
        } finally {
            $connection->rollBack();
        }

        $restoredBlock = $block->fresh();
        $restoredMedia = BlockMedia::query()->orderBy('order_column')->get();

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame($originalBlockUuid, $restoredBlock->data['uuid']);
        $this->assertSame($originalRows, $this->mediaRows());
        $this->assertSame($originalFiles, $this->fileHashes());
        $this->assertSame(
            $originalUrls,
            $restoredMedia->mapWithKeys(fn (Media $media): array => [$media->uuid => $this->mediaUrls($media)])->all(),
        );
        $restoredMedia->each(fn (Media $media) => $this->assertMediaFilesExist($media));
    }

    /** @return array{TgsDemo, Block, Media} */
    private function savedPicture(): array
    {
        Storage::fake('public');
        config([
            'filament.default_filesystem_disk' => 'public',
            'media-library.prefix' => '/media',
        ]);

        $demo = TgsDemo::factory()->create();
        $canvas = $demo->canvas('content');
        $component = Livewire::test(TgsCanvas::class, ['canvasId' => $canvas->id]);
        $component->call('addRootBlock', 'picture')->assertSuccessful();
        $component->fillForm([
            'image' => [UploadedFile::fake()->image('original.jpg', 64, 48)],
        ])->callMountedAction()->assertHasNoErrors();

        $block = Block::query()->where('owner_container_id', (string) $demo->id)->sole();

        return [$demo, $block, $block->getMedia(Block::getContentMediaCollectionName())->sole()];
    }

    /** @return array{TgsDemo, Block, Collection<int, Media>} */
    private function savedGallery(): array
    {
        Storage::fake('public');
        config([
            'filament.default_filesystem_disk' => 'public',
            'media-library.prefix' => '/media',
        ]);

        $demo = TgsDemo::factory()->create();
        $canvas = $demo->canvas('content');
        $component = Livewire::test(TgsCanvas::class, ['canvasId' => $canvas->id]);
        $component->call('addRootBlock', 'gallery')->assertSuccessful();
        $component->fillForm([
            'image' => [
                UploadedFile::fake()->image('first.jpg', 64, 48),
                UploadedFile::fake()->image('second.jpg', 72, 54),
            ],
        ])->callMountedAction()->assertHasNoErrors();

        $block = Block::query()->where('owner_container_id', (string) $demo->id)->sole();

        return [
            $demo,
            $block,
            $block->getMedia(Block::getContentMediaCollectionName())->sortBy('order_column')->values(),
        ];
    }

    private function assertMediaFilesExist(Media $media): void
    {
        $this->assertEqualsCanonicalizing(self::CONVERSIONS, $media->getMediaConversionNames());
        foreach (['', ...self::CONVERSIONS] as $conversion) {
            Storage::disk('public')->assertExists(ltrim($media->getPathRelativeToRoot($conversion), '/'));
        }
    }

    /** @return list<array<string, mixed>> */
    private function mediaRows(): array
    {
        return BlockMedia::query()->orderBy('id')->get()
            ->map(fn (BlockMedia $media): array => $media->getRawOriginal())
            ->all();
    }

    /** @return array<string, string> */
    private function fileHashes(): array
    {
        $disk = Storage::disk('public');
        $hashes = [];
        foreach ($disk->allFiles() as $path) {
            $hashes[$path] = hash('sha256', $disk->get($path));
        }
        ksort($hashes);

        return $hashes;
    }

    /** @return array<string, string> */
    private function mediaUrls(Media $media): array
    {
        $urls = [];
        foreach (['', ...self::CONVERSIONS] as $conversion) {
            $urls[$conversion] = $media->getUrl($conversion);
        }

        return $urls;
    }
}

final class ConfiguredBlockMedia extends BlockMedia {}
