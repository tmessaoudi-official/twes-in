#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/order-ties.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one: three orders, each tied by its id (the floor the cases run with is 3).
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/api/src/Things"
  cat > "$d/api/src/Things/Things.php" <<'PHP'
<?php
final class Things
{
    public function all($qb, $connection)
    {
        $qb->orderBy('t.createdAt', \SortDirection::Descending)->addOrderBy('t.id', \SortDirection::Descending);
        $connection->fetchAllAssociative('SELECT id FROM thing ORDER BY created_at DESC, id DESC LIMIT 5');
        return $connection->fetchAllAssociative('SELECT SUM(x) AS total FROM thing GROUP BY t.code ORDER BY SUM(x) DESC, t.code');
    }
}
PHP
  echo "$d"
}
run() { ORDER_TIES_FLOOR=3 bash "$GATE" --root "$1" 2>&1; }
echo "order-ties gate"

d=$(tree); out=$(run "$d"); check "a tree whose every order ends on a key that ties nothing passes" $? 0 "$out" "OK"

d=$(tree); printf "<?php\n\$qb->select('g')\n    ->orderBy('g.endsAt', \\\\SortDirection::Descending)\n    ->getQuery();\n" > "$d/api/src/Things/Grants.php"
out=$(run "$d"); check "a builder chain ending on a moment is refused with its file and line" $? 1 "$out" "Grants.php:3"

d=$(tree); printf "<?php\n\$qb->orderBy('t.id')\n    ->addOrderBy('t.failedAt');\n" > "$d/api/src/Things/Late.php"
out=$(run "$d"); check "a moment added last to a chain is refused, whatever came before" $? 1 "$out" "Late.php:3"

d=$(tree); printf "<?php\n\$sql = 'SELECT id FROM sandbox WHERE state = ? ORDER BY build_started_at';\n" > "$d/api/src/Things/Raw.php"
out=$(run "$d"); check "raw SQL ending on a timestamp column is refused" $? 1 "$out" "Raw.php:2"

d=$(tree); printf "<?php\n\$dql = 'SELECT u FROM User u ORDER BY m.createdAt ASC LIMIT 3';\n" > "$d/api/src/Things/Dql.php"
out=$(run "$d"); check "a DQL string ending on a moment with its direction is refused" $? 1 "$out" "Dql.php:2"

d=$(tree); printf "<?php\n\$sql = 'SELECT d FROM doc d ORDER BY d.issue_date';\n" > "$d/api/src/Things/Days.php"
out=$(run "$d"); check "a day column is a moment too: two documents share it" $? 1 "$out" "Days.php:2"

d=$(tree); printf "<?php\n\$sql = 'SELECT a, (SELECT name FROM c ORDER BY c.at LIMIT 1) FROM a ORDER BY a.id';\n" > "$d/api/src/Things/Inner.php"
out=$(run "$d"); check "an inner query's order is read on its own, inside its parentheses" $? 1 "$out" "Inner.php:2"

d=$(tree); printf "<?php\nfinal class Order\n{\n    #[ORM\\\\OrderBy(['receivedOn' => \\\\SortDirection::Ascending, 'createdAt' => \\\\SortDirection::Ascending])]\n    private \$receipts;\n}\n" > "$d/api/src/Things/Mapped.php"
out=$(run "$d"); check "a collection's mapped order ending on a moment is refused: Doctrine loads it in that order" $? 1 "$out" "Mapped.php:4"

d=$(tree); printf "<?php\nfinal class Order\n{\n    #[ORM\\\\OrderBy(['receivedOn' => \\\\SortDirection::Ascending, 'id' => \\\\SortDirection::Ascending])]\n    private \$receipts;\n}\n" > "$d/api/src/Things/Mapped.php"
out=$(run "$d"); check "a mapped order tied by its id passes" $? 0 "$out" "OK"

d=$(tree); printf "<?php\n\nreturn \$repo->findBy(['company' => \$id], ['createdAt' => 'ASC']);\n" > "$d/api/src/Things/Repo.php"
out=$(run "$d"); check "a findBy whose order array ends on a moment is refused with its file and line" $? 1 "$out" "Repo.php:3: ends on createdAt"

d=$(tree); printf "<?php\n\$one = \$repo\n    ->findOneBy(\n        ['company' => \$id, 'status' => Status::of(\$x)->value],\n        [\n            'name' => 'ASC',\n            'declaredAt' => 'DESC',\n        ],\n    );\n" > "$d/api/src/Things/Repo.php"
out=$(run "$d"); check "a findOneBy laid out over several lines is read too" $? 1 "$out" "Repo.php:3: ends on declaredAt"

d=$(tree); printf "<?php\n\$repo->findBy(['company' => \$id, 'removedAt' => null], ['createdAt' => 'ASC', 'id' => 'ASC'], \$limit);\n\$repo->findBy(['removedAt' => null]);\n" > "$d/api/src/Things/Repo.php"
out=$(run "$d"); check "a findBy tied by its id passes, and its criteria are not read as an order" $? 0 "$out" "OK — no order in api/src ends on a moment (4 orders read)"

d=$(tree); printf "<?php\n\$repo->findBy(['company' => \$id], orderBy: ['name' => 'ASC', 'paidOn' => 'DESC']);\n" > "$d/api/src/Things/Repo.php"
out=$(run "$d"); check "an order handed by its name, ending on a day, is refused" $? 1 "$out" "Repo.php:2: ends on paidOn"

d=$(tree); printf "<?php\n\$repo->findBy(['company' => \$id], self::NEWEST_FIRST);\n" > "$d/api/src/Things/Repo.php"
out=$(run "$d"); check "an order this gate cannot read is refused, not passed over" $? 1 "$out" "Repo.php:2: order not written out here"

d=$(tree); printf "<?php\nListOrder::apply(\$query, \$order, ['a' => 't.a', 'b' => ['CASE WHEN 1 THEN 2 END', 'x']], [], 't.createdAt', \\\\SortDirection::Descending)\n    ->setMaxResults(3);\n" > "$d/api/src/Things/Paged.php"
out=$(run "$d"); check "a paged list whose tie-break is a moment is refused" $? 1 "$out" "Paged.php:2: ends on t.createdAt"

d=$(tree); printf "<?php\nListOrder::apply(\$query, \$order, self::SORTED_BY, [], 't.createdAt', \\\\SortDirection::Descending)\n    ->addOrderBy('t.id', \\\\SortDirection::Descending);\n" > "$d/api/src/Things/Paged.php"
out=$(run "$d"); check "a paged list tied by its id after that moment passes" $? 0 "$out" "OK"

d=$(tree); printf "<?php\n\$dql = 'SELECT t FROM T t ORDER BY t.date DESC';\n" > "$d/api/src/Things/Dated.php"
out=$(run "$d"); check "a column named date is a moment as well" $? 1 "$out" "Dated.php:2"

# A chain, a statement or a mapping whose order is not written there says nothing of its ties: refused, as a finder's is.
order() { # what, the PHP, the refusal
  local d out; d=$(tree); printf '<?php\n%s\n' "$2" > "$d/api/src/Things/Order.php"
  out=$(run "$d"); check "$1" $? 1 "$out" "$3"
}
order "a builder order put together at run time is refused" "\$q->orderBy(\$alias.'.createdAt', 1);" "Order.php:2: order not written out here"
order "  and one in a variable" "\$q->orderBy('t.id')->addOrderBy(\$column);" "Order.php:2: order not written out here"
order "  and one ending on a variable inside its string" '$q->orderBy("t.$column");' "Order.php:2: order not written out here"
order "a builder order handed by its name is read" "\$q->orderBy(sort: 'x.createdAt');" "Order.php:2: ends on x.createdAt"
order "  and one of several keys, by its last" "\$q->orderBy('t.name, created_at DESC');" "Order.php:2: ends on created_at"
order "a criteria's order array is read by its last key" "\$r->matching(Criteria::create()->orderBy(['name' => 1, 'createdAt' => Order::Ascending]));" "Order.php:2: ends on createdAt"
order "  refused when that key is not written out" "\$r->findBy([], ['name' => 'ASC', self::NEWEST => 'DESC']);" "Order.php:2: order not written out here"
order "a statement's order put in from a variable is refused" "\$sql = \$select.' ORDER BY '.\$order.' LIMIT 5';" "Order.php:2: order not written out here"
order "  and one whose last key is" "\$sql = \\sprintf('SELECT id FROM t ORDER BY t.name, t.%s', \$column);" "Order.php:2: order not written out here"
order "a statement's order going on in the next string is read to its end" "\$sql = 'SELECT id FROM t ORDER BY name'
    .', created_at';" "Order.php:2: ends on created_at"
order "a statement written as a heredoc is read to its end, not into the code after it" "\$this->fetch(<<<'SQL'
    SELECT id FROM t WHERE state = 'x'
    ORDER BY t.claimed_at
    SQL, [\$id]);" "Order.php:4: ends on t.claimed_at"
order "a mapped order that is a constant is refused" "    #[ORM\\OrderBy(self::NEWEST_FIRST)]" "Order.php:2: order not written out here"
order "a paged list's tie-break in a variable is refused" "ListOrder::apply(\$q, \$order, self::SORTED_BY, [], \$tie);" "Order.php:2: order not written out here"

d=$(tree); printf '%s\n' '<?php' '// the list'"'"'s order, ->orderBy($x) in a comment' '$q->orderBy("$alias.id", /* newest isn'"'"'t first */ 1);' '$sql = "SELECT id FROM t ORDER BY code, snapshot->>'"'"'id'"'"'";' '$sql = \sprintf("SELECT id FROM t ORDER BY t.id%%s", $lock);' '$q->orderBy($x)->addOrderBy("t.id");' > "$d/api/src/Things/Read.php"
out=$(run "$d"); check "an order whose last key can be read passes, whatever is put in before or after it" $? 0 "$out" "OK — no order in api/src ends on a moment (7 orders read)"

d=$(tree); printf "<?php\n// order-tie: each order of source() ends in the ids\n\$sql = \$select.' ORDER BY '.\$order;\n" > "$d/api/src/Things/Order.php"
out=$(run "$d"); check "an order put in from elsewhere that says why it ties nothing passes" $? 0 "$out" "OK"

d=$(tree); printf "<?php\n// order-tie: one row a day, the query groups by it\n\$sql = 'SELECT day, SUM(x) FROM t GROUP BY day ORDER BY day';\n" > "$d/api/src/Things/Said.php"
out=$(run "$d"); check "an order that says why its moment ties nothing, on the line above, passes" $? 0 "$out" "OK"

d=$(tree); printf "<?php\n// The list is read ORDER BY created_at, then by id.\n" > "$d/api/src/Things/Comment.php"
out=$(run "$d"); check "a comment that names an order is not one" $? 0 "$out" "OK"

d=$(tree); out=$(ORDER_TIES_FLOOR=4 bash "$GATE" --root "$d" 2>&1); check "under the floor of orders read, the gate is blind and reds" $? 1 "$out" "floor"

d=$(mktemp -d); out=$(run "$d"); check "a tree with no api/src reds" $? 1 "$out" "no api/src"

echo "order-ties: $pass passed, $fail failed"
((fail == 0))
