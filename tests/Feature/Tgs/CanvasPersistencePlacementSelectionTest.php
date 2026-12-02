<?php

declare(strict_types=1);

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Models\Block;
use ApiMedia\Tgs\Models\BlockPlacement;
use ApiMedia\Tgs\Services\CanvasPersistence;
use ApiMedia\Tgs\Support\HostDescriptor;
use ApiMedia\Tgs\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\TgsDemo;

class CanvasPersistencePlacementSelectionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function delete_without_a_placement_id_removes_the_first_ranked_match(): void
    {
        [$persistence, $host, $shared, $neighbor, $createdFirst, $rankedFirst] = $this->ownedFixture();

        $persistence->deleteBlock($host, $host->containerType, $host->containerId, $host->slot, $shared->id);

        $this->assertSame([$createdFirst->id, $neighbor->id], $this->placementIds($host));
        $this->assertFalse(BlockPlacement::query()->whereKey($rankedFirst->id)->exists());
        $this->assertNull($shared->fresh()->deleted_at);
    }

    #[Test]
    public function delete_with_a_placement_id_removes_only_the_selected_ranked_second_match(): void
    {
        [$persistence, $host, $shared, $neighbor, $createdFirst, $rankedFirst] = $this->ownedFixture();

        $persistence->deleteBlock(
            $host, $host->containerType, $host->containerId, $host->slot, $shared->id, $createdFirst->id,
        );

        $this->assertSame([$rankedFirst->id, $neighbor->id], $this->placementIds($host));
        $this->assertFalse(BlockPlacement::query()->whereKey($createdFirst->id)->exists());
        $this->assertNull($shared->fresh()->deleted_at);
    }

    #[Test]
    public function delete_with_a_mismatched_placement_id_is_a_no_op(): void
    {
        [$persistence, $host, $shared, $neighborPlacement, $createdFirst, $rankedFirst] = $this->ownedFixture();
        $before = $this->placementIds($host);

        $persistence->deleteBlock(
            $host, $host->containerType, $host->containerId, $host->slot, $shared->id, $neighborPlacement->id,
        );

        $this->assertSame($before, $this->placementIds($host));
        $this->assertSame([$rankedFirst->id, $createdFirst->id, $neighborPlacement->id], $before);
        $this->assertNull($shared->fresh()->deleted_at);
    }

    #[Test]
    public function duplicate_without_a_placement_id_inserts_after_the_first_ranked_match(): void
    {
        [$persistence, $host, $shared, $neighbor, $createdFirst, $rankedFirst] = $this->ownedFixture();

        $clone = $persistence->duplicateBlock(
            $host, $host->containerType, $host->containerId, $host->slot, $shared->id,
        );

        $this->assertNotNull($clone);
        $clonePlacement = BlockPlacement::query()->where('block_id', $clone->id)->sole();
        $this->assertSame(
            [$rankedFirst->id, $clonePlacement->id, $createdFirst->id, $neighbor->id],
            $this->placementIds($host),
        );
    }

    #[Test]
    public function duplicate_with_a_placement_id_inserts_after_the_selected_ranked_second_match(): void
    {
        [$persistence, $host, $shared, $neighbor, $createdFirst, $rankedFirst] = $this->ownedFixture();

        $clone = $persistence->duplicateBlock(
            $host, $host->containerType, $host->containerId, $host->slot, $shared->id, $createdFirst->id,
        );

        $this->assertNotNull($clone);
        $clonePlacement = BlockPlacement::query()->where('block_id', $clone->id)->sole();
        $this->assertSame(
            [$rankedFirst->id, $createdFirst->id, $clonePlacement->id, $neighbor->id],
            $this->placementIds($host),
        );
    }

    #[Test]
    public function duplicate_with_a_mismatched_placement_id_is_refused(): void
    {
        [$persistence, $host, $shared, $neighborPlacement] = $this->ownedFixture();
        $before = $this->placementIds($host);
        $blockCount = Block::query()->count();

        $clone = $persistence->duplicateBlock(
            $host, $host->containerType, $host->containerId, $host->slot, $shared->id, $neighborPlacement->id,
        );

        $this->assertNull($clone);
        $this->assertSame($blockCount, Block::query()->count());
        $this->assertSame($before, $this->placementIds($host));
    }

    #[Test]
    public function detach_without_a_placement_id_replaces_the_first_ranked_match(): void
    {
        [$persistence, $host, $foreign, $neighbor, $createdFirst, $rankedFirst] = $this->foreignFixture();
        $rank = $rankedFirst->rank;

        $clone = $persistence->detachBlock(
            $host, $host->containerType, $host->containerId, $host->slot, $foreign->id,
        );

        $this->assertNotNull($clone);
        $this->assertSame([$rankedFirst->id, $createdFirst->id, $neighbor->id], $this->placementIds($host));
        $this->assertSame($clone->id, $rankedFirst->fresh()->block_id);
        $this->assertSame($rank, $rankedFirst->fresh()->rank);
        $this->assertSame($foreign->id, $createdFirst->fresh()->block_id);
    }

    #[Test]
    public function detach_with_a_placement_id_replaces_the_selected_ranked_second_match(): void
    {
        [$persistence, $host, $foreign, $neighbor, $createdFirst, $rankedFirst] = $this->foreignFixture();
        $rank = $createdFirst->rank;

        $clone = $persistence->detachBlock(
            $host,
            $host->containerType,
            $host->containerId,
            $host->slot,
            $foreign->id,
            placementId: $createdFirst->id,
        );

        $this->assertNotNull($clone);
        $this->assertSame([$rankedFirst->id, $createdFirst->id, $neighbor->id], $this->placementIds($host));
        $this->assertSame($foreign->id, $rankedFirst->fresh()->block_id);
        $this->assertSame($clone->id, $createdFirst->fresh()->block_id);
        $this->assertSame($rank, $createdFirst->fresh()->rank);
    }

    #[Test]
    public function detach_with_a_mismatched_placement_id_is_refused(): void
    {
        [$persistence, $host, $foreign, $neighborPlacement] = $this->foreignFixture();
        $before = $this->placementIds($host);
        $blockCount = Block::query()->count();

        $clone = $persistence->detachBlock(
            $host,
            $host->containerType,
            $host->containerId,
            $host->slot,
            $foreign->id,
            placementId: $neighborPlacement->id,
        );

        $this->assertNull($clone);
        $this->assertSame($blockCount, Block::query()->count());
        $this->assertSame($before, $this->placementIds($host));
    }

    #[Test]
    public function move_without_a_placement_id_moves_the_first_ranked_match(): void
    {
        [$persistence, $host, $shared, $neighbor, $createdFirst, $rankedFirst] = $this->ownedFixture();
        $destinationHost = $this->host();
        $destinationNeighbor = $persistence->addBlock(
            $destinationHost,
            $destinationHost->containerType,
            $destinationHost->containerId,
            $destinationHost->slot,
            'content',
            ['content' => 'Destination'],
        );

        $moved = $persistence->moveBlock(
            $host,
            $destinationHost,
            $host->containerType,
            $host->containerId,
            $host->slot,
            $shared->id,
            $destinationHost->containerType,
            $destinationHost->containerId,
            $destinationHost->slot,
        );

        $this->assertTrue($moved);
        $this->assertSame([$createdFirst->id, $neighbor->id], $this->placementIds($host));
        $this->assertSame([$destinationNeighbor->placements()->sole()->id, $rankedFirst->id], $this->placementIds($destinationHost));
    }

    #[Test]
    public function move_with_a_placement_id_moves_the_selected_ranked_second_match(): void
    {
        [$persistence, $host, $shared, $neighbor, $createdFirst, $rankedFirst] = $this->ownedFixture();
        $destinationHost = $this->host();

        $moved = $persistence->moveBlock(
            $host,
            $destinationHost,
            $host->containerType,
            $host->containerId,
            $host->slot,
            $shared->id,
            $destinationHost->containerType,
            $destinationHost->containerId,
            $destinationHost->slot,
            placementId: $createdFirst->id,
        );

        $this->assertTrue($moved);
        $this->assertSame([$rankedFirst->id, $neighbor->id], $this->placementIds($host));
        $this->assertSame([$createdFirst->id], $this->placementIds($destinationHost));
    }

    #[Test]
    public function move_with_a_mismatched_placement_id_is_refused(): void
    {
        [$persistence, $host, $shared, $neighborPlacement] = $this->ownedFixture();
        $destinationHost = $this->host();
        $before = $this->placementIds($host);

        $moved = $persistence->moveBlock(
            $host,
            $destinationHost,
            $host->containerType,
            $host->containerId,
            $host->slot,
            $shared->id,
            $destinationHost->containerType,
            $destinationHost->containerId,
            $destinationHost->slot,
            placementId: $neighborPlacement->id,
        );

        $this->assertFalse($moved);
        $this->assertSame($before, $this->placementIds($host));
        $this->assertSame([], $this->placementIds($destinationHost));
    }

    /** @return array{CanvasPersistence, HostDescriptor, Block, BlockPlacement, BlockPlacement, BlockPlacement} */
    private function ownedFixture(): array
    {
        $host = $this->host();
        $persistence = app(CanvasPersistence::class);
        $shared = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'content', ['content' => 'Shared'],
        );
        $createdFirst = $shared->placements()->sole();
        $neighbor = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'content', ['content' => 'Neighbor'],
        );
        $neighborPlacement = $neighbor->placements()->sole();
        $rankedFirst = $persistence->insertReference(
            $host, $host->containerType, $host->containerId, $host->slot, $shared->id, position: 0,
        );

        $this->assertGreaterThan($createdFirst->id, $rankedFirst->id);
        $this->assertLessThan($createdFirst->rank, $rankedFirst->rank);

        return [$persistence, $host, $shared, $neighborPlacement, $createdFirst, $rankedFirst];
    }

    /** @return array{CanvasPersistence, HostDescriptor, Block, BlockPlacement, BlockPlacement, BlockPlacement} */
    private function foreignFixture(): array
    {
        $host = $this->host();
        $persistence = app(CanvasPersistence::class);
        $foreign = Block::forceCreate([
            'id' => 'FOREIGN-PLACEMENT',
            'type' => 'content',
            'data' => ['content' => 'Foreign'],
            'owner_container_type' => 'settings',
            'owner_container_id' => 'block_library.value',
            'committed_at' => now(),
        ]);
        $createdFirst = $persistence->insertReference(
            $host, $host->containerType, $host->containerId, $host->slot, $foreign->id,
        );
        $neighbor = $persistence->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'content', ['content' => 'Neighbor'],
        );
        $neighborPlacement = $neighbor->placements()->sole();
        $rankedFirst = $persistence->insertReference(
            $host, $host->containerType, $host->containerId, $host->slot, $foreign->id, position: 0,
        );

        $this->assertGreaterThan($createdFirst->id, $rankedFirst->id);
        $this->assertLessThan($createdFirst->rank, $rankedFirst->rank);

        return [$persistence, $host, $foreign, $neighborPlacement, $createdFirst, $rankedFirst];
    }

    private function host(): HostDescriptor
    {
        return HostDescriptor::forModelSlot(TgsDemo::factory()->create(), 'content');
    }

    /** @return list<int> */
    private function placementIds(HostDescriptor $host): array
    {
        return BlockPlacement::query()
            ->where('container_type', $host->containerType)
            ->where('container_id', $host->containerId)
            ->where('slot', $host->slot)
            ->orderBy('rank')
            ->pluck('id')
            ->all();
    }
}
