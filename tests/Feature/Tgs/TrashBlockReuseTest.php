<?php

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Models\Block;
use ApiMedia\Tgs\Models\BlockDeletion;
use ApiMedia\Tgs\Models\BlockPlacement;
use ApiMedia\Tgs\Services\CanvasPersistence;
use ApiMedia\Tgs\Support\HostDescriptor;
use ApiMedia\Tgs\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\TgsDemo;

class TrashBlockReuseTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_block_must_be_restored_before_it_can_be_copied_or_referenced_again(): void
    {
        $owner = TgsDemo::factory()->create();
        $consumer = TgsDemo::factory()->create();
        $ownerHost = HostDescriptor::forModelSlot($owner, 'content');
        $consumerHost = HostDescriptor::forModelSlot($consumer, 'content');
        $persistence = app(CanvasPersistence::class);

        $source = $persistence->addBlock(
            $ownerHost,
            $ownerHost->containerType,
            $ownerHost->containerId,
            $ownerHost->slot,
            'content',
            ['content' => 'reusable'],
        );

        $copyBeforeDeletion = $persistence->copyBlockInto(
            $consumerHost,
            $consumerHost->containerType,
            $consumerHost->containerId,
            $consumerHost->slot,
            $source->id,
        );
        $referenceBeforeDeletion = $persistence->insertReference(
            $consumerHost,
            $consumerHost->containerType,
            $consumerHost->containerId,
            $consumerHost->slot,
            $source->id,
        );

        $this->assertNotNull($copyBeforeDeletion);
        $this->assertNotSame($source->id, $copyBeforeDeletion->id);
        $this->assertSame($source->id, $referenceBeforeDeletion?->block_id);

        $persistence->forceDeleteEverywhere($source->id);

        $deletion = BlockDeletion::query()->where('block_id', $source->id)->sole();
        $trashedSource = Block::query()->findOrFail($source->id);
        $blockCount = Block::query()->count();
        $deletionCount = BlockDeletion::query()->count();
        $placementCount = BlockPlacement::query()->count();

        $this->assertNotNull($trashedSource->deleted_at);
        $this->assertSame($deletion->transaction_id, $trashedSource->deleted_op_id);

        $this->assertNull($persistence->copyBlockInto(
            $consumerHost,
            $consumerHost->containerType,
            $consumerHost->containerId,
            $consumerHost->slot,
            $source->id,
        ));
        $this->assertNull($persistence->insertReference(
            $consumerHost,
            $consumerHost->containerType,
            $consumerHost->containerId,
            $consumerHost->slot,
            $source->id,
        ));
        $this->assertSame($blockCount, Block::query()->count());
        $this->assertSame($deletionCount, BlockDeletion::query()->count());
        $this->assertSame($placementCount, BlockPlacement::query()->count());
        $this->assertSame($deletion->transaction_id, $trashedSource->refresh()->deleted_op_id);

        $this->assertNotNull($persistence->restoreBlock($deletion->id));

        $restoredPersistence = app(CanvasPersistence::class);
        $copyAfterRestore = $restoredPersistence->copyBlockInto(
            $consumerHost,
            $consumerHost->containerType,
            $consumerHost->containerId,
            $consumerHost->slot,
            $source->id,
        );
        $referenceAfterRestore = $restoredPersistence->insertReference(
            $consumerHost,
            $consumerHost->containerType,
            $consumerHost->containerId,
            $consumerHost->slot,
            $source->id,
        );

        $restoredSource = Block::query()->findOrFail($source->id);
        $this->assertNotNull($copyAfterRestore);
        $this->assertNotSame($source->id, $copyAfterRestore->id);
        $this->assertNotSame($copyBeforeDeletion->id, $copyAfterRestore->id);
        $this->assertSame($source->id, $referenceAfterRestore->block_id);
        $this->assertSame($source->id, $restoredSource->id);
        $this->assertNull($restoredSource->deleted_at);
        $this->assertNull($restoredSource->deleted_op_id);
    }
}
