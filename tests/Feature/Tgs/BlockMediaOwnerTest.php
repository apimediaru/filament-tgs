<?php

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Livewire\OrphanedBlocksTable;
use ApiMedia\Tgs\Livewire\TgsCanvas;
use ApiMedia\Tgs\Models\Block;
use ApiMedia\Tgs\Models\BlockMedia;
use ApiMedia\Tgs\Services\CanvasPersistence;
use ApiMedia\Tgs\Support\BlockEditData;
use ApiMedia\Tgs\Tests\TgsUiTestCase;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Schemas\Schema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\TgsDemo;

class BlockMediaOwnerTest extends TgsUiTestCase
{
    use RefreshDatabase;

    public static function mediaBlocks(): array
    {
        return [
            'picture' => ['picture', ['cover']],
            'gallery' => ['gallery', ['first', 'second']],
        ];
    }

    #[Test]
    public function the_edit_transaction_only_accepts_the_record_bound_to_the_form(): void
    {
        $picture = Block::factory()->create(['type' => 'picture']);
        $neighbor = Block::factory()->create(['type' => 'picture']);
        $schema = Schema::make()->model($picture);
        $edit = app(BlockEditData::class);

        $this->assertTrue($picture->is($edit->lockFormBlock($schema, ['block' => $picture->id])));
        $this->assertNull($edit->lockFormBlock($schema, ['block' => $neighbor->id]));
    }

    /** @param list<string> $names */
    #[Test]
    #[DataProvider('mediaBlocks')]
    public function the_editor_saves_each_upload_on_its_block(string $type, array $names): void
    {
        $canvas = TgsDemo::factory()->create()->canvas('content');
        $host = $canvas->hostDescriptor();
        $persistence = app(CanvasPersistence::class);
        $collection = Block::getContentMediaCollectionName();
        $neighbor = $persistence->addBlock($host, $host->containerType, $host->containerId, $host->slot, $type, ['uuid' => 'neighbor']);
        $original = $neighbor->addMedia(UploadedFile::fake()->image('neighbor.jpg'))
            ->withCustomProperties(['uuid' => 'neighbor'])
            ->toMediaCollection($collection);
        $originalHash = hash_file('sha256', $original->getPath());
        $target = $persistence->addBlock($host, $host->containerType, $host->containerId, $host->slot, $type, ['uuid' => 'target']);

        $editor = Livewire::test(TgsCanvas::class, ['canvasId' => $canvas->id])
            ->mountAction('editBlockAction', ['block' => $target->id, 'type' => $type]);
        $editor->assertSchemaComponentExists('image', checkComponentUsing: function (SpatieMediaLibraryFileUpload $field) use ($target): bool {
            $record = $field->getContainer()->getRecord();

            return $record instanceof Block && $record->is($target) && $record->is($field->getRecord());
        });
        $editor->fillForm([
            'image' => array_map(fn (string $name) => UploadedFile::fake()->image($name.'.jpg'), $names),
        ])->callMountedAction()->assertHasNoErrors();

        $media = $target->refresh()->getMedia($collection)->sortBy('order_column')->values();
        $this->assertSame($names, $media->pluck('name')->all());
        foreach ($media as $file) {
            $this->assertSame($target->getMorphClass(), $file->model_type);
            $this->assertSame($target->getKey(), $file->model_id);
            $this->assertSame($target->data['uuid'], $file->getCustomProperty('uuid'));
            $this->assertFileExists($file->getPath());
        }

        $remaining = $neighbor->refresh()->getMedia($collection)->sole();
        $this->assertTrue($original->is($remaining));
        $this->assertSame('neighbor', $remaining->getCustomProperty('uuid'));
        $this->assertSame($originalHash, hash_file('sha256', $remaining->getPath()));
    }

    #[Test]
    public function locking_a_block_with_its_editor_open_cancels_the_form_before_upload_validation(): void
    {
        $canvas = TgsDemo::factory()->create()->canvas('content');
        $host = $canvas->hostDescriptor();
        $picture = app(CanvasPersistence::class)->addBlock($host, $host->containerType, $host->containerId, $host->slot, 'picture', []);
        $editor = Livewire::test(TgsCanvas::class, ['canvasId' => $canvas->id])
            ->mountAction('editBlockAction', ['block' => $picture->id, 'type' => 'picture']);
        $picture->update(['is_locked' => true]);

        $editor->callMountedAction()->assertHasNoErrors()->assertActionNotMounted('editBlockAction');
        $this->assertSame([], $picture->refresh()->data);
    }

    #[Test]
    public function trashing_a_block_with_its_editor_open_cancels_the_form_before_upload_validation(): void
    {
        $canvas = TgsDemo::factory()->create()->canvas('content');
        $host = $canvas->hostDescriptor();
        $persistence = app(CanvasPersistence::class);
        $picture = $persistence->addBlock($host, $host->containerType, $host->containerId, $host->slot, 'picture', []);
        $editor = Livewire::test(TgsCanvas::class, ['canvasId' => $canvas->id])
            ->mountAction('editBlockAction', ['block' => $picture->id, 'type' => 'picture']);

        $persistence->deleteBlock($host, $host->containerType, $host->containerId, $host->slot, $picture->id);
        $this->assertNotNull($picture->refresh()->deleted_at);
        $editor->callMountedAction()->assertHasNoErrors()->assertActionNotMounted('editBlockAction');
        $this->assertSame([], $picture->refresh()->data);
    }

    #[Test]
    public function a_save_already_in_progress_finishes_the_picture_and_its_caption_together(): void
    {
        $canvas = TgsDemo::factory()->create()->canvas('content');
        $host = $canvas->hostDescriptor();
        $persistence = app(CanvasPersistence::class);
        $column = $persistence->addBlock($host, $host->containerType, $host->containerId, $host->slot, 'double_column', []);
        $picture = $persistence->addBlock($host, 'block', $column->id, 'left', 'picture', ['uuid' => 'cover']);
        // Put a lock on the parent between Filament saving the upload and saving the block data.
        BlockMedia::created(function (BlockMedia $media) use ($persistence, $host, $column, $picture): void {
            if ($media->model_id === $picture->id) {
                $persistence->setLock($host, $column->id, true);
            }
        });

        Livewire::test(TgsCanvas::class, ['canvasId' => $canvas->id])
            ->mountAction('editBlockAction', ['block' => $picture->id, 'type' => 'picture'])
            ->fillForm(['image' => [UploadedFile::fake()->image('cover.jpg')], 'caption' => 'Cover'])
            ->callMountedAction()->assertHasNoErrors();

        $this->assertTrue($column->refresh()->is_locked);
        $this->assertSame('cover', $picture->refresh()->getMedia(Block::getContentMediaCollectionName())->sole()->getCustomProperty('uuid'));
        $this->assertSame('Cover', $picture->data['caption'] ?? null);
    }

    #[Test]
    public function the_library_editor_saves_a_picture_on_its_orphaned_block(): void
    {
        $block = Block::factory()->orphan()->create(['type' => 'picture', 'data' => ['uuid' => 'library-picture']]);

        Livewire::test(OrphanedBlocksTable::class)
            ->mountAction('editBlockAction', ['block' => $block->id])
            ->fillForm(['image' => [UploadedFile::fake()->image('orphan.jpg')]])
            ->callMountedAction()
            ->assertHasNoErrors();

        $media = $block->refresh()->getMedia(Block::getContentMediaCollectionName())->sole();
        $this->assertSame('library-picture', $media->getCustomProperty('uuid'));
        $this->assertSame($block->getKey(), $media->model_id);
    }
}
