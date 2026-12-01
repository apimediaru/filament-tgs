<?php

declare(strict_types=1);

namespace ApiMedia\Tgs\Support\Media;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/** @internal */
final class MediaTransactionCleanup
{
    public static function register(Connection $connection, Media $media): void
    {
        $connection->afterRollBack(static function () use ($media): void {
            self::removeFilesSafely($media);
        });
    }

    public static function deleteFilesAfterCommit(Connection $connection, Media $media): void
    {
        $connection->afterCommit(static function () use ($media): void {
            self::removeFilesSafely($media);
        });
    }

    private static function removeFilesSafely(Media $media): void
    {
        if ($media->getKey() === null) {
            return;
        }

        try {
            self::removeFiles($media);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private static function removeFiles(Media $media): void
    {
        $filesystem = app(Filesystem::class);
        $filesystem->removeAllFiles($media);

        // A prefix like "/media" makes Spatie's conversion paths disagree with the disk listing.
        if (str_starts_with($filesystem->getConversionDirectory($media), '/')) {
            $paths = array_map(
                static fn (string $name): string => ltrim($media->getPathRelativeToRoot($name), '/'),
                $media->getMediaConversionNames(),
            );
            Storage::disk($media->conversions_disk)->delete($paths);
        }
    }
}
