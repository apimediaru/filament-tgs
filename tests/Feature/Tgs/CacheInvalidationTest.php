<?php

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Events\TgsCacheInvalidated;
use ApiMedia\Tgs\Events\TgsContentChanged;
use ApiMedia\Tgs\Livewire\TgsCanvas;
use ApiMedia\Tgs\Models\BlockPlacement;
use ApiMedia\Tgs\Models\Canvas;
use ApiMedia\Tgs\Services\CanvasPersistence;
use ApiMedia\Tgs\Support\Contracts\InvalidatesCache;
use ApiMedia\Tgs\Support\HostDescriptor;
use ApiMedia\Tgs\Support\LaravelSiteCacheInvalidator;
use ApiMedia\Tgs\Support\TgsHostRegistry;
use ApiMedia\Tgs\Tests\Fixtures\RecordingSiteCacheInvalidator;
use ApiMedia\Tgs\Tests\TestCase;
use ApiMedia\Tgs\TgsPlugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\Events\ConversionHasBeenCompletedEvent;
use Workbench\App\Models\TgsDemo;
use Workbench\App\Models\User;

class CacheInvalidationTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        // migrate:fresh also removes the demo tables loaded by Testbench before it.
        $this->loadMigrationsFrom(__DIR__.'/../../../workbench/database/migrations');
    }

    public static function hostKinds(): array
    {
        return [['named'], ['embedded'], ['host']];
    }

    /** @return array{Model, HostDescriptor} */
    private function createTarget(string $kind, bool $fakeInvalidation = true): array
    {
        if ($kind === 'host') {
            app(TgsHostRegistry::class)->hosts([CacheInvalidationHost::class]);
            $target = CacheInvalidationHost::create(['name' => 'Cached host']);
            $host = $target->canvasDescriptor('content');
        } else {
            if ($kind === 'embedded') {
                $target = Canvas::createEmbedded();
                Canvas::claim([$target->id], 'audit-owner', ['audit-output']);
            } else {
                config(['tgs.named_canvas_cache_keys.audit' => ['audit-output']]);
                $target = Canvas::named('audit');
            }
            $host = $target->hostDescriptor();
        }
        app(CanvasPersistence::class)->addBlock(
            $host, $host->containerType, $host->containerId, $host->slot, 'content', ['content' => 'old'],
        );
        Cache::put('audit-output', 'old');
        if ($fakeInvalidation) {
            Event::fake([TgsCacheInvalidated::class]);
        }

        return [$target, $host];
    }

    #[Test]
    #[DataProvider('hostKinds')]
    public function deletion_without_an_outer_transaction_does_not_leave_a_refilled_cache_entry(string $kind): void
    {
        [$target] = $this->createTarget($kind, fakeInvalidation: false);
        $invalidations = 0;

        Event::listen(TgsCacheInvalidated::class, function (TgsCacheInvalidated $event) use ($target, &$invalidations): void {
            if ($event->key !== 'audit-output') {
                return;
            }

            $invalidations++;
            if ($target->newQuery()->whereKey($target->getKey())->exists()) {
                Cache::put($event->key, 'refilled from the existing row');
            }
        });

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame('old', Cache::get('audit-output'));
        $this->assertTrue($target->delete());
        $this->assertFalse($target->newQuery()->whereKey($target->getKey())->exists());
        $this->assertSame(1, $invalidations);
        $this->assertNull(Cache::get('audit-output'));
    }

    #[Test]
    #[DataProvider('hostKinds')]
    public function a_deletion_veto_rolls_back_the_cascade(string $kind): void
    {
        [$target, $host] = $this->createTarget($kind);
        $target::deleting(fn (): bool => false);

        $this->assertFalse($target->delete());
        $this->assertTrue($target->newQuery()->whereKey($target->getKey())->exists());
        $this->assertTrue(BlockPlacement::query()->where([
            'container_type' => $host->containerType,
            'container_id' => $host->containerId,
            'slot' => $host->slot,
        ])->exists());
        $this->assertSame('old', Cache::get('audit-output'));
        Event::assertNotDispatched(TgsCacheInvalidated::class);
    }

    #[Test]
    public function a_canvas_veto_cancels_deletion_of_its_model_host(): void
    {
        [$target] = $this->createTarget('host');
        Canvas::deleting(fn (): bool => false);

        $this->assertFalse($target->delete());
        $this->assertTrue($target->newQuery()->whereKey($target->getKey())->exists());
        $this->assertSame('old', Cache::get('audit-output'));
        Event::assertNotDispatched(TgsCacheInvalidated::class);
    }

    #[Test]
    #[DataProvider('hostKinds')]
    public function deletion_invalidates_cache_only_after_commit(string $kind): void
    {
        [$target, $host] = $this->createTarget($kind);
        DB::transaction(function () use ($target): void {
            $target->delete();
            $this->assertSame('old', Cache::get('audit-output'));
            Event::assertNotDispatched(TgsCacheInvalidated::class);
        });

        $this->assertNull(Cache::get('audit-output'));
        Event::assertDispatchedTimes(TgsCacheInvalidated::class, 1);
        Event::assertDispatched(TgsCacheInvalidated::class, fn ($event): bool => $event->key === 'audit-output' && $event->host == $host);
    }

    #[Test]
    #[DataProvider('hostKinds')]
    public function outer_rollback_preserves_cache_after_a_nested_deletion(string $kind): void
    {
        [$target] = $this->createTarget($kind);
        try {
            DB::transaction(function () use ($target): void {
                DB::transaction(fn () => $target->delete());
                $this->assertSame('old', Cache::get('audit-output'));
                Event::assertNotDispatched(TgsCacheInvalidated::class);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('rollback', $exception->getMessage());
        }

        $this->assertNotNull($target->newQuery()->find($target->getKey()));
        $this->assertSame('old', Cache::get('audit-output'));
        Event::assertNotDispatched(TgsCacheInvalidated::class);
    }

    #[Test]
    public function a_change_without_a_transaction_invalidates_immediately(): void
    {
        [, $host] = $this->createTarget('host');
        TgsContentChanged::dispatch($host);
        $this->assertNull(Cache::get('audit-output'));
        Event::assertDispatchedTimes(TgsCacheInvalidated::class, 1);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_site_handler_receives_deleted_host_keys_only_after_commit(bool $outerTransaction): void
    {
        [$canvas, $host] = $this->createTarget('named');
        Filament::setCurrentPanel(null);
        Panel::make()->id('site-cache')->plugin(TgsPlugin::make()->siteCache(RecordingSiteCacheInvalidator::class));
        Panel::make()->id('second')->plugin(TgsPlugin::make()->siteCache(RecordingSiteCacheInvalidator::class));
        $handler = new RecordingSiteCacheInvalidator;
        app()->instance(RecordingSiteCacheInvalidator::class, $handler);

        if ($outerTransaction) {
            DB::transaction(function () use ($canvas, $handler): void {
                $canvas->delete();
                $this->assertSame([], $handler->calls);
                $this->assertSame('old', Cache::get('audit-output'));
            });
        } else {
            $canvas->delete();
        }

        $this->assertNull($canvas->newQuery()->find($canvas->getKey()));
        $this->assertEquals([[$host, ['audit-output']]], $handler->calls);
        $this->assertSame('old', Cache::get('audit-output'));
        Event::assertNotDispatched(TgsCacheInvalidated::class);
    }

    public static function conflictingSiteHandlers(): iterable
    {
        yield 'two classes' => [RecordingSiteCacheInvalidator::class, LaravelSiteCacheInvalidator::class];
        yield 'two classes in reverse order' => [LaravelSiteCacheInvalidator::class, RecordingSiteCacheInvalidator::class];
        yield 'class and disabled' => [RecordingSiteCacheInvalidator::class, false];
        yield 'disabled and class' => [false, RecordingSiteCacheInvalidator::class];
    }

    /**
     * @param  class-string<RecordingSiteCacheInvalidator|LaravelSiteCacheInvalidator>|false  $first
     * @param  class-string<RecordingSiteCacheInvalidator|LaravelSiteCacheInvalidator>|false  $second
     */
    #[Test]
    #[DataProvider('conflictingSiteHandlers')]
    public function different_panels_cannot_choose_conflicting_site_cache_modes(string|false $first, string|false $second): void
    {
        Panel::make()->id('first-site-panel')->plugin(TgsPlugin::make()->siteCache($first));
        Panel::make()->id('second-site-panel')->plugin(TgsPlugin::make()->siteCache($second));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Conflicting TGS site cache registrations');
        TgsContentChanged::dispatch(new HostDescriptor('missing', '1', 'content'));
    }

    #[Test]
    public function disabling_site_cache_keeps_the_content_signal_and_block_media_metadata(): void
    {
        Storage::fake('public');
        [$canvas, $host] = $this->createTarget('named');
        Panel::make()->id('site-cache')->plugin(TgsPlugin::make()->siteCache(false));
        $block = app(CanvasPersistence::class)->addBlock($host, 'canvas', (string) $canvas->getKey(), 'content', 'content', []);
        $contentChanges = [];
        Event::listen(TgsContentChanged::class, function (TgsContentChanged $event) use (&$contentChanges): void {
            $contentChanges[] = $event->host;
        });

        $media = $block->addMedia(UploadedFile::fake()->image('photo.jpg', 24, 16))->toMediaCollection();

        $this->assertContainsEquals($host, $contentChanges);
        $this->assertNotEmpty($media->fresh()->getCustomProperty('conversions'));
        $this->assertTrue($canvas->delete());
        $this->assertSame('old', Cache::get('audit-output'));
        Event::assertNotDispatched(TgsCacheInvalidated::class);
    }

    #[Test]
    public function a_site_handler_uses_final_keys_and_discards_rolled_back_changes(): void
    {
        [$canvas, $host] = $this->createTarget('embedded');
        Panel::make()->id('site-cache')->plugin(TgsPlugin::make()->siteCache(RecordingSiteCacheInvalidator::class));
        $handler = new RecordingSiteCacheInvalidator;
        app()->instance(RecordingSiteCacheInvalidator::class, $handler);

        DB::beginTransaction();
        DB::transaction(fn () => $canvas->delete());
        DB::rollBack();
        $this->assertNotNull($canvas->newQuery()->find($canvas->getKey()));
        $this->assertSame([], $handler->calls);

        DB::transaction(function () use ($canvas, $host, $handler): void {
            TgsContentChanged::dispatch($host);
            Canvas::claim([$canvas->getKey()], 'audit-owner', ['audit-output', 'new-output']);
            $this->assertSame([], $handler->calls);
        });
        $this->assertEquals([[$host, ['audit-output', 'new-output']]], $handler->calls);

        TgsContentChanged::dispatch(new HostDescriptor('missing', '1', 'content'));
        $this->assertCount(1, $handler->calls);
        TgsContentChanged::dispatch($host);
        $this->assertCount(2, $handler->calls);
    }

    #[Test]
    public function the_site_handler_receives_all_roots_of_a_shared_nested_block(): void
    {
        Storage::fake('public');
        Filament::setCurrentPanel(null);
        config(['tgs.named_canvas_cache_keys' => ['first' => ['first-output'], 'second' => ['second-output']]]);
        $first = Canvas::named('first')->hostDescriptor();
        $second = Canvas::named('second')->hostDescriptor();
        $persistence = app(CanvasPersistence::class);
        $column = $persistence->addBlock($first, 'canvas', $first->containerId, 'content', 'column', []);
        $block = $persistence->addBlock($first, 'block', $column->id, 'content', 'content', ['content' => 'old']);
        $persistence->insertReference($second, 'canvas', $second->containerId, 'content', $column->id);
        $media = $block->addMedia(UploadedFile::fake()->image('photo.jpg'))->toMediaCollection();
        Panel::make()->id('site-cache')->plugin(TgsPlugin::make()->siteCache(RecordingSiteCacheInvalidator::class));
        $handler = new RecordingSiteCacheInvalidator;
        app()->instance(RecordingSiteCacheInvalidator::class, $handler);

        $persistence->editBlockData($first, $block->id, ['content' => 'new']);
        $this->assertEqualsCanonicalizing([[$first, ['first-output']], [$second, ['second-output']]], $handler->calls);

        $handler->calls = [];
        event(new ConversionHasBeenCompletedEvent($media->fresh(), Conversion::create('late')));
        $this->assertEqualsCanonicalizing(
            ['first-output', 'second-output'],
            array_values(array_unique(array_merge(...array_column($handler->calls, 1)))),
        );
    }

    #[Test]
    public function deleting_shared_column_text_invalidates_the_first_cached_article_and_news_responses_after_commit(): void
    {
        $this->actingAs(new User([
            'name' => 'Editor',
            'email' => 'cache-editor@example.test',
            'password' => 'test-password',
        ]));
        app(TgsHostRegistry::class)->hosts([
            CacheInvalidationArticleHost::class,
            CacheInvalidationNewsHost::class,
        ]);
        $article = CacheInvalidationArticleHost::create(['name' => 'Article']);
        $news = CacheInvalidationNewsHost::create(['name' => 'News']);
        $articleHost = $article->canvasDescriptor('content');
        $newsHost = $news->canvasDescriptor('content');
        $persistence = app(CanvasPersistence::class);
        $column = $persistence->addBlock(
            $articleHost,
            $articleHost->containerType,
            $articleHost->containerId,
            $articleHost->slot,
            'double_column',
            [],
        );
        $text = $persistence->addBlock(
            $articleHost,
            'block',
            $column->id,
            'left',
            'content',
            ['content' => 'Shared cache sentinel'],
        );
        $placementId = BlockPlacement::query()
            ->where('container_type', 'block')
            ->where('container_id', $column->id)
            ->where('slot', 'left')
            ->where('block_id', $text->id)
            ->value('id');
        $persistence->insertReference(
            $newsHost,
            $newsHost->containerType,
            $newsHost->containerId,
            $newsHost->slot,
            $column->id,
        );
        $canvas = Livewire::test(TgsCanvas::class, ['canvasId' => $article->canvas('content')->id])
            ->assertSuccessful()
            ->instance();
        $this->assertInstanceOf(TgsCanvas::class, $canvas);

        $articleBuilds = "test:article-builds:{$article->getKey()}";
        $newsBuilds = "test:news-builds:{$news->getKey()}";
        Cache::put($articleBuilds, 0);
        Cache::put($newsBuilds, 0);
        $cachedResponse = static function (CacheInvalidationHost $host, string $buildCounterKey): array {
            return Cache::remember($host->cacheKeysToInvalidate()[0], now()->addHour(), static function () use ($host, $buildCounterKey): array {
                Cache::increment($buildCounterKey);

                return ['content' => $host->fresh()->getContent('content')];
            });
        };
        Route::get('/api/articles/{article}', static fn (string $article): array => $cachedResponse(
            CacheInvalidationArticleHost::findOrFail($article),
            $articleBuilds,
        ));
        Route::get('/api/news/{news}', static fn (string $news): array => $cachedResponse(
            CacheInvalidationNewsHost::findOrFail($news),
            $newsBuilds,
        ));

        foreach (["/api/articles/{$article->getKey()}", "/api/news/{$news->getKey()}"] as $uri) {
            $this->getJson($uri)
                ->assertOk()
                ->assertJsonPath('content.0.id', $column->id)
                ->assertJsonPath('content.0.type', 'double_column')
                ->assertJsonPath('content.0.left.0.content', 'Shared cache sentinel');
            $this->getJson($uri)
                ->assertOk()
                ->assertJsonPath('content.0.left.0.content', 'Shared cache sentinel');
        }
        $this->assertSame(1, Cache::get($articleBuilds));
        $this->assertSame(1, Cache::get($newsBuilds));

        $this->assertSame(0, DB::transactionLevel());
        DB::transaction(function () use ($article, $articleBuilds, $canvas, $column, $news, $newsBuilds, $placementId, $text): void {
            $canvas->deleteChildBlock($column->id, 'left', $text->id, (int) $placementId);

            $this->assertSame(1, DB::transactionLevel());
            $this->getJson("/api/articles/{$article->getKey()}")
                ->assertJsonPath('content.0.left.0.content', 'Shared cache sentinel');
            $this->getJson("/api/news/{$news->getKey()}")
                ->assertJsonPath('content.0.left.0.content', 'Shared cache sentinel');
            $this->assertSame(1, Cache::get($articleBuilds));
            $this->assertSame(1, Cache::get($newsBuilds));
        });
        $this->assertSame(0, DB::transactionLevel());

        $this->getJson("/api/articles/{$article->getKey()}")
            ->assertOk()
            ->assertJsonPath('content.0.id', $column->id)
            ->assertJsonPath('content.0.left', []);
        $this->getJson("/api/news/{$news->getKey()}")
            ->assertOk()
            ->assertJsonPath('content.0.id', $column->id)
            ->assertJsonPath('content.0.left', []);
        $this->assertSame(2, Cache::get($articleBuilds));
        $this->assertSame(2, Cache::get($newsBuilds));
    }

    #[Test]
    public function moving_shared_nested_text_invalidates_source_and_destination_responses_after_commit(): void
    {
        $this->actingAs(new User([
            'name' => 'Editor',
            'email' => 'move-cache-editor@example.test',
            'password' => 'test-password',
        ]));
        app(TgsHostRegistry::class)->hosts([
            CacheInvalidationArticleHost::class,
            CacheInvalidationNewsHost::class,
        ]);
        $article = CacheInvalidationArticleHost::create(['name' => 'Article']);
        $sourceNews = CacheInvalidationNewsHost::create(['name' => 'Source news']);
        $destinationNews = CacheInvalidationNewsHost::create(['name' => 'Destination news']);
        $articleHost = $article->canvasDescriptor('content');
        $sourceNewsHost = $sourceNews->canvasDescriptor('content');
        $destinationNewsHost = $destinationNews->canvasDescriptor('content');
        $persistence = app(CanvasPersistence::class);
        $sourceColumn = $persistence->addBlock(
            $articleHost,
            $articleHost->containerType,
            $articleHost->containerId,
            $articleHost->slot,
            'double_column',
            [],
        );
        $destinationColumn = $persistence->addBlock(
            $articleHost,
            $articleHost->containerType,
            $articleHost->containerId,
            $articleHost->slot,
            'double_column',
            [],
        );
        $text = $persistence->addBlock(
            $articleHost,
            'block',
            $sourceColumn->id,
            'left',
            'content',
            ['content' => 'Moved cache sentinel'],
        );
        $placementId = BlockPlacement::query()
            ->where('container_type', 'block')
            ->where('container_id', $sourceColumn->id)
            ->where('slot', 'left')
            ->where('block_id', $text->id)
            ->value('id');
        $persistence->insertReference(
            $sourceNewsHost,
            $sourceNewsHost->containerType,
            $sourceNewsHost->containerId,
            $sourceNewsHost->slot,
            $sourceColumn->id,
        );
        $persistence->insertReference(
            $destinationNewsHost,
            $destinationNewsHost->containerType,
            $destinationNewsHost->containerId,
            $destinationNewsHost->slot,
            $destinationColumn->id,
        );

        $buildKeys = [
            (string) $article->getKey() => "test:move-article-builds:{$article->getKey()}",
            (string) $sourceNews->getKey() => "test:move-source-news-builds:{$sourceNews->getKey()}",
            (string) $destinationNews->getKey() => "test:move-destination-news-builds:{$destinationNews->getKey()}",
        ];
        foreach ($buildKeys as $buildKey) {
            Cache::put($buildKey, 0);
        }
        $cachedResponse = static function (CacheInvalidationHost $host) use ($buildKeys): array {
            return Cache::remember($host->cacheKeysToInvalidate()[0], now()->addHour(), static function () use ($buildKeys, $host): array {
                Cache::increment($buildKeys[(string) $host->getKey()]);

                return ['content' => $host->fresh()->getContent('content')];
            });
        };
        Route::get('/api/articles/{article}', static fn (string $article): array => $cachedResponse(
            CacheInvalidationArticleHost::findOrFail($article),
        ));
        Route::get('/api/news/{news}', static fn (string $news): array => $cachedResponse(
            CacheInvalidationNewsHost::findOrFail($news),
        ));
        $articleUri = "/api/articles/{$article->getKey()}";
        $sourceNewsUri = "/api/news/{$sourceNews->getKey()}";
        $destinationNewsUri = "/api/news/{$destinationNews->getKey()}";

        foreach ([$articleUri, $sourceNewsUri, $destinationNewsUri] as $uri) {
            $this->getJson($uri)->assertOk();
            $this->getJson($uri)->assertOk();
        }
        $this->getJson($articleUri)
            ->assertJsonPath('content.0.left.0.content', 'Moved cache sentinel')
            ->assertJsonPath('content.1.right', []);
        $this->getJson($sourceNewsUri)
            ->assertJsonPath('content.0.left.0.content', 'Moved cache sentinel');
        $this->getJson($destinationNewsUri)
            ->assertJsonPath('content.0.right', []);
        foreach ($buildKeys as $buildKey) {
            $this->assertSame(1, Cache::get($buildKey));
        }

        $this->assertSame(0, DB::transactionLevel());
        DB::transaction(function () use (
            $article,
            $articleUri,
            $destinationColumn,
            $destinationNewsUri,
            $placementId,
            $sourceColumn,
            $sourceNewsUri,
            $text,
        ): void {
            Livewire::test(TgsCanvas::class, ['canvasId' => $article->canvas('content')->id])
                ->call(
                    'moveBlockAcrossSlots',
                    $text->id,
                    'block',
                    $sourceColumn->id,
                    'left',
                    'block',
                    $destinationColumn->id,
                    'right',
                    null,
                    null,
                    (int) $placementId,
                )
                ->assertSuccessful();

            $this->assertSame(1, DB::transactionLevel());
            $this->assertDatabaseHas('tgs_block_placements', [
                'id' => $placementId,
                'container_type' => 'block',
                'container_id' => $destinationColumn->id,
                'slot' => 'right',
                'block_id' => $text->id,
            ]);
            $this->getJson($articleUri)
                ->assertJsonPath('content.0.left.0.content', 'Moved cache sentinel')
                ->assertJsonPath('content.1.right', []);
            $this->getJson($sourceNewsUri)
                ->assertJsonPath('content.0.left.0.content', 'Moved cache sentinel');
            $this->getJson($destinationNewsUri)
                ->assertJsonPath('content.0.right', []);
        });
        $this->assertSame(0, DB::transactionLevel());

        $articleResponse = $this->getJson($articleUri)
            ->assertOk()
            ->assertJsonPath('content.0.left', [])
            ->assertJsonPath('content.1.right.0.content', 'Moved cache sentinel')
            ->assertJsonCount(1, 'content.1.right');
        $sourceResponse = $this->getJson($sourceNewsUri)
            ->assertOk()
            ->assertJsonPath('content.0.left', []);
        $destinationResponse = $this->getJson($destinationNewsUri)
            ->assertOk()
            ->assertJsonPath('content.0.right.0.content', 'Moved cache sentinel')
            ->assertJsonCount(1, 'content.0.right');
        $this->assertSame(1, substr_count($articleResponse->getContent(), 'Moved cache sentinel'));
        $this->assertSame(0, substr_count($sourceResponse->getContent(), 'Moved cache sentinel'));
        $this->assertSame(1, substr_count($destinationResponse->getContent(), 'Moved cache sentinel'));
        foreach ($buildKeys as $buildKey) {
            $this->assertSame(2, Cache::get($buildKey));
        }
    }

    #[Test]
    public function postgres_reader_can_refill_the_old_value_until_deletion_commits(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires two PostgreSQL connections.');
        }

        config(['database.connections.cache_reader' => config('database.connections.testing')]);
        $reader = DB::connection('cache_reader');
        try {
            [$canvas] = $this->createTarget('named');
            $rows = $reader->table($canvas->getTable())->where('id', $canvas->getKey());
            DB::transaction(function () use ($canvas, $rows): void {
                $canvas->delete();
                $this->assertNull($canvas->newQuery()->find($canvas->getKey()));
                $this->assertSame('old', Cache::get('audit-output'));
                $this->assertTrue($rows->exists());
                Cache::put('audit-output', 'refilled from the old row');
            });
            $this->assertFalse($rows->exists());
            $this->assertNull(Cache::get('audit-output'));

            [$canvas] = $this->createTarget('named');
            DB::beginTransaction();
            $canvas->delete();
            $this->assertTrue($reader->table($canvas->getTable())->where('id', $canvas->getKey())->exists());
            DB::rollBack();
            $this->assertNotNull($canvas->newQuery()->find($canvas->getKey()));
            $this->assertSame('old', Cache::get('audit-output'));
        } finally {
            DB::purge('cache_reader');
        }
    }

    #[Test]
    #[DataProvider('hostKinds')]
    public function postgres_reader_cannot_refill_after_standalone_deletion_invalidates_cache(string $kind): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires two PostgreSQL connections.');
        }

        config(['database.connections.cache_reader' => config('database.connections.testing')]);
        $reader = DB::connection('cache_reader');
        try {
            [$target] = $this->createTarget($kind, fakeInvalidation: false);
            $rows = $reader->table($target->getTable())->where($target->getKeyName(), $target->getKey());
            $deleted = false;
            $invalidated = false;

            $target::deleted(function () use ($rows, &$deleted): void {
                $this->assertTrue($rows->exists());
                Cache::put('audit-output', 'refilled before commit');
                $deleted = true;
            });
            Event::listen(TgsCacheInvalidated::class, function (TgsCacheInvalidated $event) use ($rows, &$invalidated): void {
                $this->assertSame('audit-output', $event->key);
                $this->assertFalse($rows->exists());
                $invalidated = true;
            });

            $this->assertSame(0, DB::transactionLevel());
            $this->assertTrue($target->delete());
            $this->assertTrue($deleted);
            $this->assertTrue($invalidated);
            $this->assertNull(Cache::get('audit-output'));
        } finally {
            DB::purge('cache_reader');
        }
    }

    #[Test]
    public function missing_and_non_cacheable_hosts_do_not_forget_unrelated_keys(): void
    {
        $host = TgsDemo::create(['name' => 'Uncached'])->canvasDescriptor('content');
        Cache::put('unrelated', 'keep');
        Event::fake([TgsCacheInvalidated::class]);
        TgsContentChanged::dispatch($host);
        TgsContentChanged::dispatch(new HostDescriptor('missing', '1', 'content'));
        $this->assertSame('keep', Cache::get('unrelated'));
        Event::assertNotDispatched(TgsCacheInvalidated::class);
    }

    #[Test]
    public function surviving_hosts_invalidate_both_captured_and_final_claim_keys(): void
    {
        [$canvas, $host] = $this->createTarget('embedded');
        Cache::put('new-output', 'old');
        DB::transaction(function () use ($canvas, $host): void {
            TgsContentChanged::dispatch($host);
            Canvas::claim([$canvas->getKey()], 'audit-owner', ['new-output']);
            $this->assertSame('old', Cache::get('audit-output'));
            $this->assertSame('old', Cache::get('new-output'));
        });
        $this->assertNull(Cache::get('audit-output'));
        $this->assertNull(Cache::get('new-output'));
        Event::assertDispatchedTimes(TgsCacheInvalidated::class, 2);
    }

    #[Test]
    public function shared_block_edits_and_late_media_events_invalidate_all_consumers(): void
    {
        Storage::fake('public');
        config(['tgs.named_canvas_cache_keys' => ['first' => ['first-output'], 'second' => ['second-output']]]);
        $first = Canvas::named('first')->hostDescriptor();
        $second = Canvas::named('second')->hostDescriptor();
        $persistence = app(CanvasPersistence::class);
        $block = $persistence->addBlock($first, $first->containerType, $first->containerId, $first->slot, 'content', ['content' => 'old']);
        $persistence->insertReference($second, $second->containerType, $second->containerId, $second->slot, $block->id);
        Cache::put('first-output', 'old');
        Cache::put('second-output', 'old');
        DB::transaction(function () use ($persistence, $first, $block): void {
            $persistence->editBlockData($first, $block->id, ['content' => 'new']);
            $this->assertSame('old', Cache::get('first-output'));
            $this->assertSame('old', Cache::get('second-output'));
        });
        $this->assertNull(Cache::get('first-output'));
        $this->assertNull(Cache::get('second-output'));

        $media = $block->addMedia(UploadedFile::fake()->image('photo.jpg'))->toMediaCollection();
        Cache::put('first-output', 'old');
        Cache::put('second-output', 'old');
        event(new ConversionHasBeenCompletedEvent($media->fresh(), Conversion::create('late')));
        $this->assertNull(Cache::get('first-output'));
        $this->assertNull(Cache::get('second-output'));
    }
}

class CacheInvalidationHost extends TgsDemo implements InvalidatesCache
{
    public static function tgsHostKey(): string
    {
        return 'cache_invalidation_host';
    }

    public function cacheKeysToInvalidate(): array
    {
        return ['audit-output'];
    }
}

class CacheInvalidationArticleHost extends CacheInvalidationHost
{
    public static function tgsHostKey(): string
    {
        return 'cache_invalidation_article';
    }

    public function cacheKeysToInvalidate(): array
    {
        return ["test:article-response:{$this->getKey()}"];
    }
}

class CacheInvalidationNewsHost extends CacheInvalidationHost
{
    public static function tgsHostKey(): string
    {
        return 'cache_invalidation_news';
    }

    public function cacheKeysToInvalidate(): array
    {
        return ["test:news-response:{$this->getKey()}"];
    }
}
