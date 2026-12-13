<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\Console\Commands\CheckApiKeysCommand;
use Qiick\ApiKeys\Services\ApiKeySchemaService;
use Qiick\ApiKeys\Tests\Support\ReferenceApiKeysSchema;

mutates(CheckApiKeysCommand::class);
mutates(ApiKeySchemaService::class);

it('rejects the live beta.4 product table and accepts the current reference schema', function (): void {
    $schema = Schema::connection(null);
    Schema::drop('api_keys');
    Schema::create('api_keys', require __DIR__.'/../Fixtures/beta-api-keys.php');

    $check = $this->artisan('api-keys:check')
        ->expectsOutputToContain('Column [api_keys.organisation_id] is missing')
        ->expectsOutputToContain('Column [api_keys.ceiling_principal_id] is missing')
        ->expectsOutputToContain('Column [api_keys.revocation_reason] is missing')
        ->expectsOutputToContain('UPGRADING.md (Upgrading from a beta)');

    $driver = $schema->getConnection()->getDriverName();

    if ($driver !== 'sqlite') {
        $check->expectsOutputToContain('Column [api_keys.key_hash] must use varchar(255)')
            ->expectsOutputToContain('Column [api_keys.hash_algorithm] must use varchar(64+)');
    }

    if (isset(ReferenceApiKeysSchema::BINARY_COLLATIONS_BY_DRIVER[$driver])) {
        $check->expectsOutputToContain('Column [api_keys.key_prefix] must use a case-exact collation');
        $check->expectsOutputToContain('Column [api_keys.created_at] must use datetime');
    }

    $check->assertFailed()->run();

    $schema->drop('api_keys');
    $migration = require __DIR__.'/../../database/stubs/create_api_keys_table.php.stub';
    $migration->up();
    $schema->table('api_keys', static function (Blueprint $table): void {
        $table->string('hash_algorithm', 96)->change();
    });

    $this->artisan('api-keys:check')->assertSuccessful();
})->group('schema-validation');

it('rejects database defaults that let writers omit the issued credential metadata', function (): void {
    Schema::table('api_keys', static function (Blueprint $table): void {
        $table->unsignedSmallInteger('token_version')->default(1)->change();
        $table->string('hash_algorithm', 64)->default('sha256')->change();
    });

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('Column [api_keys.token_version] must have no database default')
        ->expectsOutputToContain('Column [api_keys.hash_algorithm] must have no database default')
        ->assertFailed();
})->group('schema-validation');

it('rejects a MariaDB JSON column replaced with unchecked longtext', function (): void {
    $schema = Schema::connection(null);
    $schema->table('api_keys', static function (Blueprint $table): void {
        $table->dropColumn('scopes');
    });
    $schema->table('api_keys', static function (Blueprint $table): void {
        $table->longText('scopes')->collation('utf8mb4_bin');
    });

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('Column [api_keys.scopes] must use json; found longtext.')
        ->assertFailed();
})->skip(fn (): bool => getenv('API_KEYS_ERASURE_DB_ENGINE') !== 'mariadb', 'MariaDB stores JSON as longtext.');

it('checks JSON storage using the selected connection metadata', function (string $driver, string $scopesType, ?array $checkedColumns, array $expectedProblems): void {
    $connection = Mockery::mock(Connection::class);
    $connection->allows('getDriverName')->andReturn($driver);
    $connection->allows('getTablePrefix')->andReturn('product_');

    if ($checkedColumns === null) {
        $connection->shouldNotReceive('selectFromWriteConnection');
    } else {
        $connection->expects('selectFromWriteConnection')
            ->with(Mockery::type('string'), ['product_api_keys'])
            ->andReturn($checkedColumns);
    }

    $schema = Mockery::mock(Builder::class);
    $schema->allows('getConnection')->andReturn($connection);
    $schema->allows('getColumns')->with('api_keys')->andReturn([
        ['name' => 'scopes', 'type' => $scopesType, 'nullable' => false, 'collation' => 'utf8mb4_bin'],
    ]);
    $schema->allows('getIndexes')->with('api_keys')->andReturn([]);
    $schema->allows('getForeignKeys')->with('api_keys')->andReturn([]);

    $problems = (new ApiKeySchemaService)->problems($schema);

    expect(array_values(array_filter($problems, fn (string $problem): bool => str_contains($problem, '[api_keys.scopes]'))))
        ->toBe($expectedProblems);
})->with([
    'legacy MariaDB JSON' => ['mariadb', 'longtext', [(object) ['column_name' => 'scopes'], (object) ['column_name' => 'added_after_first_inspection']], []],
    'legacy MariaDB plain longtext' => ['mariadb', 'longtext', [], ['Column [api_keys.scopes] must use json; found longtext.']],
    'current MariaDB JSON' => ['mariadb', 'json', null, []],
    'non-MariaDB longtext' => ['sqlite', 'longtext', null, ['Column [api_keys.scopes] must use json; found longtext.']],
]);

it('inspects the selected database and reports when its table is missing', function (): void {
    config(['database.connections.check-alternate' => ['driver' => 'sqlite', 'database' => ':memory:']]);

    $this->artisan('api-keys:check', ['--database' => 'check-alternate'])
        ->expectsOutputToContain('Table [api_keys] is missing')
        ->assertFailed();
});

it('reports when the selected write connection is unavailable', function (): void {
    $this->artisan('api-keys:check', ['--database' => 'unknown-database'])
        ->expectsOutput('Unable to inspect table [api_keys] on the selected write connection.')
        ->assertFailed();
});

it('names incorrect types, nullability, unique keys and foreign keys', function (): void {
    $schema = Schema::connection(null);
    $schema->drop('api_keys');
    $schema->create('api_keys', static function (Blueprint $table): void {
        $table->id();
        $table->text('key_hash')->nullable();
        $table->uuid('public_id')->index();
    });

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('Column [api_keys.key_hash] must use varchar(255)')
        ->expectsOutputToContain('Column [api_keys.key_hash] must be NOT NULL')
        ->expectsOutputToContain('Missing unique on [api_keys (public_id)]')
        ->expectsOutputToContain('Foreign key [api_keys.ceiling_principal_id] must reference [principals.id] with ON DELETE restrict')
        ->expectsOutputToContain('Foreign key [api_keys.created_by] must reference [users.id] with ON DELETE set null')
        ->expectsOutputToContain('Foreign key [api_keys.revoked_by] must reference [users.id] with ON DELETE set null')
        ->assertFailed();
});

it('accepts the documented public ID layouts with prefixed tables', function (string $publicId): void {
    config(['database.connections.check-alternate' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'product_']]);
    $schema = Schema::connection('check-alternate');
    $schema->create('users', static function (Blueprint $table): void {
        $table->id();
    });
    $schema->create('principals', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
    });
    $schema->create('api_keys', static function (Blueprint $table) use ($publicId): void {
        ReferenceApiKeysSchema::define($table, 'sqlite');
        $table->foreign('owner_principal_id')->references('id')->on('principals')->restrictOnDelete();
        $table->removeColumn('public_id');

        if ($publicId === 'id') {
            $table->removeColumn('id');
            $table->uuid('id')->primary();
        } else {
            $table->uuid('uuid')->unique();
        }
    });

    $this->artisan('api-keys:check', ['--database' => 'check-alternate'])->assertSuccessful();
})->with(['uuid', 'id']);

it('still requires unique bearer hashes and a unique public id on a renamed layout', function (): void {
    $schema = Schema::connection(null);
    $schema->drop('api_keys');
    $schema->create('api_keys', static function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid');
        $table->string('key_prefix', 32);
        $table->string('key_hash', 255);
    });

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('Missing unique on [api_keys (uuid)]')
        ->expectsOutputToContain('Missing unique on [api_keys (key_prefix)]')
        ->expectsOutputToContain('Missing unique on [api_keys (key_hash)]')
        ->assertFailed();
});

it('validates case-exact columns even on SQLite', function (): void {
    config(['database.connections.check-alternate' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Schema::connection('check-alternate')->create('api_keys', static function (Blueprint $table): void {
        $table->string('key_prefix')->collation('nocase');
    });

    $this->artisan('api-keys:check', ['--database' => 'check-alternate'])
        ->expectsOutputToContain('Column [api_keys.key_prefix] must use a case-exact collation')
        ->assertFailed();
});

it('allows nullable owners without Access and checks their UUID type', function (): void {
    config(['database.connections.check-alternate' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $schema = Schema::connection('check-alternate');
    $schema->create('api_keys', static function (Blueprint $table): void {
        $table->integer('owner_principal_id')->nullable();
    });

    $this->artisan('api-keys:check', ['--database' => 'check-alternate'])
        ->expectsOutputToContain('Column [api_keys.owner_principal_id] must use uuid')
        ->doesntExpectOutputToContain('Column [api_keys.owner_principal_id] must be NOT NULL')
        ->doesntExpectOutputToContain('Foreign key [api_keys.owner_principal_id]')
        ->doesntExpectOutputToContain('Foreign key [api_keys.ceiling_principal_id]')
        ->assertFailed();

    $schema->create('principals', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
    });

    $this->artisan('api-keys:check', ['--database' => 'check-alternate'])
        ->expectsOutputToContain('Column [api_keys.owner_principal_id] must be NOT NULL')
        ->expectsOutputToContain('Foreign key [api_keys.owner_principal_id]')
        ->assertFailed();
});
