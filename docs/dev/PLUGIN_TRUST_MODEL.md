# Plugin trust model: installed and enabled means full trust

**Status:** accepted architecture — documentation cure for
phlix-server-plugins-039 (S-server-plugins-24). No behavior change.
**Scope:** `src/Plugins/` (PluginLoader, ComposerRunner, Manifest family,
signature gate) and what plugin code may reach at runtime. The author-facing
how-to lives in the external estate guide,
[phlix-docs developer guide](https://detain.github.io/phlix-docs/plugins/developer-guide);
this page is the in-tree security-truth statement the guide should mirror.

## The model

An enabled plugin runs **in-process, as the server user, in the resident
workers**. `PluginLoader::wire()`/`enable()` construct the plugin's entry
class inside the host PHP-DI container, and its listeners are attached to
the shared `ListenerRegistry` plus the capability registries — so plugin
code executes on the same dispatch path as first-party server code. From
there it can reach:

- the host DI container, and through it **database credentials and live
  connections**;
- **auth tokens** and session material handled by server services;
- **every other plugin's persisted settings** (the shared `plugin_settings`
  table, not a per-plugin namespace boundary);
- the filesystem with the service account's permissions.

There is no permission system that narrows any of this. Trust is granted
wholesale, all-or-nothing, at the moment an operator installs and enables
the plugin.

## What the install-time bounds actually bound

`ComposerRunner` passes `--no-scripts --no-plugins` on both the install
invocation and the dump-autoload fallback (the "S1 — RCE kill-switch"
comments in `src/Plugins/Installer/ComposerRunner.php`). These stop **composer
scripts and composer plugins from executing during installation** — they
bound install-time command execution only. They say nothing about the
plugin's own PHP code, which runs unrestricted once the plugin is enabled.

The supply-chain controls help an operator choose **what** to trust; they do
not limit **what** trusted code can do:

- The default-deny gate fires at the **install chokepoint**
  (`PluginLoader::install()` → `assertVerifiedOrOverride()`), which both the
  admin UI and the auto-updater inherit. Without
  `PHLIX_PLUGINS_ALLOW_UNVERIFIED=1`, a remote install requires the catalog
  entry's pinned artifact sha256 (SV-S1b/S2b) to be verified against the
  downloaded bytes. Local sources (`file://` or a bare path) are exempt from
  this env gate but bound by the phlix-server-plugins-003/036 rules — they
  must land inside the configured local source roots
  (`PHLIX_PLUGINS_LOCAL_SOURCES` / `local_sources_roots`).
- The operator trusted-signature allowlist (`PHLIX_PLUGINS_TRUSTED_SIGNATURES`
  / `..._FILE`, read by `SignatureVerifier`) is a **separate
  manifest-content seam** — tamper detection / an operator pin, never
  publisher identity (see its class doc). It is not what the env gate above
  consults.
- None of these controls narrows runtime reach — they all act at install
  time only.

## What a manifest can and cannot declare

The manifest schema (canonical copy:
`vendor/detain/phlix-shared/schemas/manifest.schema.json`) carries a closed
top-level vocabulary: `name`, `version`, `type`, `entry`, `events`,
`settings`, `signature`, `phlix_min_server_version`. There is **no
`permissions`, `capabilities`, or `scopes` field**. Unknown top-level fields
are reported by `ManifestSchema::validate()` as `unknown_field` errors, and
the installer treats a non-empty error list as a hard failure — so a plugin
**cannot self-declare a narrower reach**. A `permissions` block would not be
honored; it would abort the install. The `settings` section is operator
input, not a capability grant.

**Bottom line: installing and enabling a plugin grants it complete trust in
this server. Review the source, or pin catalog artifacts you trust — that
choice is the boundary.**

## Owner decision (tracked, not implemented here)

A permission-scoped service-token container — handing plugins scoped
credentials instead of the host container's reach — is an **architectural
owner decision**, deliberately out of scope for this documentation step,
and no partial layer was invented. Cross-repo note: the authoring-contract
wording is shared with the phlix-docs developer-guide page and the
phlix-plugin-* lanes; keep all three in step if the model ever changes.
