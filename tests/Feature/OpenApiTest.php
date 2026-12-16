<?php

namespace Tests\Feature;

use App\Services\OpenApiDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class OpenApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_committed_file_matches_the_code(): void
    {
        $this->assertTrue(
            $this->app->make(OpenApiDocument::class)->toYaml() === File::get(OpenApiDocument::path()),
            'openapi.yaml is out of date. Run: php artisan openapi:export',
        );
    }

    public function test_every_api_route_is_documented_with_a_summary(): void
    {
        $summaries = collect($this->document()['paths'])->flatMap(fn (array $path) => collect($path)->pluck('summary', 'operationId'));

        $routes = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn (string $name): bool => str_starts_with($name, 'v1.'));

        $this->assertSame([], $routes->reject(fn (string $name): bool => filled($summaries[$name] ?? null))->values()->all());
        $this->assertSame([], array_values(array_diff(array_keys($this->overrides()['operations']), $routes->all())), 'Overrides for routes that no longer exist.');
    }

    public function test_every_reference_points_to_an_existing_component(): void
    {
        $document = $this->document();
        $missing = [];

        array_walk_recursive($document, function (mixed $value, int|string $key) use ($document, &$missing): void {
            if ($key === '$ref' && ! data_get($document, str_replace('/', '.', substr($value, 2)))) {
                $missing[] = $value;
            }
        });

        $this->assertSame([], $missing);
    }

    public function test_every_error_code_raised_by_the_code_is_listed(): void
    {
        $codes = collect(File::allFiles(app_path()))
            ->flatMap(fn ($file) => preg_match_all("/(?:new ApiException|new self|refuse|parent::__construct)\(\s*'([a-z]+(?:_[a-z]+)+)'/", $file->getContents(), $matches) ? $matches[1] : [])
            ->unique();

        $this->assertGreaterThan(30, $codes->count());

        $description = $this->document()['info']['description'];
        $this->assertSame([], $codes->reject(fn (string $code): bool => str_contains($description, "`{$code}`"))->values()->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return Yaml::parseFile(OpenApiDocument::path());
    }

    /**
     * @return array<string, mixed>
     */
    private function overrides(): array
    {
        return Yaml::parseFile(resource_path('openapi/overrides.yaml'));
    }
}
