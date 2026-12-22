<?php

use App\Services\DataModelDocumentation\DataModelDocumentationService;
use App\Services\DataModelDocumentation\MigrationParserService;

beforeEach(function (): void {
    $this->withoutVite();

    config([
        'data-model-docs.enabled' => true,
        'data-model-docs.cache.enabled' => false,
    ]);
});

test('data model portal returns 200', function (): void {
    $this->get('/docs-data-model')->assertOk();
});

test('every parsed table is grouped under a named domain', function (): void {
    $parsed = app(MigrationParserService::class)->parse(config('data-model-docs.migrations_path'));
    $documentation = app(DataModelDocumentationService::class)->build();

    $domains = collect($documentation['domains']);
    $documented = $domains->flatMap(fn (array $domain): array => $domain['tables'])->pluck('name');

    $ungrouped = collect(array_keys($parsed))
        ->reject(fn (string $table): bool => $documented->contains($table))
        ->values();

    expect($domains)->not->toBeEmpty()
        // "Other" is a fallback bucket: every table must land in a real domain.
        ->and($domains->pluck('name'))->not->toContain('Other')
        // Each table documented exactly once, so nothing is duplicated or lost.
        ->and($ungrouped->all())->toBe([])
        ->and($documented->count())->toBe(count($parsed))
        ->and($documented->unique()->count())->toBe(count($parsed));
});

test('every table documents its columns, indexes and foreign keys', function (): void {
    $documentation = app(DataModelDocumentationService::class)->build();

    $tables = collect($documentation['domains'])
        ->flatMap(fn (array $domain): array => $domain['tables']);

    expect($tables->count())->toBeGreaterThan(0);

    foreach ($tables as $table) {
        expect($table['name'])->not->toBe('')
            ->and($table['column_count'])->toBeGreaterThan(0)
            ->and(count($table['columns']))->toBe($table['column_count']);

        foreach ($table['columns'] as $column) {
            expect($column['name'])->not->toBe('')
                ->and($column['type'])->not->toBe('')
                // Every column gets at least the convention-based description.
                ->and($column['description'])->not->toBe('');
        }

        expect($table)->toHaveKeys(['indexes', 'foreign_keys']);
    }
});
