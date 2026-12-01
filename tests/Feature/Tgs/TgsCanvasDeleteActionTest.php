<?php

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Livewire\TgsCanvas;
use ApiMedia\Tgs\Models\Block;
use ApiMedia\Tgs\Models\BlockDeletion;
use ApiMedia\Tgs\Models\BlockPlacement;
use ApiMedia\Tgs\Services\CanvasPersistence;
use ApiMedia\Tgs\Services\CanvasTreeReader;
use ApiMedia\Tgs\Support\HostDescriptor;
use ApiMedia\Tgs\Tests\TgsUiTestCase as TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\TgsDemo;

class TgsCanvasDeleteActionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_delete_action_removes_a_root_block(): void
    {
        $demo = TgsDemo::factory()->create();
        $host = HostDescriptor::forModelSlot($demo, 'content');
        $block = app(CanvasPersistence::class)->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'content', [],
        );

        Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
            ->callAction('deleteBlockAction', arguments: ['block' => $block->id, 'parent' => null, 'slot' => null])
            ->assertSuccessful();

        $this->assertNotNull(Block::find($block->id)?->deleted_at, 'block must be soft-deleted, not gone');
    }

    #[Test]
    public function the_delete_action_removes_a_child_block(): void
    {
        $demo = TgsDemo::factory()->create();
        $host = HostDescriptor::forModelSlot($demo, 'content');
        $p = app(CanvasPersistence::class);
        $parent = $p->addBlock($host, $host->containerType, $host->containerId, $host->slot, 'column', []);
        $child = $p->addBlock($host, 'block', $parent->id, 'content', 'content', []);

        Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
            ->callAction('deleteBlockAction', arguments: ['block' => $child->id, 'parent' => $parent->id, 'slot' => 'content'])
            ->assertSuccessful();

        $this->assertNotNull(Block::find($child->id)?->deleted_at, 'block must be soft-deleted, not gone');
    }

    #[Test]
    public function the_delete_action_removes_only_the_selected_reused_placement(): void
    {
        [$demo, $host, $shared, $neighbor, $secondSharedPlacement] = $this->reusedBlockWithNeighbor();

        $before = app(CanvasTreeReader::class)->read($host);
        $firstSharedPlacementId = $before[0]['placementId'];
        $firstSharedRank = $shared->placements()->findOrFail($firstSharedPlacementId)->rank;

        Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
            ->assertSeeHtml("\\u0022placementId\\u0022:{$secondSharedPlacement->id}")
            ->callAction('deleteBlockAction', arguments: [
                'block' => $shared->id,
                'placementId' => $secondSharedPlacement->id,
                'parent' => null,
                'slot' => null,
            ])
            ->assertSuccessful();

        $after = app(CanvasTreeReader::class)->read($host);

        $this->assertSame([$shared->id, $neighbor->id], array_column($after, 'id'));
        $this->assertSame([$firstSharedPlacementId, $before[1]['placementId']], array_column($after, 'placementId'));
        $this->assertSame($firstSharedRank, $shared->placements()->findOrFail($firstSharedPlacementId)->rank);
        $this->assertSame(['content' => 'Shared'], $shared->fresh()->data);
        $this->assertNull($shared->fresh()->deleted_at);
        $this->assertSame($host->containerType, $shared->fresh()->owner_container_type);
        $this->assertSame($host->containerId, $shared->fresh()->owner_container_id);
        $this->assertFalse(BlockDeletion::query()->where('block_id', $shared->id)->exists());
    }

    #[Test]
    public function the_delete_action_without_a_placement_id_removes_only_the_first_ranked_match(): void
    {
        [$demo, $host, $shared, $neighbor, $secondSharedPlacement] = $this->reusedBlockWithNeighbor();

        $before = app(CanvasTreeReader::class)->read($host);

        Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
            ->callAction('deleteBlockAction', arguments: [
                'block' => $shared->id,
                'parent' => null,
                'slot' => null,
            ])
            ->assertSuccessful();

        $after = app(CanvasTreeReader::class)->read($host);

        $this->assertSame([$neighbor->id, $shared->id], array_column($after, 'id'));
        $this->assertSame([$before[1]['placementId'], $secondSharedPlacement->id], array_column($after, 'placementId'));
        $this->assertNull($shared->fresh()->deleted_at);
    }

    #[Test]
    public function the_delete_action_does_not_accept_a_placement_id_from_another_slot(): void
    {
        $demo = TgsDemo::factory()->create();
        $host = HostDescriptor::forModelSlot($demo, 'content');
        $persistence = app(CanvasPersistence::class);
        $shared = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'content', ['content' => 'Shared'],
        );
        $parent = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'column', [],
        );
        $nestedPlacement = $persistence->insertReference(
            $host, 'block', $parent->id, 'content', $shared->id,
        );

        $before = app(CanvasTreeReader::class)->read($host);

        Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
            ->callAction('deleteBlockAction', arguments: [
                'block' => $shared->id,
                'placementId' => $nestedPlacement->id,
                'parent' => null,
                'slot' => null,
            ])
            ->assertSuccessful();

        $after = app(CanvasTreeReader::class)->read($host);

        $this->assertSame(array_column($before, 'placementId'), array_column($after, 'placementId'));
        $this->assertSame($nestedPlacement->id, $after[1]['slots']['content'][0]['placementId']);
        $this->assertSame($shared->id, $after[1]['slots']['content'][0]['id']);
        $this->assertNull($shared->fresh()->deleted_at);
    }

    #[Test]
    public function deleting_a_container_preserves_a_child_owned_by_the_same_remaining_host(): void
    {
        $demo = TgsDemo::factory()->create();
        $host = HostDescriptor::forModelSlot($demo, 'content');
        $persistence = app(CanvasPersistence::class);
        $container = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'column', [],
        );
        $child = $persistence->addBlock(
            $host, 'block', $container->id, 'content', 'content', ['content' => 'Shared child'],
        );
        $remainingPlacement = $persistence->insertReference(
            $host, $host->containerType, $host->containerId, $host->slot, $child->id,
        );
        $containerPlacementId = app(CanvasTreeReader::class)->read($host)[0]['placementId'];

        Livewire::test(TgsCanvas::class, ['canvasId' => $demo->canvas('content')->id])
            ->callAction('deleteBlockAction', arguments: [
                'block' => $container->id,
                'placementId' => $containerPlacementId,
                'parent' => null,
                'slot' => null,
            ])
            ->assertSuccessful();

        $after = app(CanvasTreeReader::class)->read($host);
        $reloaded = $child->fresh();

        $this->assertSame([$child->id], array_column($after, 'id'));
        $this->assertSame([$remainingPlacement->id], array_column($after, 'placementId'));
        $this->assertSame(['content' => 'Shared child'], $reloaded->data);
        $this->assertNull($reloaded->deleted_at);
        $this->assertSame($host->containerType, $reloaded->owner_container_type);
        $this->assertSame($host->containerId, $reloaded->owner_container_id);
        $this->assertFalse(BlockDeletion::query()->where('block_id', $child->id)->exists());
        $this->assertTrue(BlockDeletion::query()->where('block_id', $container->id)->exists());
    }

    #[Test]
    public function deleting_a_container_orphans_a_child_used_only_by_an_external_host(): void
    {
        $owner = TgsDemo::factory()->create();
        $ownerHost = HostDescriptor::forModelSlot($owner, 'content');
        $consumer = TgsDemo::factory()->create();
        $consumerHost = HostDescriptor::forModelSlot($consumer, 'content');
        $persistence = app(CanvasPersistence::class);
        $container = $persistence->addBlock(
            $ownerHost, $ownerHost->containerType, $ownerHost->containerId, $ownerHost->slot, 'column', [],
        );
        $child = $persistence->addBlock(
            $ownerHost, 'block', $container->id, 'content', 'content', ['content' => 'External child'],
        );
        $consumerPlacement = $persistence->insertReference(
            $consumerHost,
            $consumerHost->containerType,
            $consumerHost->containerId,
            $consumerHost->slot,
            $child->id,
        );
        $containerPlacementId = app(CanvasTreeReader::class)->read($ownerHost)[0]['placementId'];

        Livewire::test(TgsCanvas::class, ['canvasId' => $owner->canvas('content')->id])
            ->callAction('deleteBlockAction', arguments: [
                'block' => $container->id,
                'placementId' => $containerPlacementId,
                'parent' => null,
                'slot' => null,
            ])
            ->assertSuccessful();

        $consumerTree = app(CanvasTreeReader::class)->read($consumerHost);
        $reloaded = $child->fresh();

        $this->assertSame([$child->id], array_column($consumerTree, 'id'));
        $this->assertSame([$consumerPlacement->id], array_column($consumerTree, 'placementId'));
        $this->assertSame(['content' => 'External child'], $reloaded->data);
        $this->assertNull($reloaded->deleted_at);
        $this->assertSame('orphan', $reloaded->owner_container_type);
        $this->assertSame('unknown', $reloaded->owner_container_id);
        $this->assertFalse(BlockDeletion::query()->where('block_id', $child->id)->exists());
        $this->assertTrue(BlockDeletion::query()->where('block_id', $container->id)->exists());
    }

    /** @return array{TgsDemo, HostDescriptor, Block, Block, BlockPlacement} */
    private function reusedBlockWithNeighbor(): array
    {
        $demo = TgsDemo::factory()->create();
        $host = HostDescriptor::forModelSlot($demo, 'content');
        $persistence = app(CanvasPersistence::class);
        $shared = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'content', ['content' => 'Shared'],
        );
        $neighbor = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'content', ['content' => 'Neighbor'],
        );
        $secondSharedPlacement = $persistence->insertReference(
            $host, $host->containerType, $host->containerId, $host->slot, $shared->id,
        );

        return [$demo, $host, $shared, $neighbor, $secondSharedPlacement];
    }
}
