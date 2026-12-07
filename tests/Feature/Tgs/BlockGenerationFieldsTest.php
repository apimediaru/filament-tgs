<?php

namespace ApiMedia\Tgs\Tests\Feature\Tgs;

use ApiMedia\Tgs\Support\TgsBlockRegistry;
use ApiMedia\Tgs\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class BlockGenerationFieldsTest extends TestCase
{
    #[Test]
    public function the_registry_exposes_only_model_authored_fields(): void
    {
        $registry = app(TgsBlockRegistry::class);
        foreach ([
            'content' => ['content'], 'picture' => ['image_prompt', 'alt', 'caption'],
            'collapse' => ['title'], 'tab_item' => ['title'], 'accordion_item' => ['title'],
            'code' => [], 'tabs' => [], 'column' => [],
        ] as $type => $keys) {
            $fields = $registry->get($type)->generationFields();
            $this->assertSame($keys, array_keys($fields));
            foreach ($fields as $field) {
                $this->assertNotEmpty($field['description']);
            }
        }
    }
}
