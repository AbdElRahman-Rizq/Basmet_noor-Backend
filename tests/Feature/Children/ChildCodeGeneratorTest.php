<?php

use App\Models\Child;
use App\Support\ChildCodeGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function d24Generator(): ChildCodeGenerator
{
    return app(ChildCodeGenerator::class);
}

/**
 * @return array<string, mixed>
 */
function d24ChildAttributes(string $parentId, array $generated): array
{
    return [
        'parent_id' => $parentId,
        'child_code' => $generated['child_code'],
        'sequence_number' => $generated['sequence_number'],
        'age' => 7,
        'nationality' => 'Saudi',
        'neighborhood' => 'Riyadh',
        'initial_problem' => 'Test case',
        'knowledge_source_id' => null,
        'identity_verified' => false,
    ];
}

it('generates the approved four-letter prefix and sequence format', function () {
    $generated = d24Generator()->generate('Muhammad', 'Ali');

    expect($generated['child_code'])
        ->toMatch('/^[A-Z]{4}[0-9]+$/')
        ->toStartWith('MUAL')
        ->toBe('MUAL'.$generated['sequence_number'])
        ->and($generated['sequence_number'])->toBeGreaterThan(0);
});

it('allocates monotonically increasing sequence numbers and unique codes', function () {
    $generator = d24Generator();

    $first = $generator->generate('Sarah', 'Nour');
    $second = $generator->generate('Sarah', 'Nour');

    expect($first['child_code'])->toStartWith('SANO')
        ->and($second['child_code'])->toStartWith('SANO')
        ->and($second['sequence_number'])->toBe($first['sequence_number'] + 1)
        ->and($second['child_code'])->not->toBe($first['child_code']);
});

it('keeps fifty generated codes and sequence numbers unique', function () {
    $generator = d24Generator();

    $results = [];

    for ($i = 0; $i < 50; $i++) {
        $results[] = $generator->generate('Muhammad', 'Ali');
    }

    $codes = array_column($results, 'child_code');
    $sequences = array_column($results, 'sequence_number');

    expect($codes)->toHaveCount(50)
        ->and(array_unique($codes))->toHaveCount(50)
        ->and(array_unique($sequences))->toHaveCount(50);

    foreach ($codes as $code) {
        expect($code)->toMatch('/^[A-Z]{4}[0-9]+$/');
    }

    $sorted = $sequences;
    sort($sorted);

    expect($sequences)->toBe($sorted);
});

it('works inside a database transaction and persists a valid child row', function () {
    $parent = fixtureParent();

    $child = DB::transaction(function () use ($parent): Child {
        $generated = d24Generator()->generate('Muhammad', 'Ali');

        return Child::create(d24ChildAttributes($parent->id, $generated));
    });

    $child->refresh();

    expect($child->child_code)->toMatch('/^[A-Z]{4}[0-9]+$/')
        ->and($child->child_code)->toStartWith('MUAL')
        ->and($child->sequence_number)->toBeGreaterThan(0)
        ->and($child->child_code)->toBe('MUAL'.$child->sequence_number);
});

it('never reuses a sequence value consumed by a rolled back transaction', function () {
    $generator = d24Generator();
    $consumed = null;

    try {
        DB::transaction(function () use ($generator, &$consumed): void {
            $consumed = $generator->generate('Sarah', 'Nour');

            throw new RuntimeException('force rollback');
        });
    } catch (RuntimeException) {
        // Expected: the transaction rolls back, the sequence value does not.
    }

    $after = $generator->generate('Sarah', 'Nour');

    expect($consumed)->not->toBeNull()
        ->and($after['sequence_number'])->toBeGreaterThan($consumed['sequence_number'])
        ->and($after['child_code'])->not->toBe($consumed['child_code']);
});

it('never reuses a code after the child row is soft deleted', function () {
    $parent = fixtureParent();
    $generator = d24Generator();

    $first = $generator->generate('Muhammad', 'Ali');
    $child = Child::create(d24ChildAttributes($parent->id, $first));

    $child->delete();

    $second = $generator->generate('Muhammad', 'Ali');

    expect($second['sequence_number'])->toBeGreaterThan($first['sequence_number'])
        ->and($second['child_code'])->not->toBe($first['child_code'])
        ->and(Child::withTrashed()->findOrFail($child->id)->trashed())->toBeTrue();
});

it('keeps the child code and sequence database constraints effective', function () {
    $parent = fixtureParent();
    $generated = d24Generator()->generate('Muhammad', 'Ali');

    $child = Child::create(d24ChildAttributes($parent->id, $generated));

    expect($child->exists)->toBeTrue();

    // Duplicate child_code with a different sequence number.
    expectDbFailure(fn () => Child::create(d24ChildAttributes($parent->id, [
        'child_code' => $generated['child_code'],
        'sequence_number' => $generated['sequence_number'] + 1,
    ])));

    // Duplicate global sequence number with a different code.
    expectDbFailure(fn () => Child::create(d24ChildAttributes($parent->id, [
        'child_code' => 'ZZZZ'.($generated['sequence_number'] + 2),
        'sequence_number' => $generated['sequence_number'],
    ])));

    // Malformed code rejected by the CHECK constraint.
    expectDbFailure(fn () => Child::create(d24ChildAttributes($parent->id, [
        'child_code' => 'ABC'.$generated['sequence_number'],
        'sequence_number' => $generated['sequence_number'] + 3,
    ])));
});
