<?php

/**
 * Phlix media server component: Plugins.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins;

use Phlix\Plugins\Exception\InvalidManifestException;
use Phlix\Plugins\Manifest\ManifestSchema;
use Phlix\Shared\Plugin\ManifestValidationError;
use RuntimeException;

/**
 * Backwards-compatibility wrapper preserving the legacy
 * `Phlix\Plugins\Manifest` FQCN for one release.
 *
 * The DTO surface (readonly properties, `fromJson`, `fromArray`,
 * `toArray`, `manifestType`) has moved to
 * {@see \Phlix\Shared\Plugin\Manifest} in `detain/phlix-shared`. The
 * `validate()` method has been extracted to
 * {@see \Phlix\Plugins\Manifest\ManifestSchema} because it depends on the
 * JSON Schema bundled with `phlix-server`.
 *
 * Existing consumers that called `$manifest->validate()` still work via
 * this wrapper; new code should prefer the explicit collaborator:
 *
 *     $errors = (new ManifestSchema())->validate($manifest);
 *
 * AUTHORING CONTRACT (phlix-server-plugins-039): the manifest vocabulary is
 * closed — name, version, type, entry, events, settings, signature,
 * phlix_min_server_version — and there is NO permission, capability, or
 * scope field. Unknown top-level fields (including a self-declared
 * `permissions`) are reported by validate() as `unknown_field` errors, and
 * the installer aborts on a non-empty error list, so a plugin cannot
 * declare a narrower reach for itself: installed AND enabled means full
 * in-process trust. In-tree truth: docs/dev/PLUGIN_TRUST_MODEL.md; the
 * estate authoring guide lives in the external phlix-docs developer guide —
 * keep the wording coordinated across both.
 *
 * @deprecated since 0.11.0 — use \Phlix\Shared\Plugin\Manifest for the
 *             value object and \Phlix\Plugins\Manifest\ManifestSchema
 *             for validation. This wrapper will be removed in 0.12.0.
 * @see \Phlix\Shared\Plugin\Manifest
 * @see \Phlix\Plugins\Manifest\ManifestSchema
 *
 * @package Phlix\Plugins
 * @since 0.10.0
 */
final class Manifest extends \Phlix\Shared\Plugin\Manifest
{
    /**
     * Parse a JSON manifest, translating the shared package's
     * {@see RuntimeException} into the legacy
     * {@see InvalidManifestException} so existing catchers keep
     * working.
     *
     * @throws InvalidManifestException When the JSON is malformed or the root is not an object.
     */
    #[\Override]
    public static function fromJson(string $json): static
    {
        try {
            return parent::fromJson($json);
        } catch (RuntimeException $e) {
            if ($e instanceof InvalidManifestException) {
                throw $e;
            }
            throw new InvalidManifestException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Validate the manifest using the bundled `manifest.schema.json` and
     * unknown-field soft rules.
     *
     * @return list<ManifestValidationError>
     */
    public function validate(): array
    {
        return (new ManifestSchema())->validate($this);
    }
}
