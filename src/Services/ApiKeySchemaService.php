<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Services;

use Illuminate\Database\Schema\Builder;

/**
 * Compares the live deployment schema with the package's storage contract.
 *
 * @internal
 */
final class ApiKeySchemaService
{
    /** @return list<string> Schema mismatches on the product's writer connection. */
    public function problems(Builder $schema): array
    {
        /** @var array{tables: array<string, array{columns: array<string, array{string, ?bool}>, indexes: array<string, list<string>>, case_exact: list<string>}>, types: array<string, array<string, string>>, collations: array<string, list<string|null>>} $contract */
        $contract = require __DIR__.'/../../database/schema/api-keys.php';
        $table = 'api_keys';
        $expected = $contract['tables'][$table];
        $driver = $schema->getConnection()->getDriverName();
        $types = $contract['types'][$driver] ?? $contract['types']['mysql'];
        $collations = $contract['collations'][$driver] ?? [];

        // Laravel 12's builder annotation omits the collation returned by its drivers.
        /** @var array<string, array{type: string, nullable: bool, collation: ?string, default?: mixed}> $columns */
        $columns = array_column($schema->getColumns($table), null, 'name');

        if ($columns === []) {
            return ["Table [{$table}] is missing or not visible."];
        }

        if ($driver === 'mariadb' && in_array('longtext', array_column($columns, 'type'), true)) {
            $columns = $this->normaliseMariaDbJsonColumns($schema, $table, $columns);
        }

        $foreignKeys = [
            'ceiling_principal_id' => ['principals', 'restrict'],
            'created_by' => ['users', 'set null'],
            'revoked_by' => ['users', 'set null'],
        ];

        // The reference documents aliases for the public ID and permits a UUID primary key.
        if (! isset($columns['public_id']) && isset($columns['uuid'])) {
            $expected['columns']['uuid'] = $expected['columns']['public_id'];
            unset($expected['columns']['public_id']);
            $expected['indexes']['unique'] = ['uuid', 'key_prefix', 'key_hash'];
        } elseif (! isset($columns['public_id']) && $this->hasType($columns['id']['type'] ?? '', $types['uuid'])) {
            $expected['columns']['id'] = ['uuid', false];
            unset($expected['columns']['public_id']);
            $expected['indexes']['unique'] = ['key_prefix', 'key_hash'];
        }

        // Products outside Access may keep nullable owners with a custom authorizer.
        if (($columns['owner_principal_id']['nullable'] ?? false) && $schema->getColumns('principals') === []) {
            $expected['columns']['owner_principal_id'] = ['uuid', true];
            unset($foreignKeys['ceiling_principal_id']);
        } else {
            $foreignKeys['owner_principal_id'] = ['principals', 'restrict'];
        }

        return [
            ...$this->columnProblems($table, $columns, $expected['columns'], $types, $expected['case_exact'], $collations),
            ...$this->indexProblems($schema, $table, $expected['indexes']),
            ...$this->foreignKeyProblems($schema, $table, $foreignKeys),
        ];
    }

    /**
     * Laravel before 13.46 reports MariaDB JSON as longtext. Recover the JSON
     * type only when the server's JSON_VALID constraint is present.
     *
     * @param  array<string, array{type: string, nullable: bool, collation: ?string, default?: mixed}>  $columns
     * @return array<string, array{type: string, nullable: bool, collation: ?string, default?: mixed}>
     */
    private function normaliseMariaDbJsonColumns(Builder $schema, string $table, array $columns): array
    {
        $connection = $schema->getConnection();
        /** @var list<object{column_name: string}> $jsonColumns */
        $jsonColumns = $connection->selectFromWriteConnection(<<<'SQL'
            select column_metadata.column_name
            from information_schema.columns as column_metadata
            where column_metadata.table_schema = schema()
                and column_metadata.table_name = ? and column_metadata.data_type = 'longtext'
                and exists (
                    select 1 from information_schema.check_constraints as constraint_metadata
                    where constraint_metadata.constraint_schema = column_metadata.table_schema
                        and constraint_metadata.table_name = column_metadata.table_name
                        and constraint_metadata.check_clause = concat('json_valid(`', replace(column_metadata.column_name, '`', '``'), '`)')
                )
            SQL, [$connection->getTablePrefix().$table]);

        foreach ($jsonColumns as $column) {
            if (($columns[$column->column_name]['type'] ?? null) === 'longtext') {
                $columns[$column->column_name]['type'] = 'json';
            }
        }

        return $columns;
    }

    /**
     * @param  array<string, array{type: string, nullable: bool, collation: ?string, default?: mixed}>  $columns
     * @param  array<string, array{string, ?bool}>  $expectedColumns
     * @param  array<string, string>  $types
     * @param  list<string>  $caseExactColumns
     * @param  list<string|null>  $collations
     * @return list<string>
     */
    private function columnProblems(string $table, array $columns, array $expectedColumns, array $types, array $caseExactColumns, array $collations): array
    {
        $problems = [];

        foreach ($expectedColumns as $column => [$type, $isNullable]) {
            $name = "{$table}.{$column}";
            $actual = $columns[$column] ?? null;

            if ($actual === null) {
                $problems[] = "Column [{$name}] is missing.";

                continue;
            }

            if (! $this->hasType($actual['type'], $types[$type])) {
                $problems[] = "Column [{$name}] must use {$type}; found {$actual['type']}.";
            }

            if ($isNullable !== null && $actual['nullable'] !== $isNullable) {
                $nullability = $isNullable ? 'allow NULL' : 'be NOT NULL';
                $problems[] = "Column [{$name}] must {$nullability}.";
            }

            // Writers must persist the format returned by the codec with each digest.
            if (isset($actual['default']) && in_array($column, ['token_version', 'hash_algorithm'], true)) {
                $problems[] = "Column [{$name}] must have no database default.";
            }

            if (in_array($column, $caseExactColumns, true) && ! in_array($actual['collation'], $collations, true)) {
                $problems[] = "Column [{$name}] must use a case-exact collation.";
            }
        }

        return $problems;
    }

    private function hasType(string $actual, string $pattern): bool
    {
        return preg_match('~\A(?:'.$pattern.')\z~', $actual) === 1;
    }

    /**
     * @param  array<string, list<string>>  $expectedIndexes
     * @return list<string>
     */
    private function indexProblems(Builder $schema, string $table, array $expectedIndexes): array
    {
        $actualIndexes = [];

        foreach ($schema->getIndexes($table) as $index) {
            $kind = $index['primary'] ? 'primary' : ($index['unique'] ? 'unique' : 'index');
            $actualIndexes[$kind][] = implode(', ', $index['columns']);
        }

        $problems = [];

        foreach ($expectedIndexes as $kind => $indexColumns) {
            foreach (array_diff($indexColumns, $actualIndexes[$kind] ?? []) as $missingColumns) {
                $problems[] = "Missing {$kind} on [{$table} ({$missingColumns})].";
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, array{string, string}>  $expectedForeignKeys
     * @return list<string>
     */
    private function foreignKeyProblems(Builder $schema, string $table, array $expectedForeignKeys): array
    {
        $actualForeignKeys = [];

        // Laravel 12's builder leaves the driver-normalized foreign key rows untyped.
        /** @var list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: ?string}> $foreignKeys */
        $foreignKeys = $schema->getForeignKeys($table);

        foreach ($foreignKeys as $foreignKey) {
            $actualForeignKeys[] = [$foreignKey['columns'], $foreignKey['foreign_table'], $foreignKey['foreign_columns'], $foreignKey['on_delete']];
        }

        $problems = [];

        foreach ($expectedForeignKeys as $column => [$reference, $deleteAction]) {
            $prefixedReference = $schema->getConnection()->getTablePrefix().$reference;

            if (! in_array([[$column], $prefixedReference, ['id'], $deleteAction], $actualForeignKeys, true)) {
                $problems[] = "Foreign key [{$table}.{$column}] must reference [{$reference}.id] with ON DELETE {$deleteAction}.";
            }
        }

        return $problems;
    }
}
