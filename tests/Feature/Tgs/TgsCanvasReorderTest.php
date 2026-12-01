<?php

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Livewire\TgsCanvas;
use ApiMedia\Tgs\Models\Block;
use ApiMedia\Tgs\Models\BlockPlacement;
use ApiMedia\Tgs\Services\CanvasPersistence;
use ApiMedia\Tgs\Tests\TgsUiTestCase as TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\TgsDemo;

class TgsCanvasReorderTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function reordering_root_blocks_applies_the_new_order(): void
    {
        $demo = TgsDemo::factory()->create();
        $group = $demo->canvas('content');
        $host = $group->hostDescriptor();

        // 'column' (a container) commits+places immediately (ADR-020); a leaf like 'content'
        // would only draft until the edit modal is submitted, leaving no BlockPlacement.
        Livewire::test(TgsCanvas::class, ['canvasId' => $group->id])
            ->call('addRootBlock', 'column')
            ->call('addRootBlock', 'column')
            ->call('addRootBlock', 'column')
            ->assertSuccessful();

        $placements = BlockPlacement::query()
            ->where('container_type', $host->containerType)
            ->where('container_id', $host->containerId)
            ->where('slot', $host->slot)
            ->orderBy('rank')
            ->pluck('block_id')
            ->all();

        $this->assertCount(3, $placements);
        [$id1, $id2, $id3] = $placements;

        Livewire::test(TgsCanvas::class, ['canvasId' => $group->id])
            ->call('reorderRoot', [$id3, $id1, $id2])
            ->assertSuccessful();

        $order = BlockPlacement::query()
            ->where('container_type', $host->containerType)
            ->where('container_id', $host->containerId)
            ->where('slot', $host->slot)
            ->orderBy('rank')
            ->pluck('block_id')
            ->all();

        $this->assertSame([$id3, $id1, $id2], $order);
    }

    #[Test]
    public function reordering_child_blocks_applies_the_new_order(): void
    {
        $demo = TgsDemo::factory()->create();
        $group = $demo->canvas('content');
        $host = $group->hostDescriptor();

        $parentBlock = Block::factory()->column()->withId('parent-col-reorder')->create([
            'owner_container_type' => $host->containerType,
            'owner_container_id' => (string) $demo->id,
        ]);

        BlockPlacement::forceCreate([
            'container_type' => $host->containerType,
            'container_id' => $host->containerId,
            'slot' => $host->slot,
            'rank' => '000000',
            'block_id' => $parentBlock->id,
        ]);

        // 'column' (a container) commits+places immediately (ADR-020); a leaf like 'content'
        // would only draft until the edit modal is submitted, leaving no BlockPlacement.
        Livewire::test(TgsCanvas::class, ['canvasId' => $group->id])
            ->call('addChildBlock', $parentBlock->id, 'content', 'column')
            ->call('addChildBlock', $parentBlock->id, 'content', 'column')
            ->call('addChildBlock', $parentBlock->id, 'content', 'column')
            ->assertSuccessful();

        $placements = BlockPlacement::query()
            ->where('container_type', 'block')
            ->where('container_id', $parentBlock->id)
            ->where('slot', 'content')
            ->orderBy('rank')
            ->pluck('block_id')
            ->all();

        $this->assertCount(3, $placements);
        [$id1, $id2, $id3] = $placements;

        Livewire::test(TgsCanvas::class, ['canvasId' => $group->id])
            ->call('reorderChild', $parentBlock->id, 'content', [$id3, $id1, $id2])
            ->assertSuccessful();

        $order = BlockPlacement::query()
            ->where('container_type', 'block')
            ->where('container_id', $parentBlock->id)
            ->where('slot', 'content')
            ->orderBy('rank')
            ->pluck('block_id')
            ->all();

        $this->assertSame([$id3, $id1, $id2], $order);
    }

    #[Test]
    public function reordering_root_blocks_works_when_a_block_is_referenced_twice_in_the_same_slot(): void
    {
        // Reproduces a live bug (same class as deleteBlock()'s, see 66b5d4a): a block
        // referenced twice in the same slot (e.g. via insertFromToken's "as reference"
        // option) leaves two BlockPlacement rows sharing one block_id. reorderRoot() used
        // to call moveWithinSlot() once per position, which identified "the" placement to
        // move by block_id alone — ambiguous and unsafe once a block_id can occupy more
        // than one position in a slot.
        $demo = TgsDemo::factory()->create();
        $group = $demo->canvas('content');
        $host = $group->hostDescriptor();

        Livewire::test(TgsCanvas::class, ['canvasId' => $group->id])
            ->call('addRootBlock', 'column')
            ->call('addRootBlock', 'column')
            ->assertSuccessful();

        $placements = BlockPlacement::query()
            ->where('container_type', $host->containerType)
            ->where('container_id', $host->containerId)
            ->where('slot', $host->slot)
            ->orderBy('rank')
            ->pluck('block_id')
            ->all();
        [$a, $b] = $placements;

        // Second placement of the SAME block A, in the SAME slot (mirrors "insert by
        // reference" back into the slot the source already occupies).
        BlockPlacement::forceCreate([
            'container_type' => $host->containerType,
            'container_id' => $host->containerId,
            'slot' => $host->slot,
            'rank' => '000002',
            'block_id' => $a,
        ]);

        // New order: [B, A(first), A(second)] — B moves to the front.
        Livewire::test(TgsCanvas::class, ['canvasId' => $group->id])
            ->call('reorderRoot', [$b, $a, $a])
            ->assertSuccessful();

        $order = BlockPlacement::query()
            ->where('container_type', $host->containerType)
            ->where('container_id', $host->containerId)
            ->where('slot', $host->slot)
            ->orderBy('rank')
            ->pluck('block_id')
            ->all();
        $this->assertSame([$b, $a, $a], $order);
    }

    #[Test]
    public function the_canvas_exposes_placement_identity_for_cross_slot_moves(): void
    {
        $demo = TgsDemo::factory()->create();
        $host = $demo->canvas('content')->hostDescriptor();
        $persistence = app(CanvasPersistence::class);
        $shared = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'content', ['content' => 'Shared'],
        );
        $secondPlacement = $persistence->insertReference(
            $host, $host->containerType, $host->containerId, $host->slot, $shared->id,
        );

        Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
            ->assertSeeHtml('data-placement-id="'.$secondPlacement->id.'"');
    }

    #[Test]
    public function moving_the_second_reused_placement_preserves_the_first_and_inserts_the_selected_row_at_the_requested_position(): void
    {
        $demo = TgsDemo::factory()->create();
        $host = $demo->canvas('content')->hostDescriptor();
        $persistence = app(CanvasPersistence::class);
        $parent = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'double_column', [],
        );
        $shared = $persistence->addBlock(
            $host, 'block', $parent->id, 'left', 'content', ['content' => 'Shared'],
        );
        $neighbor = $persistence->addBlock(
            $host, 'block', $parent->id, 'left', 'content', ['content' => 'Neighbor'],
        );
        $secondSharedPlacement = $persistence->insertReference(
            $host, 'block', $parent->id, 'left', $shared->id,
        );
        $leftAnchor = $persistence->addBlock(
            $host, 'block', $parent->id, 'right', 'content', ['content' => 'Left anchor'],
        );
        $rightAnchor = $persistence->addBlock(
            $host, 'block', $parent->id, 'right', 'content', ['content' => 'Right anchor'],
        );
        $sourceBefore = BlockPlacement::query()
            ->where('container_type', 'block')
            ->where('container_id', $parent->id)
            ->where('slot', 'left')
            ->orderBy('rank')
            ->get();
        $firstSharedPlacementId = $sourceBefore[0]->id;
        $neighborPlacementId = $sourceBefore[1]->id;

        Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
            ->call(
                'moveBlockAcrossSlots',
                $shared->id,
                'block',
                $parent->id,
                'left',
                'block',
                $parent->id,
                'right',
                $leftAnchor->id,
                $rightAnchor->id,
                $secondSharedPlacement->id,
            )
            ->assertSuccessful();

        $sourceAfter = BlockPlacement::query()
            ->where('container_type', 'block')
            ->where('container_id', $parent->id)
            ->where('slot', 'left')
            ->orderBy('rank')
            ->get();
        $targetAfter = BlockPlacement::query()
            ->where('container_type', 'block')
            ->where('container_id', $parent->id)
            ->where('slot', 'right')
            ->orderBy('rank')
            ->get();

        $this->assertSame([$firstSharedPlacementId, $neighborPlacementId], $sourceAfter->pluck('id')->all());
        $this->assertSame([$shared->id, $neighbor->id], $sourceAfter->pluck('block_id')->all());
        $this->assertSame(
            [$leftAnchor->id, $shared->id, $rightAnchor->id],
            $targetAfter->pluck('block_id')->all(),
        );
        $this->assertSame(
            [$targetAfter[0]->id, $secondSharedPlacement->id, $targetAfter[2]->id],
            $targetAfter->pluck('id')->all(),
        );
        $this->assertSame(2, BlockPlacement::query()->where('block_id', $shared->id)->count());
        $this->assertSame($host->containerType, $shared->fresh()->owner_container_type);
        $this->assertSame($host->containerId, $shared->fresh()->owner_container_id);
    }
}
