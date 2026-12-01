import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import { resolve } from 'node:path';

/**
 * Vite config for the shared Vue 3 SPA consumer.
 *
 * The build output is a COMMITTED artifact: `vite build` writes directly
 * into the server's `public/assets/app/` (see `build.outDir` below) and that
 * committed tree — not `node_modules/` — is the runtime artifact the server
 * ships and serves. The S253 staleness gate enforces the contract in CI
 * (the Web UI workflow runs `npm ci && npm run build` and asserts
 * `git diff --exit-code -- public/assets/app/`): any change under `web-ui/`
 * (sources, `package.json`, lockfile) must land in the SAME commit as its
 * regenerated bundle.
 *
 * - `base: '/assets/app/'` so emitted asset URLs resolve correctly when the
 *   bundle is served from `public/assets/app/` by the server's static-file
 *   handler (and nginx `try_files` in production).
 * - `build.outDir` points directly into the server's `public/assets/app/`
 *   so the committed bundle is the artifact the server ships — the production
 *   Workerman server has no Node build dependency at runtime.
 * - `emptyOutDir: true` keeps the bundle directory clean between builds.
 * - The root `index.html` is the HTML entry point: Vite rewrites its
 *   script/link references to the hashed chunk names at build time and emits
 *   the result into `outDir`. The committed
 *   `public/assets/app/index.html` is the shell
 *   `SharedUiController::shell()` serves for `/app` and `/app/*` deep links,
 *   so hashed-filename correctness lives in the committed bundle itself —
 *   nothing injects asset names into a page template at runtime (the Smarty
 *   page shell an earlier revision of this header described is retired; see
 *   AGENTS.md, 'Web portal').
 * - `manifest: true` emits `.vite/manifest.json` alongside the bundle. The
 *   server reads it in exactly one place, `ViteAssets::getEntryJsPath()`,
 *   where `SharedUiController::shell()` uses it to verify that a built
 *   bundle is present — a missing manifest yields the 503 'web portal is
 *   not ready' page, never a filename-injection step.
 */
export default defineConfig({
    plugins: [vue()],
    base: '/assets/app/',
    build: {
        outDir: resolve(__dirname, '../public/assets/app'),
        emptyOutDir: true,
        sourcemap: true,
        manifest: true,
    },
});
