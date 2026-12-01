<?php

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Models\Block;
use ApiMedia\Tgs\Models\BlockMedia;
use ApiMedia\Tgs\Models\BlockPlacement;
use ApiMedia\Tgs\Services\CanvasPersistence;
use ApiMedia\Tgs\Support\HostDescriptor;
use ApiMedia\Tgs\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Workbench\App\Models\TgsDemo;

use function hash;
use function ksort;

class CopyBlockIntoTest extends TestCase
{
    use DatabaseMigrations;

    private const CONVERSIONS = ['tiny', 'thumb', 'medium', 'large'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../../workbench/database/migrations');
    }

    #[Test]
    public function it_fully_clones_a_foreign_source_into_the_target_host(): void
    {
        $demo = TgsDemo::factory()->create();
        $host = HostDescriptor::forModelSlot($demo, 'content');

        // Источник владеет библиотека (чужой для страницы), с владеемым ребёнком.
        $lib = Block::updateOrCreate(['id' => 'LIB-COL'], [
            'type' => 'column', 'data' => [], 'owner_container_type' => 'settings',
            'owner_container_id' => 'block_library.value', 'committed_at' => now(),
        ]);
        $libChild = Block::updateOrCreate(['id' => 'LIB-CHILD'], [
            'type' => 'content', 'data' => ['content' => 'X'], 'owner_container_type' => 'settings',
            'owner_container_id' => 'block_library.value', 'committed_at' => now(),
        ]);
        BlockPlacement::forceCreate(['container_type' => 'block', 'container_id' => 'LIB-COL', 'slot' => 'content', 'rank' => '000000', 'block_id' => 'LIB-CHILD']);

        $clone = app(CanvasPersistence::class)->copyBlockInto(
            $host, $host->containerType, $host->containerId, $host->slot, 'LIB-COL',
        );

        $this->assertNotNull($clone);
        $this->assertNotSame('LIB-COL', $clone->id);
        $this->assertSame($host->containerType, $clone->owner_container_type); // владеет страница
        // Копия сразу committed (не черновик) — иначе попадёт под Block::prunable().
        $this->assertNotNull($clone->committed_at);
        // Ребёнок тоже склонирован и владеется страницей (полная копия, не ссылка).
        $childCloneId = BlockPlacement::query()->where('container_id', $clone->id)->where('slot', 'content')->value('block_id');
        $this->assertNotSame('LIB-CHILD', $childCloneId);
        $childClone = Block::find($childCloneId);
        $this->assertSame($host->containerType, $childClone->owner_container_type);
        // committed_at проставляется всему поддереву, не только корню.
        $this->assertNotNull($childClone->committed_at);
        // Библиотечный оригинал цел.
        $this->assertNotNull(Block::find('LIB-COL'));
    }

    #[Test]
    public function it_returns_null_when_source_block_does_not_exist(): void
    {
        $demo = TgsDemo::factory()->create();
        $host = HostDescriptor::forModelSlot($demo, 'content');

        $clone = app(CanvasPersistence::class)->copyBlockInto(
            $host, $host->containerType, $host->containerId, $host->slot, 'NOPE',
        );

        $this->assertNull($clone);
    }

    #[Test]
    public function an_outer_rollback_removes_copied_media_files_after_copy_returns(): void
    {
        [$host, $source, $sourceMedia] = $this->pictureWithMedia('ROLLBACK-SOURCE', 'rollback-source');
        $baselineRows = $this->mediaRows();
        $baselineFiles = $this->fileHashes();
        $connection = DB::connection();

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertMediaFilesExist($sourceMedia);
        $this->assertCount(1, $baselineRows);
        $this->assertCount(5, $baselineFiles);

        $connection->beginTransaction();
        try {
            $clone = app(CanvasPersistence::class)->copyBlockInto(
                $host, $host->containerType, $host->containerId, $host->slot, $source->id,
            );

            $this->assertNotNull($clone);
            $this->assertSame(1, $connection->transactionLevel());
            $cloneMedia = $clone->getMedia('content_builder')->sole();
            $this->assertNotSame($sourceMedia->getKey(), $cloneMedia->getKey());
            $this->assertNotSame($sourceMedia->model_id, $cloneMedia->model_id);
            $this->assertSame($clone->data['uuid'], $cloneMedia->getCustomProperty('uuid'));
            $this->assertMediaFilesExist($cloneMedia);
            $this->assertCount(2, $this->mediaRows());
            $transactionFiles = $this->fileHashes();
            $this->assertCount(10, $transactionFiles);
            $this->assertMediaCopyMatches($sourceMedia, $cloneMedia, $baselineFiles, $transactionFiles);
        } finally {
            $connection->rollBack();
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull(Block::find($clone->id));
        $this->assertSame($baselineRows, $this->mediaRows());
        $this->assertSame($baselineFiles, $this->fileHashes());
        $this->assertNotNull($source->fresh());
    }

    #[Test]
    public function an_outer_commit_keeps_an_independent_media_copy_and_the_source_files(): void
    {
        [$host, $source, $sourceMedia] = $this->pictureWithMedia('COMMIT-SOURCE', 'commit-source');
        $baselineRows = $this->mediaRows();
        $baselineFiles = $this->fileHashes();
        $connection = DB::connection();

        $connection->beginTransaction();
        try {
            $clone = app(CanvasPersistence::class)->copyBlockInto(
                $host, $host->containerType, $host->containerId, $host->slot, $source->id,
            );

            $this->assertNotNull($clone);
            $this->assertSame(1, $connection->transactionLevel());
            $this->assertCount(2, $this->mediaRows());
            $this->assertCount(10, $this->fileHashes());
            $connection->commit();
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }

        $this->assertSame(0, $connection->transactionLevel());
        $clone = $clone->fresh();
        $source = $source->fresh();
        $this->assertNotNull($clone);
        $this->assertNotNull($source);
        $cloneMedia = $clone->getMedia('content_builder')->sole();
        $sourceMedia = $source->getMedia('content_builder')->sole();
        $this->assertNotSame($sourceMedia->getKey(), $cloneMedia->getKey());
        $this->assertNotSame($sourceMedia->model_id, $cloneMedia->model_id);
        $this->assertNotSame($source->data['uuid'], $clone->data['uuid']);
        $this->assertSame($clone->data['uuid'], $cloneMedia->getCustomProperty('uuid'));
        $this->assertSame($baselineRows, [$sourceMedia->getRawOriginal()]);

        $committedFiles = $this->fileHashes();
        $this->assertCount(10, $committedFiles);
        $this->assertMediaCopyMatches($sourceMedia, $cloneMedia, $baselineFiles, $committedFiles);
    }

    /**
     * @param  array<string, string>  $sourceFiles
     * @param  array<string, string>  $copiedFiles
     */
    private function assertMediaCopyMatches(Media $sourceMedia, Media $cloneMedia, array $sourceFiles, array $copiedFiles): void
    {
        foreach (['', ...self::CONVERSIONS] as $conversion) {
            $sourcePath = ltrim($sourceMedia->getPathRelativeToRoot($conversion), '/');
            $clonePath = ltrim($cloneMedia->getPathRelativeToRoot($conversion), '/');
            $this->assertNotSame($sourcePath, $clonePath);
            $this->assertSame($sourceFiles[$sourcePath], $copiedFiles[$sourcePath]);
            $this->assertSame($copiedFiles[$sourcePath], $copiedFiles[$clonePath]);
        }
    }

    /** @return array{HostDescriptor, Block, Media} */
    private function pictureWithMedia(string $blockId, string $uuid): array
    {
        Storage::fake('public');
        config(['media-library.prefix' => '/media']);
        $demo = TgsDemo::factory()->create();
        $host = HostDescriptor::forModelSlot($demo, 'content');
        $picture = Block::create([
            'id' => $blockId,
            'type' => 'picture',
            'data' => ['uuid' => $uuid],
            'owner_container_type' => 'settings',
            'owner_container_id' => 'block_library.value',
        ]);
        $media = $picture->addMedia(UploadedFile::fake()->image('source.jpg', 64, 48))
            ->withCustomProperties(['uuid' => $uuid])
            ->toMediaCollection('content_builder');

        return [$host, $picture, $media];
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
}
