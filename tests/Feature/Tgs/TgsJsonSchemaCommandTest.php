<?php

declare(strict_types=1);

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Output\BufferedOutput;
use Workbench\App\Models\TgsDemo;

class TgsJsonSchemaCommandTest extends TestCase
{
    #[Test]
    public function it_prints_a_delivery_schema_for_the_registered_host(): void
    {
        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('tgs:json-schema', ['host' => TgsDemo::tgsHostKey()], $output));
        $schema = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);
        $this->assertContains(['$ref' => '#/$defs/popup'], $schema['properties']['blocks']['items']['oneOf']);
        $this->assertSame(
            [['$ref' => '#/$defs/tab_item']],
            $schema['$defs']['tabs']['properties']['items']['items']['oneOf'],
        );
        $this->assertNotContains(['$ref' => '#/$defs/tab_item'], $schema['properties']['blocks']['items']['oneOf']);
    }

    #[Test]
    public function it_rejects_an_unknown_host(): void
    {
        $this->artisan('tgs:json-schema', ['host' => 'unknown_host'])->assertFailed();
    }
}
