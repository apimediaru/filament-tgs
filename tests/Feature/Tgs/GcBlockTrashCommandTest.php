<?php

declare(strict_types=1);

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Models\Block;
use ApiMedia\Tgs\Models\BlockDeletion;
use ApiMedia\Tgs\Models\BlockPlacement;
use ApiMedia\Tgs\Services\CanvasPersistence;
use ApiMedia\Tgs\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\TgsDemo;

class GcBlockTrashCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function gc_removes_outgoing_placements_without_deleting_the_referenced_block(): void
    {
        $this->app['config']->set('tgs.trash_retention_days', 1);
        $this->travelTo(now()->startOfSecond());

        $owner = TgsDemo::factory()->create();
        $referencedBlockOwner = TgsDemo::factory()->create();
        $ownerHost = $owner->canvas('content')->hostDescriptor();
        $referencedBlockHost = $referencedBlockOwner->canvas('content')->hostDescriptor();
        $persistence = app(CanvasPersistence::class);

        $container = $persistence->addBlock(
            $ownerHost,
            $ownerHost->containerType,
            $ownerHost->containerId,
            $ownerHost->slot,
            'column',
            [],
        );
        $referencedBlock = $persistence->addBlock(
            $referencedBlockHost,
            $referencedBlockHost->containerType,
            $referencedBlockHost->containerId,
            $referencedBlockHost->slot,
            'content',
            ['body' => 'Referenced content'],
        );
        $livePlacement = BlockPlacement::query()->where('block_id', $referencedBlock->id)->sole();
        $outgoingPlacement = $persistence->insertReference(
            $ownerHost,
            'block',
            $container->id,
            'content',
            $referencedBlock->id,
        );

        $this->assertNotNull($outgoingPlacement);

        $persistence->deleteBlock(
            $ownerHost,
            $ownerHost->containerType,
            $ownerHost->containerId,
            $ownerHost->slot,
            $container->id,
        );

        $containerDeletion = BlockDeletion::query()->where('block_id', $container->id)->sole();

        $this->artisan('tgs:gc-block-trash')
            ->expectsOutputToContain('Processed 0 expired trash entry(ies)')
            ->assertSuccessful();

        $this->assertNotNull(Block::find($container->id));
        $this->assertTrue(BlockPlacement::query()->whereKey($outgoingPlacement->id)->exists());
        $this->assertTrue(BlockPlacement::query()->whereKey($livePlacement->id)->exists());
        $this->assertTrue(BlockDeletion::query()->whereKey($containerDeletion->id)->exists());

        $this->travel(2)->days();
        $this->artisan('tgs:gc-block-trash')
            ->expectsOutputToContain('Processed 1 expired trash entry(ies)')
            ->assertSuccessful();

        $this->assertNull(Block::find($container->id));
        $this->assertFalse(BlockPlacement::query()->whereKey($outgoingPlacement->id)->exists());
        $this->assertFalse(BlockDeletion::query()->whereKey($containerDeletion->id)->exists());

        $keptReferencedBlock = Block::find($referencedBlock->id);
        $this->assertSame(['body' => 'Referenced content'], $keptReferencedBlock->data);
        $this->assertSame($referencedBlockHost->containerType, $keptReferencedBlock->owner_container_type);
        $this->assertSame($referencedBlockHost->containerId, $keptReferencedBlock->owner_container_id);
        $this->assertNull($keptReferencedBlock->deleted_at);
        $this->assertNull($keptReferencedBlock->deleted_op_id);
        $this->assertTrue(BlockPlacement::query()->whereKey($livePlacement->id)->exists());
        $this->assertSame(1, BlockPlacement::query()->where('block_id', $referencedBlock->id)->count());

        $this->artisan('tgs:gc-block-trash')
            ->expectsOutputToContain('Processed 0 expired trash entry(ies)')
            ->assertSuccessful();

        $this->assertNotNull(Block::find($referencedBlock->id));
        $this->assertTrue(BlockPlacement::query()->whereKey($livePlacement->id)->exists());

        $persistence->deleteBlock(
            $referencedBlockHost,
            $referencedBlockHost->containerType,
            $referencedBlockHost->containerId,
            $referencedBlockHost->slot,
            $referencedBlock->id,
        );

        $trashedReferencedBlock = Block::find($referencedBlock->id);
        $referencedBlockDeletion = BlockDeletion::query()->where('block_id', $referencedBlock->id)->sole();

        $this->assertNotNull($trashedReferencedBlock->deleted_at);
        $this->assertNotNull($trashedReferencedBlock->deleted_op_id);
        $this->assertSame($trashedReferencedBlock->deleted_op_id, $referencedBlockDeletion->transaction_id);
        $this->assertSame(0, BlockPlacement::query()->where('block_id', $referencedBlock->id)->count());
    }
}
