<?php

namespace App\Console\Commands;

use App\Services\OpenApiDocument;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('openapi:export')]
#[Description('Write openapi.yaml from the API code and resources/openapi/overrides.yaml')]
class ExportOpenApi extends Command
{
    public function handle(OpenApiDocument $document): int
    {
        File::put(OpenApiDocument::path(), $document->toYaml());

        $this->info('openapi.yaml written.');

        return self::SUCCESS;
    }
}
