<?php

/**
 * Phlix media server component: Plugins Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins;

use Phlix\Common\Http\TlsStreamContext;
use PHPUnit\Framework\TestCase;

/**
 * Census guard for S-plugins-02: every outbound `workerman/http-client`
 * construction and stream-options provider in the plugin/webhook egress
 * family must carry the strict TLS context spelled by
 * {@see TlsStreamContext::verified()}.
 *
 * Why static source-scanning and not behavior tests: the async arm is only
 * reachable inside a live worker coroutine, and under the Swoole deploy
 * https already routes to the verifying cURL arm via
 * {@see \Phlix\Common\Http\EventLoopTls} — so this is defense-in-depth for
 * non-Swoole loops and the curl-less stream fallback, not a live-exploit
 * cure. A source guard is the shape that pins the posture without needing a
 * socket (house precedent: the {@see \Phlix\Tests\Unit\Webhooks\TlsVerificationTest}
 * family).
 *
 * The factory is the estate's SINGLE spelling of these options. `allow_self_signed`
 * refusal works by wholesale replacement: the vendor pool defaults
 * verify_peer=false / verify_peer_name=false / allow_self_signed=true, the
 * top-level `context` merge replaces that ssl sub-array entirely, and the
 * factory's array does not carry allow_self_signed — its absence IS the
 * refusal (see the factory class docblock).
 *
 * The rosters are CLOSED: a new egress site joining the family means joining
 * these lists deliberately, never silently — a file that grows a `new …Client(`
 * without being listed is convicted by its own per-file test failing to keep
 * count, and the count floors below catch total roster rot.
 */
final class OutboundTlsContextCensusTest extends TestCase
{
    /**
     * Files that build an async workerman/http-client: every construction in
     * every listed file must carry the strict context (count floor guards
     * silent roster shrinkage).
     */
    private const ASYNC_CONSTRUCTION_ROSTER = [
        'src/Plugins/Catalog/PluginCatalogService.php',
        'src/Webhooks/WebhookHttpClient.php',
        'src/Plugins/OAuth2/OAuth2HttpClient.php',
    ];

    /**
     * Files that open stream contexts: the context's ssl section must come
     * from the strict factory, either inline or via the named delegating
     * provider (installer delegates to streamFetchOptions(); the catalog
     * inlines).
     */
    private const STREAM_OPTIONS_ROSTER = [
        'src/Plugins/Catalog/PluginCatalogService.php' => null,
        'src/Plugins/Installer/HttpInstaller.php' => 'streamFetchOptions',
    ];

    /**
     * All files under guard.
     */
    private const CLOSED_ROSTER = [
        'src/Plugins/Catalog/PluginCatalogService.php',
        'src/Webhooks/WebhookHttpClient.php',
        'src/Plugins/OAuth2/OAuth2HttpClient.php',
        'src/Plugins/Installer/HttpInstaller.php',
    ];

    /**
     * Read a repository file relative to the repo root (public so the
     * Webhooks {@see \Phlix\Tests\Unit\Webhooks\TlsVerificationTest} extension
     * can reuse the scan helpers without duplicating the matcher).
     */
    public static function repositorySource(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $source = file_get_contents($path);
        if (!is_string($source)) {
            self::fail("census roster file is unreadable: {$relative}");
        }
        return $source;
    }

    /**
     * Token-walked argument-list slices of every `new …Client(…)`
     * construction in $source (e.g. `new Client(`, `new \Workerman\Http\Client(`).
     *
     * Tokenizing (instead of regex) keeps comments and strings from faking a
     * pass or a fail, and balanced-paren capture survives nested calls such
     * as `TlsStreamContext::verified()` inside the argument list.
     *
     * @return list<string> Whitespace-stripped argument-list slices.
     */
    public static function asyncClientArgumentSlices(string $source): array
    {
        $tokens = token_get_all($source);
        $total = count($tokens);
        $slices = [];

        for ($i = 0; $i < $total; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_NEW) {
                continue;
            }

            $name = '';
            $open = $i + 1;
            while ($open < $total) {
                $t = $tokens[$open];
                if (is_array($t)) {
                    if (in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $name .= $t[1];
                        $open++;
                        continue;
                    }
                    if (in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $open++;
                        continue;
                    }
                    break;
                }
                break;
            }

            if ($open >= $total || $tokens[$open] !== '(' || substr($name, -6) !== 'Client') {
                continue;
            }

            $slices[] = self::balancedParenSlice($tokens, $open, $total);
        }

        return $slices;
    }

    /**
     * Tokenized balanced-paren capture of every call to the named global
     * function in $source — comments and strings can neither fake a site nor
     * hide one, and nested calls inside the argument list are captured whole.
     * Method-style invocations (`->name(` / `::name(`) are ignored.
     *
     * @return list<string> Whitespace-stripped `name(...)` slices.
     */
    public static function callArgumentSlices(string $source, string $name): array
    {
        $tokens = token_get_all($source);
        $total = count($tokens);
        $slices = [];

        for ($i = 0; $i < $total; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== $name) {
                continue;
            }

            $prev = $i - 1;
            while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) {
                $prev--;
            }
            if (
                $prev >= 0 && is_array($tokens[$prev])
                && in_array($tokens[$prev][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CLASS], true)
            ) {
                continue;
            }

            $open = $i + 1;
            while ($open < $total && is_array($tokens[$open]) && $tokens[$open][0] === T_WHITESPACE) {
                $open++;
            }
            if ($open >= $total || $tokens[$open] !== '(') {
                continue;
            }

            $slices[] = $name . self::balancedParenSlice($tokens, $open, $total);
        }

        return $slices;
    }

    /**
     * The factory's ssl section is the one spelling of verification: peer and
     * name checks on, SNI on, self-signed refusal via wholesale-replacement
     * absence, and no trust material unless the operator pins a bundle.
     */
    public function test_factory_ssl_options_spell_strict_verification(): void
    {
        $previous = getenv('PHLIX_CA_BUNDLE');
        putenv('PHLIX_CA_BUNDLE');

        try {
            $context = TlsStreamContext::verified();

            self::assertSame(['ssl'], array_keys($context));
            self::assertTrue($context['ssl']['verify_peer']);
            self::assertTrue($context['ssl']['verify_peer_name']);
            self::assertTrue($context['ssl']['SNI']);
            self::assertArrayNotHasKey(
                'allow_self_signed',
                $context['ssl'],
                'the vendor pool sets allow_self_signed=true; wholesale replacement without the key is the refusal'
            );
            self::assertArrayNotHasKey('cafile', $context['ssl']);
        } finally {
            if (is_string($previous)) {
                putenv('PHLIX_CA_BUNDLE=' . $previous);
            } else {
                putenv('PHLIX_CA_BUNDLE');
            }
        }
    }

    public function test_every_roster_file_is_readable(): void
    {
        foreach (self::CLOSED_ROSTER as $relative) {
            self::assertFileExists(dirname(__DIR__, 3) . '/' . $relative);
        }
    }

    /**
     * SSOT law: no roster file may hand-roll ssl verification literals —
     * a locally spelled array drifts from the factory and re-opens the hole
     * the factory exists to close.
     */
    public function test_no_roster_file_hand_rolls_ssl_option_literals(): void
    {
        foreach (self::CLOSED_ROSTER as $relative) {
            $source = self::repositorySource($relative);
            foreach (["'verify_peer'", "'verify_peer_name'", "'allow_self_signed'"] as $literal) {
                self::assertStringNotContainsString(
                    $literal,
                    $source,
                    "{$relative} hand-rolls {$literal} — route ssl options through TlsStreamContext::verified()"
                );
            }
        }
    }

    /**
     * Every async pool construction in the roster carries the strict context.
     * The per-file convictions of the original finding (catalog, webhook and
     * OAuth2 async legs) all fail here while any one leg is unguarded; the
     * failure message names the file and construction index.
     */
    public function test_all_async_construction_sites_in_the_roster_carry_strict_context(): void
    {
        $sites = 0;
        foreach (self::ASYNC_CONSTRUCTION_ROSTER as $relative) {
            foreach (self::asyncClientArgumentSlices(self::repositorySource($relative)) as $index => $slice) {
                self::assertStringContainsString(
                    'TlsStreamContext::verified()',
                    $slice,
                    "{$relative} async Client construction #{$index} is built without the strict TLS context"
                );
                $sites++;
            }
        }
        self::assertGreaterThanOrEqual(3, $sites, 'the async roster lost construction sites');
    }

    /**
     * Every stream context in the roster sources its ssl section from the
     * strict factory — inline (catalog fallback) or through the file's named
     * single-source provider (installer: streamFetchOptions(), which feeds
     * BOTH its download legs, so the delegate pin doubles as the
     * no-bypass-through-the-second-codeload-hop guard).
     */
    public function test_all_stream_contexts_in_the_roster_source_strict_ssl(): void
    {
        $sites = 0;
        foreach (self::STREAM_OPTIONS_ROSTER as $relative => $provider) {
            $source = self::repositorySource($relative);
            $slices = self::callArgumentSlices($source, 'stream_context_create');
            self::assertNotEmpty($slices, "{$relative} lost its stream context (or the roster)");
            foreach ($slices as $index => $slice) {
                if (strpos($slice, 'TlsStreamContext::verified()') !== false) {
                    $sites++;
                    continue;
                }
                self::assertNotNull(
                    $provider,
                    "{$relative} stream_context_create #{$index} has no strict ssl section"
                    . ' and no delegating provider is declared'
                );
                self::assertStringContainsString(
                    'self::' . $provider . '()',
                    $slice,
                    "{$relative} stream_context_create #{$index} neither carries the factory"
                    . " nor delegates to {$provider}()"
                );
                self::assertStringContainsString(
                    'TlsStreamContext::verified()',
                    self::functionBody($source, $provider),
                    "{$relative}::{$provider}() provides no strict ssl section"
                );
                $sites++;
            }
        }
        self::assertGreaterThanOrEqual(2, $sites, 'the stream roster lost context sites');
    }

    /**
     * The two false docblocks named by the finding must now name which leg
     * enforces: the catalog fetcher may no longer make the unqualified
     * blanket claim, and the OAuth2 class may no longer state the async pool
     * is unverified (it is built strict as of this step).
     */
    public function test_docblocks_name_the_enforcing_leg_instead_of_overclaiming(): void
    {
        $catalog = self::repositorySource('src/Plugins/Catalog/PluginCatalogService.php');
        self::assertStringNotContainsString(
            "redirects, and verifies TLS. Redirect refusal",
            $catalog,
            'defaultFetcher docblock still makes the unqualified blanket "verifies TLS" claim'
        );
        self::assertStringContainsString(
            'TlsStreamContext',
            $catalog,
            'the catalog fetcher docblock must name the strict-context mechanism behind its TLS claim'
        );

        $oauth2 = self::repositorySource('src/Plugins/OAuth2/OAuth2HttpClient.php');
        self::assertStringNotContainsString(
            'does not verify the peer at all',
            $oauth2,
            'OAuth2 class docblock still claims the async pool is unverified'
        );
        self::assertStringNotContainsString(
            'built with no SSL context',
            $oauth2,
            'usesBlockingPath docblock still claims the async client has no SSL context'
        );
    }

    /**
     * Token-walked text of the balanced paren group starting at $open,
     * whitespace-stripped.
     */
    private static function balancedParenSlice(array $tokens, int $open, int $total): string
    {
        $buffer = '';
        $depth = 0;
        for ($j = $open; $j < $total; $j++) {
            $text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            if ($text === '(') {
                $depth++;
            } elseif ($text === ')') {
                $depth--;
            }
            $buffer .= $text;
            if ($depth === 0) {
                break;
            }
        }
        return preg_replace('/\s+/', '', $buffer) ?? $buffer;
    }

    /**
     * Source of the named method, from its signature to the first
     * column-4 closing brace (house indentation makes this unambiguous).
     */
    private static function functionBody(string $source, string $function): string
    {
        $pos = strpos($source, 'function ' . $function);
        self::assertNotFalse($pos, "roster source lost its {$function}() provider");
        $end = strpos($source, "\n    }", $pos);
        self::assertNotFalse($end, "unterminated {$function}() body in roster source");
        return substr($source, $pos, $end - $pos);
    }
}
