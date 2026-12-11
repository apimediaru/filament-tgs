<?php

declare(strict_types=1);

namespace ApiMedia\Tgs\Services;

use ApiMedia\Tgs\Data\Attributes\TgsJsonSchema;
use ApiMedia\Tgs\Data\Shared\TgsSectionData;
use ApiMedia\Tgs\Support\HostDescriptor;
use ApiMedia\Tgs\Support\TgsBlockRegistry;
use ApiMedia\Tgs\Support\TgsCommonSettings;
use BackedEnum;
use DateTimeInterface;
use LogicException;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataProperty;
use UnitEnum;

/** Describes the flattened JSON serialization of getContent() for a registered host. */
final readonly class TgsDeliverySchema
{
    public function __construct(
        private TgsBlockRegistry $registry,
        private TgsInsertionPolicy $insertion,
        private TgsCommonSettings $commonSettings,
        private DataConfig $data,
    ) {}

    /** @return array<string, mixed> */
    public function forHost(HostDescriptor $host): array
    {
        $definitions = [];
        $blocks = $this->blocks($host, null, null, $definitions);
        ksort($definitions);

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            ...$this->object(['blocks' => $blocks], ['blocks']),
            '$defs' => (object) $definitions,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @return array<string, mixed>
     */
    private function blocks(HostDescriptor $host, ?string $parent, ?string $slot, array &$definitions): array
    {
        $choices = [];
        foreach ($this->registry->all() as $class) {
            $key = $class::blockKey();
            if (! $this->insertion->allows($key, $parent, $slot, $host)) {
                continue;
            }

            $choices[] = ['$ref' => '#/$defs/'.$key];
            if (isset($definitions[$key])) {
                continue;
            }

            $block = $class::make();
            $dto = $class::deliveryDataClass() ?? throw new LogicException('Missing delivery DTO for TGS block '.$key);
            $definitions[$key] = []; // An unrestricted slot may refer back to this block.
            $slots = [];
            foreach ($block->blockSlots() as $childSlot) {
                $slots[$childSlot] = $this->blocks($host, $key, $childSlot, $definitions);
            }
            $definitions[$key] = $this->dto($dto, $definitions, $slots, $block->isChildOnlyBlock() ? null : $key);
        }

        return ['type' => 'array', 'items' => $choices === [] ? false : ['oneOf' => $choices]];
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @param  array<string, array<string, mixed>>  $slots
     * @return array<string, mixed>
     */
    private function dto(string $class, array &$definitions, array $slots = [], ?string $key = null): array
    {
        $properties = $key === null ? [] : ['type' => ['const' => $key]];
        $required = array_keys($properties);
        foreach ($this->data->getDataClass($class)->properties as $property) {
            if ($property->hidden || ($key !== null && $property->name === 'type')) {
                continue;
            }

            $name = $property->outputMappedName ?? $property->name;
            $properties[$name] = $slots[$property->name] ?? $this->property($property, $definitions);
            unset($slots[$property->name]);
            if (! $property->type->isOptional && $property->type->lazyType === null) {
                $required[] = $name;
            }
        }
        if ($slots !== []) {
            throw new LogicException($class.' is missing delivery properties for TGS slots: '.implode(', ', array_keys($slots)));
        }

        return $this->object($properties, $required);
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @return array<string, mixed>|true
     */
    private function property(DataProperty $property, array &$definitions): array|true
    {
        $type = $property->type;
        $keywords = array_filter((array) $property->attributes->first(TgsJsonSchema::class), static fn (?string $value): bool => $value !== null);

        if ($type->iterableItemType !== null) {
            $item = $this->namedType($type->iterableItemType, $definitions);
            $choices = [$type->iterableKeyType === 'string'
                ? ['type' => 'object', 'additionalProperties' => $item]
                : ['type' => 'array', 'items' => $item]];
        } else {
            $choices = [];
            foreach (array_keys($type->getAcceptedTypes()) as $name) {
                $choices[] = $this->namedType($name, $definitions);
            }
        }
        if ($type->isNullable && ! $type->isMixed) {
            $choices[] = ['type' => 'null'];
        }

        return match (count($choices)) {
            0 => $keywords === [] ? true : $keywords,
            1 => $choices[0] + $keywords,
            default => ['anyOf' => $choices] + $keywords,
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @return array<string, mixed>
     */
    private function namedType(string $name, array &$definitions): array
    {
        return match (true) {
            in_array($name, ['string', 'object', 'null'], true) => ['type' => $name],
            $name === 'int' => ['type' => 'integer'],
            $name === 'float' => ['type' => 'number'],
            $name === 'bool' => ['type' => 'boolean'],
            $name === 'true', $name === 'false' => ['const' => $name === 'true'],
            $name === 'array', $name === 'iterable' => ['type' => ['array', 'object']],
            is_a($name, DateTimeInterface::class, true) => ['type' => 'string'],
            is_a($name, UnitEnum::class, true) => ['enum' => array_map(static fn (UnitEnum $case) => $case instanceof BackedEnum ? $case->value : $case->name, $name::cases())],
            default => $this->dataReference($name, $definitions),
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @return array<string, string>
     */
    private function dataReference(string $class, array &$definitions): array
    {
        if ($class === TgsSectionData::class) {
            $class = $this->commonSettings::dataClass();
        }
        $key = 'dto.'.str_replace('\\', '.', $class);
        if (! isset($definitions[$key])) {
            $definitions[$key] = [];
            $definitions[$key] = $this->dto($class, $definitions);
        }

        return ['$ref' => '#/$defs/'.$key];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private function object(array $properties, array $required): array
    {
        return [
            'type' => 'object',
            'properties' => (object) $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }
}
