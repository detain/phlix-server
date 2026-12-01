<?php

/**
 * Phlix media server component: Theming.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Theming;

/**
 * A validated, token-map theme.
 *
 * This is the modern counterpart of {@see Theme}: instead of pointing at a
 * CSS **file** it carries the CSS custom properties themselves, already
 * checked against {@see ThemeTokenAllowlist} and
 * {@see ThemeTokenValidator}'s value grammar. That is what lets the SPA apply
 * a plugin theme with `el.style.setProperty()` instead of injecting a
 * `<style>` tag, which is why `script-src` needs no relaxation (it ships
 * nonce-only). The CSP's `style-src 'unsafe-inline'` remains, deliberately,
 * for the inline style attribute surface — see
 * {@see \Phlix\Server\Http\Middleware\SecurityHeaders::contentSecurityPolicy()}.
 *
 * Instances are only ever produced by {@see ThemeTokenValidator} — the
 * constructor is private, and the one internal opening
 * ({@see self::fromValidated()}) refuses at runtime any caller outside the
 * validator. An instance existing is therefore itself the proof that its
 * tokens are safe, and that law is now enforced by the language rather than
 * by prose: a third path (a plugin, or a future refactor) cannot mint an
 * unchecked theme without tripping a red test.
 *
 * @package Phlix\Theming
 * @since 0.44.0
 */
final class TokenTheme
{
    /**
     * Private by law: only {@see ThemeTokenValidator} may build instances, via
     * {@see self::fromValidated()} below. The promoted properties are exactly
     * the fields {@see \Phlix\Theming\ThemeTokenValidator::build()} has already
     * checked against the payload grammar and {@see ThemeTokenAllowlist}.
     *
     * @param string $id Stable lowercase slug, unique across the registry.
     * @param string $name Human-readable label.
     * @param bool $dark Whether the theme is dark (drives `color-scheme`).
     * @param string|null $extends Id of a base theme whose tokens this one
     *        layers over, or null when the theme is standalone.
     * @param array<string, string> $tokens Allowlisted custom property =>
     *        sanitised value.
     * @param string|null $sourceName Canonical name of the plugin theme
     *        source that contributed this theme; null when host-registered.
     */
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly bool $dark,
        public readonly ?string $extends,
        public readonly array $tokens,
        public readonly ?string $sourceName = null,
    ) {
    }

    /**
     * The validator's door into an instance — nothing else's.
     *
     * @internal Only {@see ThemeTokenValidator::build()} may call this; the
     *         scope check below is that law enforced, not decoration. A caller
     *         that skipped {@see ThemeTokenValidator::validate()} would be
     *         smuggling unchecked values into the object whose existence the
     *         HTTP layer reads as sanitiser-proof.
     *
     * @param array<string, string> $tokens
     *
     * @throws \LogicException When called from any scope other than
     *         {@see ThemeTokenValidator}.
     *
     * @since 0.44.0
     */
    public static function fromValidated(
        string $id,
        string $name,
        bool $dark,
        ?string $extends,
        array $tokens,
        ?string $sourceName = null,
    ): self {
        // Frame 0 describes THIS call; frame 1 is the caller's frame. Called
        // straight from global scope there is no frame 1 at all, which correctly
        // fails the check.
        $producer = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['class'] ?? null;

        if ($producer !== ThemeTokenValidator::class) {
            throw new \LogicException(
                'TokenTheme::fromValidated() is internal to ThemeTokenValidator; produce themes '
                . 'through ThemeTokenValidator::validate() / ::validateBuiltIn() so every '
                . 'instance carries the validator-proof that its tokens are safe.',
            );
        }

        return new self($id, $name, $dark, $extends, $tokens, $sourceName);
    }

    /**
     * Wire shape of the theme.
     *
     * @return array{
     *     id: string,
     *     name: string,
     *     dark: bool,
     *     extends: string|null,
     *     tokens: array<string, string>,
     *     source: string|null
     * }
     *
     * @since 0.44.0
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'dark' => $this->dark,
            'extends' => $this->extends,
            'tokens' => $this->tokens,
            'source' => $this->sourceName,
        ];
    }
}
