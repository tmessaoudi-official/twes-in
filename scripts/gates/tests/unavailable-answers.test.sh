#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/unavailable-answers.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A controller shaped as php-cs-fixer lays one out: a renderer that failed answered with its reason.
controller() {
  printf '<?php\nfinal class %s\n{\n    public function __invoke(): Response\n    {\n        try {\n            return $this->render();\n        } catch (PdfRenderingFailed $failure) {\n            %s\n        }\n    }\n}\n' "$1" "$2"
}
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/api/src/Things"
  controller ThingPdfController "throw new Unavailable('The PDF could not be rendered.', Unavailable::RENDERER, previous: \$failure);" > "$d/api/src/Things/ThingPdfController.php"
  echo "$d"
}
run() { UNAVAILABLE_ANSWERS_FLOOR=${FLOOR:-1} bash "$GATE" --root "$1" 2>&1; }
echo "unavailable-answers gate"

d=$(tree); out=$(run "$d"); check "a part unavailable answered with its reason passes" $? 0 "$out" "OK — 1 answer"

d=$(tree); controller OtherPdfController 'throw new ServiceUnavailableHttpException(30, "The PDF could not be rendered.", $failure);' > "$d/api/src/Things/OtherPdfController.php"
out=$(run "$d"); check "a bare 503 exception is refused with its file and line" $? 1 "$out" "OtherPdfController.php:9"

d=$(tree); controller BusyController "return new JsonResponse(['error' => 'busy'], Response::HTTP_SERVICE_UNAVAILABLE);" > "$d/api/src/Things/BusyController.php"
out=$(run "$d"); check "a response answered 503 by its constant is read" $? 1 "$out" "BusyController.php:9"

d=$(tree); controller BusyController "return new JsonResponse(['error' => 'busy'], 503);" > "$d/api/src/Things/BusyController.php"
out=$(run "$d"); check "a response answered 503 by its number is read" $? 1 "$out" "BusyController.php:9"

d=$(tree); printf '<?php\nfinal class Down extends ServiceUnavailableHttpException\n{\n}\n' > "$d/api/src/Things/Down.php"
out=$(run "$d"); check "a class extending the bare 503 is read" $? 1 "$out" "Down.php:2"

d=$(tree); controller BusyController "return new JsonResponse(['error' => 'busy'], Response::HTTP_SERVICE_UNAVAILABLE); // unavailable: the demo names its own code" > "$d/api/src/Things/BusyController.php"
out=$(run "$d"); check "a 503 whose line says why passes" $? 0 "$out" "OK"

d=$(tree); controller BusyController "// unavailable: the health check's verdict is the status itself
            return new JsonResponse([], Response::HTTP_SERVICE_UNAVAILABLE);" > "$d/api/src/Things/BusyController.php"
out=$(run "$d"); check "a reason on the line above passes" $? 0 "$out" "OK"

d=$(tree); controller BusyController "return new JsonResponse([], Response::HTTP_SERVICE_UNAVAILABLE); // unavailable:" > "$d/api/src/Things/BusyController.php"
out=$(run "$d"); check "a reason left empty is no reason" $? 1 "$out" "BusyController.php:9"

d=$(tree); controller UseOnly 'return $this->render();' > "$d/api/src/Things/UseOnly.php"
printf '<?php\nuse Symfony\\Component\\HttpKernel\\Exception\\ServiceUnavailableHttpException;\n' > "$d/api/src/Things/Imported.php"
out=$(run "$d"); check "an import alone throws nothing and is not read" $? 0 "$out" "OK — 1 answer"

d=$(tree); out=$(FLOOR=2 run "$d"); check "fewer answers than the floor reds" $? 1 "$out" "under the floor of 2"

http() { mkdir -p "$1/api/src/Things/Infrastructure/Http"; echo "$1/api/src/Things/Infrastructure/Http/$2"; }
d=$(tree); controller ReadPdfController "throw new Unavailable('The PDF could not be rendered.', Unavailable::RENDERER, previous: \$failure);" > "$(http "$d" ReadPdfController.php)"
out=$(run "$d"); check "a controller answering it where Symfony words the error is named with its line" $? 1 "$out" "ReadPdfController.php:9: answers Unavailable where Symfony words the error"

d=$(tree); controller ReadPdfController "throw new Unavailable('The PDF could not be rendered.', Unavailable::RENDERER, previous: \$failure);" | sed "s|final class|#[Route('/x', defaults: ['_api_respond' => true])]\nfinal class|" > "$(http "$d" ReadPdfController.php)"
out=$(run "$d"); check "a route API Platform answers passes" $? 0 "$out" "OK — 2 answer"

d=$(tree); controller LinkPdfController "// unavailable-link: a link the browser follows
            throw new Unavailable('The PDF could not be rendered.', Unavailable::RENDERER, previous: \$failure);" > "$(http "$d" LinkPdfController.php)"
out=$(run "$d"); check "a link that says so passes" $? 0 "$out" "OK — 2 answer"

d=$(tree); controller ExportController 'return $this->scratch->write();' | sed 's|final class|use App\\Shared\\Infrastructure\\Storage\\ScratchFiles;\nfinal class|' > "$(http "$d" ExportController.php)"
out=$(run "$d"); check "a file prepared through ScratchFiles where Symfony words the error is named" $? 1 "$out" "ExportController.php: prepares a file through ScratchFiles"

d=$(tree); rm -r "$d/api/src"
out=$(run "$d"); check "a missing api/src is refused, not skipped" $? 1 "$out" "found no"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
