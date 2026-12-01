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

## Results (run on the PC, 2026-12-01, master c00faa1e5)

**Verdict: only the micro numbers move. Recommendation: not now; the extension waits for its 1.0, as the rule above
says. Adopting it stays the developer's call.**

### The licence, read

- `symfony/php-ext-deepclone` at tag `v0.8.13` (the newest tag on 2026-12-01): its `LICENSE` is the MIT text,
  « Copyright (c) Fabien Potencier »; GitHub's licence API and Packagist (`symfony/deepclone` v0.8.13) say MIT too.
- The tree at that tag is one C file (`deepclone.c`, `php_deepclone.h`, `deepclone_arginfo.h`, `deepclone.stub.php`,
  `config.m4`, `config.w32`): nothing vendored, no second licence. `composer.json` declares ZTS and NTS support.
- PIE 1.6.1 (2026-11-26): BSD-3-Clause per GitHub's licence API (its LICENSE file not read), on the permitted list;
  its two build attestations verified (`gh attestation verify pie.phar --repo php/pie`: `php/pie`'s
  `build-assets.yml` at `refs/tags/1.6.1`). `pie.phar`'s sha256:
  `e99400532e25cd3b65cb7b6688df93c9296a689f01bb0a4471869a3cbbac83ba`
- The built `deepclone.so`, 20 s to compile over the tools image; its sha256:
  `189d77d69b96d5971b3e9fe9588c957b062abc550caf99a58122b119f3c15958`

### Who calls it in production: nobody per request, by reading (no runtime count taken)

Read in the api image this PC runs (`twes-in-api`, the build `make up-images` makes, whose vendor is a superset of the
prod stage's: it holds only `var/cache/dev`), by name (`deepclone_*`, `DeepCloner`) and through var-exporter's own
classes (`VarExporter::export`, `Hydrator::`, `Instantiator::`, the lazy-object traits and interface):

- `doctrine/orm`'s `UnitOfWork` calls `deepclone_hydrate` (else var-exporter's `Hydrator`) only for a legacy proxy;
  the api runs `enable_native_lazy_objects: true`, so that branch never runs.
- http-foundation's `AttributeBag` deep-clones only when it isolates its values (`session.isolate_attributes`, false
  here, an open question in W6) or in debug, where it keeps a payload to report changes saved without `set()`. A
  shop runs `APP_ENV=prod` without debug: none. This PC's `make up` and `make up-images` stacks run `APP_ENV=dev`, so
  debugging here does call it.
- var-exporter's `DeepCloner` and `ArrayAdapter`: in dev the `property_access` and Doctrine metadata, query and result
  pools are `ArrayAdapter`s; in prod Doctrine's pools are `cache.app` and `cache.system` (`doctrine.yaml`,
  `when@prod`) and `property_access` takes `cache.system` outside debug (Symfony's default, not read in a prod container).
  Doctrine's prod metadata pool was not read.
- `PhpFilesAdapter` exports a value through `VarExporter::export` when it writes a `cache.system` key: a key the
  image build did not warm, once per key per release.
- The lazy-object checks (`ContextListener`, `Container`, `ServicesResetter`, Doctrine's `Registry` and the bridge's
  `ManagerRegistry`) are `instanceof LazyObjectInterface` tests and resets that unset a property
  (`LazyDecoratorTrait::resetLazyObject`), reaching no deepclone function; Doctrine's `ProxyFactory` writes legacy
  proxies, which native lazy objects replace; the Redis and Relay proxies are not configured here.
- The DI compiler passes and dumpers, the cache warmers, `PhpArrayAdapter` and intl's generators run while the cache
  is built, which the prod stage does at image build (« The cache is warmed here, not at start »), not when a shop's
  api starts.

So the request A/B this spike first planned (`ab` or `hey` against an api with and without) would time an effect the
code shows is absent; it was replaced by the one place the extension can show in production, the prod cache warm-up.

### The numbers

One image, `FROM twes-in-api` with only `deepclone.so` copied in (no ini): `php -m` lists no deepclone,
`-d extension=deepclone` loads 0.8.13. Runs alternated polyfill / extension, in one container each time.

Micro bench (`bench.php`, below; opcache on and JIT off as the server runs; 100,000 calls a line, 5 rounds; load 4 to 6
on 8 cores), median µs a call (min to max):

| Caller | Polyfill | Extension | Faster |
|---|---|---|---|
| `AttributeBag` isolated, an array set and read | 1.390 (1.316–3.033) | 0.659 (0.509–0.924) | ×2.1 |
| `AttributeBag` isolated, an object set and read | 13.353 (10.950–21.061) | 4.696 (3.651–5.063) | ×2.8 |
| `AttributeBag` as today (not isolated): the control | 0.321 (0.296–0.636) | 0.326 (0.248–0.425) | ×1.0 |
| `DeepCloner::deepClone`, a 50-object graph | 103.533 (87.042–162.436) | 18.963 (13.595–28.201) | ×5.5 |
| `deepclone_hydrate`, one object | 0.547 (0.457–0.623) | 0.192 (0.119–0.315) | ×2.8 |

The control calls no deepclone function and reads ×1.0: the gaps above it are the extension's, not the machine's.

Prod cache warm-up (`bin/console cache:warmup --env=prod --no-debug` from an emptied `var/cache/prod`, on the image
above, not the prod stage's; throwaway secrets, 6 rounds, load 0.8 to 1.9), milliseconds:

| Round | 1 | 2 | 3 | 4 | 5 | 6 | Median |
|---|---|---|---|---|---|---|---|
| Polyfill | 5256 | 4408 | 4839 | 5953 | 6242 | 6088 | about 5600 |
| Extension | 4617 | 4642 | 4502 | 6727 | 5396 | 6102 | about 5020 |

The rounds move by up to 1.8 s (polyfill) and 2.2 s (extension) between themselves and the extension's round is
faster in 3 of 6: within the noise,
and an image build's warm-up, not a shop's start or a request.

The doc's first `bench.php` timed `new AttributeBag()`, whose default `isolate: false` calls no deepclone function;
the script run, kept beside the spike's notes, adds the isolated bag and keeps the default one as the control:

```php
<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
require '/app/vendor/autoload.php';

use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\VarExporter\DeepCloner;

$runs = (int) ($argv[1] ?? 100000);
$time = static function (string $name, callable $work) use ($runs): void {
    for ($i = 0; $i < 1000; ++$i) {
        $work();
    }
    $start = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $work();
    }
    printf("%s\t%.3f\n", $name, (hrtime(true) - $start) / $runs / 1000);
};
$session = ['user' => '01a23080-18ff-724f-b7f4-48a449dc9166', 'company' => '01a23080-18ff-724f-b7f4-48a449dc9167'];
$objects = ['challenge' => (object) ['id' => '01a23080', 'at' => new DateTimeImmutable('2026-12-01 12:00:00'), 'tags' => ['a', 'b']]];
$graph = new ArrayObject(['lines' => array_map(static fn (int $n): object => (object) ['n' => $n, 'tags' => ['a', 'b']], range(1, 50))]);

echo 'extension', "\t", extension_loaded('deepclone') ? 'loaded' : 'polyfill', "\n";
$time('bag isolated, array set+get', static function () use ($session): void {
    $bag = new AttributeBag('_sf2_attributes', true);
    $bag->set('lock', $session);
    $bag->get('lock');
});
$time('bag isolated, object set+get', static function () use ($objects): void {
    $bag = new AttributeBag('_sf2_attributes', true);
    $bag->set('passkey', $objects);
    $bag->get('passkey');
});
$time('bag not isolated (today), set+get', static function () use ($session): void {
    $bag = new AttributeBag();
    $bag->set('lock', $session);
    $bag->get('lock');
});
$time('DeepCloner, 50-object graph', static fn () => DeepCloner::deepClone($graph));
$time('deepclone_hydrate, one object', static fn () => deepclone_hydrate(stdClass::class, ['a' => 1, 'b' => 'x']));
```

Built and run as: the build above, but a docker-driver builder (`docker buildx build --builder default --load`: a
`docker-container` builder cannot see the local `twes-in-tools` and `twes-in-api` images) and a second stage
`FROM twes-in-api` copying `/deepclone.so` into `/usr/local/lib/php/extensions/no-debug-zts-20261112/`; the bench
mounted read-only from outside the tree, nothing of the working tree mounted.

### When it would matter, and what adopting needs

- It would matter if `session.isolate_attributes` (W6) is switched on: every session read holding an array or object
  then deep-clones, about 1 to 9 µs a read saved; still microseconds against a request's milliseconds.
- Adopting needs: a PIE step in the base stage with PIE removed before the prod stage ships; a way for the extension
  to reach `THIRD-PARTY-NOTICES.md`, which is NOT SETTLED: a PIE-built extension is in no lock file, and neither route
  LICENSING.md § 2 has fits it (`licence-overrides.json` declares a locked package's second text; `COMPONENTS.json`
  audits a wasm shipped from an npm package), so it is a licensing decision for the developer first; the RC lane
  building it against PHP's next release candidate; then `replace` for the polyfill, which waits for 1.0.
