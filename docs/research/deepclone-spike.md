# The deepclone extension against its polyfill: a spike to run on the PC

Decided 2026-12-01 08:50 (stable-release plan, Decisions Log): measure before changing an image, a pin or composer's
`replace`. A cloud session cannot fetch the extension (only GitHub serves it, outside the session's repositories), so
the measurement runs on the developer's PC. Plan row S5.86.

## What is known

- `symfony/polyfill-deepclone` v1.43.2 runs today, required by `symfony/http-foundation` and `symfony/var-exporter`
  (`api/composer.lock`). Its bootstrap returns at once when the extension is loaded (`extension_loaded('deepclone')`),
  so installing the extension without `replace` leaves the polyfill as an idle fallback.
- The extension is `symfony/deepclone` on Packagist, built from `symfony/php-ext-deepclone`: v0.8.13 of 2026-11-22,
  MIT per Packagist (its LICENSE file not read yet, which CLAUDE.md's licensing invariant 3 asks before it ships),
  thread-safe builds declared (FrankenPHP runs PHP's thread-safe build), installed with PIE; four releases between
  15 and 22 November. `install-php-extensions` does not list it.
- Symfony 8.1 deprecates var-exporter's `Hydrator` and `Instantiator` for the extension's `deepclone_hydrate()`.
- Who calls it, per request: http-foundation's `AttributeBag` deep-clones a session value holding arrays or objects.
  The API keeps arrays of strings there (`SessionCustomerScreenLock`, `PasskeyChallenges`), which the polyfill answers
  on its short path (`['value' => …]`). var-exporter's `DeepCloner` (an `ArrayAdapter` keeping values cloned) and its
  hydration (cache warm-up, metadata caches) run once per worker in FrankenPHP's worker mode, rarely per request.
- The build: the base stage of `infra/api/Dockerfile` keeps PHP's C toolchain and the prod stage removes it, so the
  extension is one more step in base (PIE, pinned) that every stage inherits; `make rc-lane`'s image builds it against
  PHP's next release candidate, where a 0.x extension may not compile.

## The spike (about an hour on the PC, nothing in the tree changes)

```bash
mkdir -p /tmp/deepclone-spike && cd /tmp/deepclone-spike
cat > Dockerfile <<'EOF'
FROM twes-in-tools
USER root
ARG PIE_VERSION
RUN curl -fsSL -o /usr/local/bin/pie "https://github.com/php/pie/releases/download/${PIE_VERSION}/pie.phar" \
 && chmod +x /usr/local/bin/pie && pie install symfony/deepclone:0.8.13 \
 && grep -l deepclone "$PHP_INI_DIR"/conf.d/*.ini | xargs -r -I{} mv {} /tmp/
EOF
docker build --build-arg PIE_VERSION=<the newest release on github.com/php/pie> -t twes-in-deepclone-spike .
docker run --rm twes-in-deepclone-spike php -m | grep -c deepclone   # 0: the image starts without it
```

PIE writes an ini loading the extension; the build moves it aside so the same image runs with and without it
(`-d extension=deepclone`), which the last line checks.

`bench.php`, run from `/stack/projects/twes-in/api` mounted at the same path:

```php
<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
require __DIR__.'/vendor/autoload.php';

use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\VarExporter\DeepCloner;

$runs = (int) ($argv[1] ?? 200000);
$time = static function (string $name, callable $work) use ($runs): void {
    $work();
    $start = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $work();
    }
    printf("%-34s %8.3f µs\n", $name, (hrtime(true) - $start) / $runs / 1000);
};
$session = ['user' => '01a23080-18ff-724f-b7f4-48a449dc9166', 'company' => '01a23080-18ff-724f-b7f4-48a449dc9167'];
$graph = new ArrayObject(['lines' => array_map(static fn (int $n): object => (object) ['n' => $n, 'tags' => ['a', 'b']], range(1, 50))]);

echo 'extension: ', extension_loaded('deepclone') ? 'loaded' : 'polyfill', "\n";
$time('session array, set + get', static function () use ($session): void {
    $bag = new AttributeBag();
    $bag->set('lock', $session);
    $bag->get('lock');
});
$time('DeepCloner, 50-object graph', static fn () => DeepCloner::deepClone($graph));
$time('deepclone_hydrate, one object', static fn () => deepclone_hydrate(stdClass::class, ['a' => 1, 'b' => 'x']));
```

```bash
for ext in '' '-d extension=deepclone'; do
  docker run --rm -v /stack/projects/twes-in:/stack/projects/twes-in -v /tmp/deepclone-spike:/tmp/deepclone-spike \
    -w /stack/projects/twes-in/api twes-in-deepclone-spike php $ext /tmp/deepclone-spike/bench.php < /dev/null
done
```

`bench.php` is the script above, saved in `/tmp/deepclone-spike/`. Then one request end to end: `make up-images` with the extension in a local base image, and `ab` or `hey` against
`/api/health` and an authenticated list read, each with and without it.

## Reading it

Worth taking now only if a request moves by more than the noise (a few percent) or a cache warm-up by seconds. If
only the micro numbers move, the extension waits for its 1.0; `replace` waits for that and for the RC lane building
it. Whichever way, the LICENSE file is read before it ships.
