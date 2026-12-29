<?php

use Forest\Kernel\Support\PayloadHash;

it('hashes canonical JSON with sorted object keys and ordered lists', function () {
    expect(PayloadHash::of(['b' => 1, 'a' => ['y' => 1, 'x' => 2]]))
        ->toBe(PayloadHash::of(['a' => ['x' => 2, 'y' => 1], 'b' => 1]))
        ->toBe('9aeae8093e00e28a40bb704bcc774cd40dd63806942264c4f0fb90ee3235eb90')
        ->and(PayloadHash::of(['l' => [1, 2]]))->not->toBe(PayloadHash::of(['l' => [2, 1]]));
});
