<?php

use Modules\Financial\Tax\CompoundOrdering;

it('puts simple rates first and compound rates last, each in creation order', function () {
    $ids = CompoundOrdering::order([
        ['id' => 'c1', 'is_compound' => true, 'created' => 1],
        ['id' => 's2', 'is_compound' => false, 'created' => 3],
        ['id' => 's1', 'is_compound' => false, 'created' => 2],
        ['id' => 'c2', 'is_compound' => true, 'created' => 4],
    ]);

    expect($ids)->toBe(['s1', 's2', 'c1', 'c2']);
});

it('is stable for equal timestamps (falls back to id)', function () {
    $a = CompoundOrdering::order([['id' => 'b', 'is_compound' => false, 'created' => 1], ['id' => 'a', 'is_compound' => false, 'created' => 1]]);

    expect($a)->toBe(['a', 'b']);
});

it('returns an empty list for no rates', function () {
    expect(CompoundOrdering::order([]))->toBe([]);
});
