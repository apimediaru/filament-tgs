<?php

declare(strict_types=1);

namespace ApiMedia\Tgs\Support\Media;

use ApiMedia\Tgs\Models\Block;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @internal
 *
 * @extends FileAdder<Media>
 */
final class SeedBlockFileAdder extends FileAdder
{
    protected function attachMedia(Media $media): void
    {
        /** @var Block $block */
        $block = $this->subject;
        $media->setRelation('model', $block);

        // Spatie can throw after copying the file and before returning the media.
        MediaRollbackCleanup::register($block->getConnection(), $media);

        parent::attachMedia($media);
    }
}
