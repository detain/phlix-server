# Server copy i18n posture — English-only strings, stable codes as the mapping key

**Status: POSTURE RECORD (no behavior change).** The server emits English-only
user-visible copy by estate design; localization lives in the clients. This page
records where the copy lives, why it stays English, what the clients are supposed
to key on instead of the prose, and the one decision the review wave explicitly
left to the owner. It answers finding `phlix-server-http-041` (low), which rated
the pattern as "estate design posture, not a code defect."

## The posture, stated

- Every user-visible string the server places on the wire is English. There is no
  server-side locale negotiation, no `Accept-Language` branch in any emitter, and
  no translation catalog shipped in this repo.
- Localization is a client concern. The web estate translates through the
  `@phlix/ui` message catalogs; the console client translates through its own
  `resources/lang/` catalogs; the other clients (roku, tizen, windows, mobile)
  each own their string layer. The server's job is to hand those clients
  something stable to key on — a code — not to guess the viewer's language.
- Static error pages say what they are: `ErrorPages.php:174` renders
  `<html lang="en">`, honest about the only language the page speaks.

## Codes are the mapping key, not prose

The wire contract is `@phlix/contracts`: its error-code registry
(`dist/error-codes.json`, vendored here as
`tests/Fixtures/Contracts/error-codes.json`) is the canonical list of codes a
client may map to a localized message. `tests/Unit/Contracts/ErrorCodesContractTest`
enforces the estate law on every commit:

- every value placed on a wire `code` / `error_code` field must be a registry
  member (channels `ws` and `rest`, scanned positionally);
- a missing or new code means **fix the contract first** (edit
  `phlix-contracts` `src/errors.ts`, retag, re-vendor the fixture) and only then
  the emitter — never invent a code in server source.

The envelope shape the finding pointed at is
`Response::error(int $status, string $code, string $message, array $extra = [])`
(`src/Server/Http/Response.php:264`): the JSON body carries both the human
`error` label and the stable `code` key, so a client that wants German renders
its catalog entry for `code` and never touches the English literal. The
sign-in arms of `AuthController` are the live pattern (the review-era citation
was `:413-420`; current lines):

| Arm | Response | Code on wire |
|---|---|---|
| provider outage (`src/Server/Http/Controllers/AuthController.php:425-428`) | `503`, message "LDAP authentication is temporarily unavailable." | `provider_unavailable` |
| credential refusal (`src/Server/Http/Controllers/AuthController.php:435-438`) | `401`, message "Invalid credentials" | `auth.invalid_credentials` |

The access-schedule gate follows the same shape on its refusals
(`AccessScheduleMiddleware::denyForProfile` and `noProfileRefusal` answer
`403` with code `access.scheduled` and the English sentence riding along in a
`message` extra), and `ControllerCopy::STREAM_LIMIT_MESSAGE` is consumed the
same way by `StreamLimitMiddleware.php:141`.

## The residual: the code-less half-envelope

`Response::errorPlain(int $status, string $message, array $extra = [])`
(`src/Server/Http/Response.php:300`) predates the registry and emits only the
bare `error` field — no `code` key — across roughly 162 call sites in `src/`
(AdminLiveTvController, MediaItemController, AudiobookController,
ProfilesController, BookController, WebPortalRouter and friends). Its docblock
is explicit that existing clients text-match the bare `error` field, so
promoting those arms to the coded envelope is a wire change, not a refactor.

**Considered and deferred to the owner.** `phlix-server-http-041` suggested that
full coverage would mean surfacing a stable code on every such string —
including the `errorPlain` family — so clients map `code` → localized message
instead of rendering the literal. This wave records the posture and changes no
behavior: the per-string code-surfacing sweep would move the wire contract for
~162 sites at once (contract additions, re-vendor, and client-side consumers
that today match the text), and the `errorPlain` docblock already names that
promotion as deliberately out of scope. The decision to fund it is an owner
call, not a lane call.

## Law for new surfaces

1. Emit English copy from the server; never branch on a locale.
2. Put a stable registry code on the wire with it (`Response::error`, or a
   `code` extra beside a bare label) so clients can localize by key.
3. If the code does not exist yet, it goes into `@phlix/contracts` first —
   the contract test will not let an invented code through.
4. Home repeated copy in `ControllerCopy` (one named constant per
   user-visible outcome, SH-041) rather than re-typing literals.
5. Keep HTML error output honest about its language (`lang="en"`).
