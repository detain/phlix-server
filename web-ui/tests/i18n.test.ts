/**
 * Client module tests — parsing, priority table, registry lookup, and the
 * wiring/source pins that keep the seam honest. Pure over the module's public
 * surface (no DOM, no app factory here — the factory chain is proven in
 * tests/i18n-seam.test.ts).
 *
 * Runtime: node's built-in test runner (`npm test`) with native TS type
 * stripping — zero dev dependencies, matching web-ui's lean footprint.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { LOCALE_CODES, loadLocaleMessages } from '@phlix/ui';
import type { PhlixMessagesConfig } from '@phlix/ui';
import {
    resolveLocale,
    messagesForLocale,
    documentLangFor,
    normalizeLocaleTag,
    isSupportedLocale,
    FALLBACK_LOCALE,
    SUPPORTED_LOCALES,
} from '../src/i18n/index.ts';

describe('normalizeLocaleTag', () => {
    it('parses BCP-47 tags to a lowercase primary subtag', () => {
        assert.equal(normalizeLocaleTag('en-US'), 'en');
        assert.equal(normalizeLocaleTag('ES_es'), 'es');
        assert.equal(normalizeLocaleTag('  zh-Hans-CN '), 'zh');
    });

    it('maps EVERY Portuguese signal to the one shipped pt catalog (pt_BR)', () => {
        // Region-aware exception to the primary-subtag rule (docblock in
        // src/i18n/index.ts): collapsing pt to bare 'pt' would drop the only key
        // the registry has, degrading every pt device to English.
        assert.equal(normalizeLocaleTag('pt'), 'pt_BR');
        assert.equal(normalizeLocaleTag('pt_BR'), 'pt_BR');
        assert.equal(normalizeLocaleTag('PT_br'), 'pt_BR');
        assert.equal(normalizeLocaleTag('pt-PT'), 'pt_BR'); // European pt sees Brazilian, not English
        assert.equal(normalizeLocaleTag('pt-419'), 'pt_BR');
    });

    it('yields null for empty/whitespace/absent signals', () => {
        assert.equal(normalizeLocaleTag(''), null);
        assert.equal(normalizeLocaleTag('   '), null);
        assert.equal(normalizeLocaleTag(null), null);
        assert.equal(normalizeLocaleTag(undefined), null);
    });
});

describe('isSupportedLocale', () => {
    it('accepts every registered locale and rejects the rest', () => {
        for (const locale of SUPPORTED_LOCALES) {
            assert.equal(isSupportedLocale(locale), true);
        }
        // Genuinely unsupported: raw subtags that never key a catalog. 'pt' is
        // deliberately rejected BEFORE normalization — the registry key is the
        // region tag 'pt_BR' (see normalizeLocaleTag).
        assert.equal(isSupportedLocale('zz'), false);
        assert.equal(isSupportedLocale('ko'), false);
        assert.equal(isSupportedLocale('pt'), false);
        assert.equal(isSupportedLocale(null), false);
        assert.equal(isSupportedLocale('constructor'), false); // prototype keys never count
    });
});

describe('resolveLocale priority (explicit → env → navigator → fallback)', () => {
    it('explicit beats env and navigator', () => {
        assert.equal(resolveLocale({ explicit: 'en', env: 'zz', navigatorLanguage: 'zz' }), 'en');
    });

    it('env beats navigator', () => {
        assert.equal(resolveLocale({ env: 'en', navigatorLanguage: 'zz-ZZ' }), 'en');
    });

    it('navigator is used when no higher signal exists', () => {
        assert.equal(resolveLocale({ env: null, navigatorLanguage: 'de-DE' }), 'de');
    });

    it('unsupported signals fall through to the fallback locale', () => {
        assert.equal(resolveLocale({ explicit: 'zz', env: 'xx_YY', navigatorLanguage: 'kl-GL' }), FALLBACK_LOCALE);
    });

    it('a higher-priority UNSUPPORTED signal does not veto a lower supported one', () => {
        // 'zz' parses but has no catalog → the walk continues to the next signal.
        assert.equal(resolveLocale({ explicit: 'zz-ZZ', env: null, navigatorLanguage: 'en_US' }), 'en');
    });

    it('a higher-priority SUPPORTED regional signal wins outright', () => {
        assert.equal(resolveLocale({ explicit: 'es-ES', env: 'ja', navigatorLanguage: 'de' }), 'es');
    });

    it('every Portuguese signal resolves to pt_BR', () => {
        assert.equal(resolveLocale({ navigatorLanguage: 'pt-PT' }), 'pt_BR');
    });

    it('never returns anything outside SUPPORTED_LOCALES', () => {
        const probes = ['', '   ', 'x', 'en-Latn-US', 'EN', 'en_US', null, undefined] as const;
        for (const explicit of probes) {
            for (const env of probes) {
                for (const navigatorLanguage of probes) {
                    const locale = resolveLocale({ explicit, env, navigatorLanguage });
                    assert.ok(SUPPORTED_LOCALES.includes(locale));
                }
            }
        }
    });
});

describe('messagesForLocale', () => {
    it('en resolves to an EMPTY override (ui English defaults pass through untouched)', async () => {
        assert.deepEqual(await messagesForLocale('en'), {});
        assert.deepEqual(await messagesForLocale('EN-US'), {});
    });

    it('unsupported/mistyped locales select the fallback catalog without throwing', async () => {
        assert.deepEqual(await messagesForLocale('klingon'), await messagesForLocale(FALLBACK_LOCALE));
        assert.deepEqual(await messagesForLocale(''), await messagesForLocale(FALLBACK_LOCALE));
    });

    it('returns a fresh two-level copy per call (registry data is unshared and unmutatable)', async () => {
        const a = await messagesForLocale('es');
        const b = await messagesForLocale('es');
        assert.notEqual(a, b);
        assert.deepEqual(a, b);
        // Mutating one copy must not bleed into the next — the groups are copies
        // too, and ui's loader memoises the bundle OBJECT underneath (the exact
        // sharing that freshCopy defends against).
        const firstGroup = Object.keys(a)[0] as keyof typeof a;
        const anyKey = Object.keys(a[firstGroup] as object)[0];
        (a[firstGroup] as Record<string, string>)[anyKey] = 'ZZZ-MUTATED';
        assert.notEqual((b[firstGroup] as Record<string, string>)[anyKey], 'ZZZ-MUTATED');
        const c = await messagesForLocale('es');
        assert.notEqual((c[firstGroup] as Record<string, string>)[anyKey], 'ZZZ-MUTATED');
    });

    it('the six estate locales resolve to complete, non-empty override maps', async () => {
        const esBundle = await loadLocaleMessages('es');
        for (const locale of SUPPORTED_LOCALES) {
            if (locale === 'en') continue;
            const cfg = await messagesForLocale(locale);
            assert.ok(Object.keys(cfg).length > 0, `${locale} must carry groups`);
            assert.deepEqual(Object.keys(cfg).sort(), Object.keys(esBundle).sort(), `${locale} group set == ui es bundle group set`);
        }
    });

    it('the result is a legal PhlixMessagesConfig for the ui seam (type-level pin)', async () => {
        const cfg: PhlixMessagesConfig = await messagesForLocale(resolveLocale({ navigatorLanguage: 'ja-JP' }));
        assert.ok(cfg);
    });
});

describe('documentLangFor (BCP-47 value for <html lang>)', () => {
    it('maps the one underscore-keyed registry locale to its hyphenated tag', () => {
        assert.equal(documentLangFor('pt_BR'), 'pt-BR');
    });

    it('is the identity for every single-subtag locale', () => {
        for (const locale of SUPPORTED_LOCALES) {
            if (locale === 'pt_BR') continue;
            assert.equal(documentLangFor(locale), locale);
        }
    });

    it('every supported locale yields a legal BCP-47 language tag (no underscores)', () => {
        for (const locale of SUPPORTED_LOCALES) {
            // language['-script']['-region'] shape as the registry can produce it.
            assert.match(documentLangFor(locale), /^[a-z]{2,3}(-[A-Z]{2})?$/);
        }
    });
});

describe('registry parity with the @phlix/ui pin (drift guard)', () => {
    it('SUPPORTED_LOCALES minus en == exactly the tags ui LOCALE_CODES ships', () => {
        const uiTags = [...LOCALE_CODES].sort();
        const clientTags = SUPPORTED_LOCALES.filter((locale) => locale !== 'en').sort();
        assert.deepEqual(clientTags, uiTags);
    });
});

describe('wiring source pins (mechanical proofs the seam is reachable)', () => {
    it('main.ts resolves the boot locale ONCE and threads it into both seam arms', () => {
        const main = readFileSync(new URL('../src/main.ts', import.meta.url), 'utf8');
        // One resolution — the "resolve ONCE" law in the config comment, now
        // load-bearing for the lang stamp too (two arms, one source of truth).
        const resolutions = main.match(/resolveLocale\(\)/g) ?? [];
        assert.equal(resolutions.length, 1, 'main.ts must call resolveLocale() exactly once');
        assert.ok(
            /const bootLocale = resolveLocale\(\);/.test(main),
            'main.ts must capture the resolved boot locale in a binding',
        );
        assert.ok(
            /messages:\s*await messagesForLocale\(bootLocale\)/.test(main),
            'main.ts must pass await messagesForLocale(bootLocale) into createPhlixApp',
        );
        // The document language must be stamped from the SAME binding, before
        // mount — a page that renders first and fixes lang later lets assistive
        // tech start reading under the wrong default (phlix-server-once-045).
        assert.ok(
            /document\.documentElement\.lang = documentLangFor\(bootLocale\);/.test(main),
            'main.ts must stamp documentElement.lang from the resolved boot locale',
        );
        const stampPos = main.indexOf('document.documentElement.lang');
        const mountPos = main.indexOf("app.mount('#phlix-app')");
        assert.ok(
            stampPos !== -1 && mountPos !== -1 && stampPos < mountPos,
            'the lang stamp must execute before app.mount',
        );
    });

    it('the i18n module reads the VITE_PHLIX_LOCALE build constant', () => {
        const source = readFileSync(new URL('../src/i18n/index.ts', import.meta.url), 'utf8');
        assert.ok(
            /VITE_PHLIX_LOCALE/.test(source),
            'src/i18n/index.ts must read the VITE_PHLIX_LOCALE env signal',
        );
    });

    it('the env constant is type-declared for vue-tsc', () => {
        const decl = readFileSync(new URL('../src/vite-env.d.ts', import.meta.url), 'utf8');
        assert.ok(/readonly VITE_PHLIX_LOCALE\?: string;/.test(decl));
    });
});
