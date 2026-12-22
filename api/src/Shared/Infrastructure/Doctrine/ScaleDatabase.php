<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

/**
 * The databases the scale generator may write to: one named for it (`_scale`), or a test one: the main tree's
 * `_test`, a parallel writer's `_test_w<n>`, a night builder's `_test_nb<n>` or a release builder's `_test_s<n>`, the
 * snapshot gate's `_test_gate` or the RC lane's `_test_rc` (scripts/rc-lane/rc-lane.sh), each followed by a paratest
 * worker's number (`_test4`, `_test_w2_4`, `_test_nb2_4`, `_test_s15_4`, `_test_gate_4`, `_test_rc_4`,
 * tests/parallel.php). Any other token is refused, so that a name
 * such as `twes_test_prod` is never taken for a test one. The application role's grants read it on every start, the
 * generator before it writes.
 */
final class ScaleDatabase
{
    public static function is(string $name): bool
    {
        return 1 === preg_match('/_(scale|test(\d+|(_w\d+|_nb\d+|_s\d+|_gate|_rc)(_\d+)?)?)$/D', $name);
    }
}
