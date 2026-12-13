<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Testing\CredentialCeilingConformanceService;
use Qiick\ApiKeys\Tests\Support\ErasureTestCase;

require_once __DIR__.'/../Erasure/Support/ErasureFixture.php';
require_once __DIR__.'/../Erasure/Support/ErasurePerson.php';

it('probes each product outcome and restores the fixture after success or failure', function (?string $incorrectOutcome): void {
    Schema::table('principals', function (Blueprint $table): void {
        $table->uuid('organisation_id')->nullable();
        $table->string('type')->nullable();
        $table->dateTime('deactivated_at')->nullable();
    });
    $fixture = require __DIR__.'/../Erasure/fixture.php';
    $subject = $fixture->makePerson();
    $organisationId = (string) Str::uuid();
    $otherOrganisationId = (string) Str::uuid();
    $otherCeilingId = (string) Str::uuid();
    $ownerId = $subject->publicIds[0];
    $fixture->seed($subject, $organisationId);
    DB::table('principals')->where('id', ErasureTestCase::FIXTURE_CEILING)->update(['organisation_id' => $organisationId, 'type' => 'ceiling']);
    DB::table('principals')->insert([
        ['id' => $otherCeilingId, 'organisation_id' => $otherOrganisationId, 'type' => 'ceiling'],
        ['id' => $ownerId, 'organisation_id' => $organisationId, 'type' => 'user'],
    ]);

    $credential = DB::table('api_keys')->where('public_id', $subject->publicIds[1]);
    $owner = DB::table('principals')->where('id', $ownerId);
    $ceiling = DB::table('principals')->where('id', ErasureTestCase::FIXTURE_CEILING);
    // Simulate the product's transport so each individual probe assertion can be tested.
    $requestStatus = static function (?string $boundary) use ($credential, $organisationId, $otherCeilingId, $owner, $ceiling, $incorrectOutcome): int {
        $ceilingId = (clone $credential)->value('ceiling_principal_id');
        $outcome = match (true) {
            $boundary !== $organisationId => 'request boundary',
            $ceilingId === null => 'missing binding',
            $ceilingId === $otherCeilingId => 'ceiling boundary',
            (clone $ceiling)->value('deactivated_at') !== null => 'ceiling revocation',
            (clone $owner)->value('deactivated_at') !== null => 'owner revocation',
            default => 'baseline',
        };

        return match (true) {
            $outcome === $incorrectOutcome => $outcome === 'baseline' ? 401 : 404,
            $outcome === 'baseline' => 200,
            $outcome === 'request boundary', $outcome === 'missing binding' => 401,
            default => 403,
        };
    };
    $probe = fn () => (new CredentialCeilingConformanceService)->assertConforms(
        DB::connection(),
        $subject->publicIds[1],
        $otherCeilingId,
        $requestStatus,
        fn () => $ceiling->update(['deactivated_at' => now()]),
        fn () => $owner->update(['deactivated_at' => now()]),
    );

    if ($incorrectOutcome === null) {
        $probe();
    } else {
        expect($probe)->toThrow(RuntimeException::class, match ($incorrectOutcome) {
            'baseline' => 'must first authorize',
            'request boundary' => 'different request boundary',
            'missing binding' => 'ceiling binding is missing',
            'ceiling boundary' => 'ceiling belongs to another organisation',
            'ceiling revocation' => 'revoking its ceiling grant',
            'owner revocation' => 'revoking its owner',
        });
    }

    expect($credential->value('ceiling_principal_id'))->toBe(ErasureTestCase::FIXTURE_CEILING)
        ->and($ceiling->value('deactivated_at'))->toBeNull()
        ->and($owner->value('deactivated_at'))->toBeNull()
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with([
    'conforming product' => [null],
    'no allowed baseline' => ['baseline'],
    'wrong request organisation' => ['request boundary'],
    'missing ceiling' => ['missing binding'],
    'wrong ceiling organisation' => ['ceiling boundary'],
    'revoked ceiling grant' => ['ceiling revocation'],
    'revoked owner' => ['owner revocation'],
]);

it('refuses a migration that would clear the ceiling when the principal is deleted', function (): void {
    Schema::create('unsafe_api_keys', function (Blueprint $table): void {
        $table->foreignUuid('ceiling_principal_id')->nullable()->constrained('principals')->nullOnDelete();
    });

    try {
        expect(fn () => (new CredentialCeilingConformanceService)->assertConforms(
            DB::connection(), (string) Str::uuid(), (string) Str::uuid(),
            fn (): int => 200, static function (): void {}, static function (): void {},
            table: 'unsafe_api_keys',
        ))->toThrow(RuntimeException::class, 'needs a restrictive foreign key');
    } finally {
        Schema::drop('unsafe_api_keys');
    }
});
