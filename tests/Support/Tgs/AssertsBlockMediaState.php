<?php

namespace ApiMedia\Tgs\Tests\Support\Tgs;

use ApiMedia\Tgs\Models\BlockMedia;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\TestCase;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

use function hash;
use function ksort;

/** @mixin TestCase */
trait AssertsBlockMediaState
{
    protected const MEDIA_CONVERSIONS = ['tiny', 'thumb', 'medium', 'large'];

    protected function assertMediaFilesExist(Media $media): void
    {
        $this->assertEqualsCanonicalizing(self::MEDIA_CONVERSIONS, $media->getMediaConversionNames());
        foreach (['', ...self::MEDIA_CONVERSIONS] as $conversion) {
            Storage::disk('public')->assertExists(ltrim($media->getPathRelativeToRoot($conversion), '/'));
        }
    }

    /** @return list<array<string, mixed>> */
    protected function mediaRows(): array
    {
        return BlockMedia::query()->orderBy('id')->get()
            ->map(fn (BlockMedia $media): array => $media->getRawOriginal())
            ->all();
    }

    /** @return array<string, string> */
    protected function fileHashes(): array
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
