# Adding an HTTP endpoint

The working loop for adding (or changing) an HTTP route in phlix-server. It reflects the
post-S24/S204 topology: `HttpHandler` is the sole HTTP dispatcher (`public/index.php` was
deleted by S171), two registrars share one path space, and the OpenAPI spec is a hard
currency tripwire — an endpoint that exists but is not documented fails the suite by
design.

The loop: **pick your registrar → write the handler → attach middleware → document it in
`openapi.yaml` → run the test gates.**

## How a request is actually dispatched

`src/Server/Workerman/HttpHandler.php` serves every request in a fixed order, and
`src/Hub/RelayRequestDispatcher.php` mirrors that order exactly for hub-relayed traffic
(with the device rails hard-denied pre-dispatch). One registration therefore serves both
paths:

1. Static-asset / SPA fast paths.
2. The **Application** router runs first.
3. If Application answers **404 *or* 405** and the path starts with `/api/`, the request
   falls through to the container-built **WebPortalRouter** (the 405 leg is M-SERVER-52:
   a wrong-method request for a portal-owned path still reaches the portal route that
   serves it).
4. When Application answered **405** and the portal misses too (404/405), Application's
   405 wins — its `Allow` header is the more informative answer. Otherwise the portal's
   answer ships (an Application 404 plus a portal miss yields the portal's 404).

Application wins on any method+path registered in both routers. The handful of overlap
tuples that exist today are a reconciled legacy, not a pattern — do not add a shadow
registration of your own.

## 1. Pick your registrar

| Registrar | Owns | Where to register |
|---|---|---|
| `src/Server/Core/Application.php` | the daemon surface: `/health`, `/system/info`, `/.well-known/*`, the streaming rails (`/hls/`, `/dash/`, `/stream/`, `/opds/`), device rails (CDS, DLNA renderer, Chromecast, Roku, AirPlay), daemon-admin rails (webhook admin, ARR, Trakt/Last.fm, services, backup, hub admin, LiveTV, SyncPlay, …), auth-form aliases | inside `loadRoutes()` / `loadApiRoutes()`; a whole new family gets a focused `load<Family>Routes()` helper — copy the nearest existing one |
| `src/Server/WebPortal/WebPortalRouter.php` | the web-portal JSON API: `/api/v1/libraries*`, the `/api/v1/media/*` rails, `/api/v1/users/me/*`, favorites / ratings / likes / history, themes (S85), the people-photo rails (a few of these rails overlap with Application — see the exception note below before editing an existing one) | `registerRoutes()` — copy the nearest sibling registration (its auth group, its admin group) |

The repo law (AGENTS.md): **new portal/user-data routes live in WebPortalRouter only.**
HTTP dispatch and hub relay both fall `/api/*` through to the same container-built
WebPortalRouter, so one registration there serves everything; adding the route to
`Application::loadApiRoutes()` as well duplicates and diverges it. The legacy exceptions
are a small roster of reconciled overlap tuples — e.g. `POST /api/v1/media/{id}/watched` /
`/unwatched` (the pair AGENTS.md names, which Application also registers with a
behaviorally identical handler) — and several `/api/v1/libraries*`, `/api/v1/media/*` and
`/api/v1/collections/{id}` rails are registered in both tables too. The authoritative
roster is the union registry in `OpenapiSpecCurrencyTest`, which re-derives the overlaps
from the live routers every run. Application dispatches first, so on an overlap tuple the
Application handler is what answers — the portal-side shadow never does. **Before editing
an existing rail, check which router answers it**; and do not copy the double
registration.

## 2. Write the handler

Registration takes two forms:

```php
$router->get('/api/v1/annotations/{id}', [AnnotationController::class, 'show']);
$router->post('/api/v1/annotations', function (Request $request, array $params): Response { ... });
```

- **Controller action** — `[SomeController::class, 'method']`. A class-string handler is
  resolved through the DI container, so constructor injection works. Portal controllers
  sit at the top level of `src/Server/Http/Controllers/`; family-specific controllers live
  in its subdirectories (Admin, Dlna, Stats, Webhooks, Chromecast, Auth, Roku, Arr,
  AirPlay). All follow the chained-response idiom:

  ```php
  return (new Response())->status(200)->json(['annotation' => $row]);
  ```

- **Closure** — `function (Request $request, array $params): Response`.

Either way the handler **must return a `Response`** — anything else throws
`BadMethodCallException` at dispatch time.

Path params: `{param}` placeholders match a single segment and arrive in `$params`,
percent-decoded once at the routing boundary (S435 — never re-decode them in the
handler). Two matching rules affect where you register:

- An exact **static** path always beats a `{param}` pattern, regardless of registration
  order (the router consults its static map first).
- Among `{param}` patterns the **first registered wins** — keep specific rails above the
  generic `{id}` sibling, as the existing routers do.

## 3. Attach middleware

Middleware is **not** a parameter of `get()`/`post()`/etc. — it rides on a group (the
WebPortalRouter source comments this trap directly):

```php
// in WebPortalRouter::registerRoutes()
$auth = new AuthMiddleware();
$router->group('', function (Router $r): void {
    $r->get('/api/v1/annotations/{id}', [AnnotationController::class, 'show']);
}, [$auth]);
```

The chain runs in order; the first middleware to return a `Response` short-circuits the
handler. Group prefixes and middleware are restored in a `finally`, so an exception during
group registration cannot leak the group's middleware onto later routes. A route
registered outside any middleware group is **anonymous**; gate anything that reads or
writes user data behind `AuthMiddleware` (it populates `$request->userId`), and admin
rails behind `AdminMiddleware` (401 unauthenticated, 403 + audit for non-admins — copy
the admin group in `WebPortalRouter::registerRoutes()` or the gated rails in Application).

Two rails intentionally sit outside the auth group, and they gate differently. The
media-ratings GET is fully public by design (P1-S1) — its handler performs no signed-URL
check at all. The people-photo rail is registered outside the auth group but is NOT
anonymous: its handler gates every reply through
`ArtworkByteResponder::rejectUnlessSigned()` — the same in-handler signed-URL shape used
by the artwork static fast path. Copy that gating only for content served through signed
URLs elsewhere.

## 4. Document it in `openapi.yaml`

Every operation the server serves must exist in the root `openapi.yaml`, and no operation
may exist there un-served — `OpenapiSpecCurrencyTest` recomposes both routers from the
production container on every run and enforces the bijection.

- Path templates mirror the router's spelling: `/api/v1/annotations/{id}`.
- `operationId` follows the established convention: `<verb>_<path-with-underscores>`
  (`get_api_v1_annotations_id`).
- `x-phlix-middleware` must **equal the real route-level chain** — short class names, in
  order: `[]` for anonymous, `[AuthMiddleware]` for an auth-gated route, and so on. For a
  path registered on both routers, the spec documents Application's chain (the served
  one — the single-real-path rule, S349).
- The file header carries the `# SPEC_TOKEN: CS65OPENAPISPECX9G` sentinel mirrored by the
  test; it must survive every edit.
- Success codes: the default is 200. An operation answering 201/202/204/302 etc. is
  individually adjudicated in the pinned table `OpenapiSpecCurrencyTest::adjudicatedSuccessCodes()`
  (M-SERVER-24): when you add such an operation, add its row
  (`[method, path, code, emitter-file]`). The test then verifies the emitter file
  literally contains `->status(<code>)`, forbids a ghost `200` response on adjudicated
  ops, requires a `204` to declare no body, and a `302` to declare the `Location` header.

The generated route manifests vendored in phlix-contracts (and the client/hub fixtures
built from them) are downstream of this spec; their re-vendoring is an estate closeout
ride, not part of this loop.

## 5. Run the test gates

After adding a route or touching either router:

```bash
vendor/bin/phpunit tests/Unit/Server/Contracts/OpenapiSpecCurrencyTest.php
vendor/bin/phpunit tests/Unit/Server/Core/ApplicationRouterWirePathGuardTest.php
vendor/bin/phpunit tests/Unit/Server/WebPortal/WebPortalRouterWirePathGuardTest.php
```

- `OpenapiSpecCurrencyTest` is the spec ↔ router currency tripwire (operation census,
  middleware chains, adjudicated success codes). Its count assertions are floors, not
  exact pins — adding a route never breaks them.
- The two wire-path guards recompose each router and assert the middleware-attach shape
  (also floor-counted).

Then add a controller test: mock the services/repositories the controller's constructor
injects (PHPUnit `createMock()` or Mockery) — e.g. `MediaRatingsController`'s ctor takes
`ItemRepository` + `RatingService`, so those are the seams to mock. Only mock
`Workerman\MySQL\Connection` directly where a collaborator genuinely receives a DB handle;
for query-path coverage the separate option is a real-DB test under `tests/Integration/`.
Then run the full gate set:

```bash
./vendor/bin/phpunit
vendor/bin/phpstan analyse -c phpstan.neon
vendor/bin/phpstan analyse -c phpstan-tests.neon
vendor/bin/phpcs --standard=PSR12 src/
vendor/bin/phpcs --standard=phpcs-tests.xml tests/
```

## Worked example

Task: add a portal rail `GET /api/v1/annotations/{id}` returning one row owned by the
calling user.

1. **Registrar:** WebPortalRouter — it is a user-data rail, so it rides in the auth group.
2. **Handler:** `src/Server/Http/Controllers/AnnotationController.php`:

   ```php
   public function show(Request $request, array $params): Response
   {
       $userId = $request->userId ?? '';
       if ($userId === '') {
           return (new Response())->error(401, 'auth.required', 'Unauthorized');
       }
       // fetch with the injected connection; 404 when missing or foreign-owned
       return (new Response())->status(200)->json(['annotation' => $row]);
   }
   ```

3. **Registration** in `registerRoutes()`, inside the auth group's closure (anonymous
   outside it — do not leave it un-gated):

   ```php
   $r->get('/api/v1/annotations/{id}', [AnnotationController::class, 'show']);
   ```

4. **Spec** in `openapi.yaml`:

   ```yaml
   "/api/v1/annotations/{id}":
     get:
       operationId: "get_api_v1_annotations_id"
       tags: ["General"]
       summary: "Get annotation"
       description: "Fetches one annotation owned by the calling user."
       x-phlix-middleware: [AuthMiddleware]
       security:
         - bearerAuth: []
         - sessionCookie: []
       responses:
         "200":
           description: "Success."
           content:
             application/json:
               schema:
                 type: object
                 additionalProperties: true
         "401":
           $ref: "#/components/responses/Unauthorized"
         "404":
           $ref: "#/components/responses/NotFound"
   ```

5. **Gates:** the three targeted phpunit runs from §5 plus your new controller test — all
   green before you push.
