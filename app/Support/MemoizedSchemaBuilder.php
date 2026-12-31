<?php

namespace App\Support;

use Illuminate\Database\Schema\Builder;

/**
 * Remembers table/column lookups for one read-only request.
 *
 * On MySQL/MariaDB every Schema::hasTable()/hasColumn() is an information_schema query.
 * List pages that call them per row repeat the same lookup thousands of times.
 *
 * @mixin Builder
 */
class MemoizedSchemaBuilder
{
    /** @var array<string, bool> */
    private array $tables = [];

    /** @var array<string, list<string>> */
    private array $columns = [];

    public function __construct(private Builder $builder) {}

    public function hasTable(string $table): bool
    {
        return $this->tables[$table] ??= $this->builder->hasTable($table);
    }

    public function hasColumn(string $table, string $column): bool
    {
        return $this->hasColumns($table, [$column]);
    }

    /**
     * @param  list<string>  $columns
     */
    public function hasColumns(string $table, array $columns): bool
    {
        $existing = array_map(strtolower(...), $this->getColumnListing($table));

        return array_diff(array_map(strtolower(...), $columns), $existing) === [];
    }

    /**
     * @return list<string>
     */
    public function getColumnListing(string $table): array
    {
        return $this->columns[$table] ??= $this->builder->getColumnListing($table);
    }

    /**
     * Anything else may change the schema, so forget what we know.
     *
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        $this->tables = [];
        $this->columns = [];

        return $this->builder->{$method}(...$arguments);
    }
}
