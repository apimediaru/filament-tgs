<?php

declare(strict_types=1);

namespace ApiMedia\Tgs\Console\Commands;

use ApiMedia\Tgs\Services\TgsDeliverySchema;
use ApiMedia\Tgs\Support\HostDescriptor;
use ApiMedia\Tgs\Support\TgsHostRegistry;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class GenerateTgsJsonSchemaCommand extends Command
{
    protected $signature = 'tgs:json-schema {host : Registered TGS host key or model class}';

    protected $description = 'Print the JSON Schema for content delivered from the active TGS registry.';

    public function handle(TgsHostRegistry $hosts, TgsDeliverySchema $schema): int
    {
        $host = $hosts->resolve((string) $this->argument('host'));
        if ($host === null) {
            $this->error('Specify a registered TGS host.');

            return self::FAILURE;
        }

        $document = $schema->forHost(HostDescriptor::forModelSlot(new $host, 'content'));
        $this->output->writeln(
            json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            OutputInterface::OUTPUT_RAW,
        );

        return self::SUCCESS;
    }
}
