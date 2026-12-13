import {
    createPhlixApp,
    buildAdminRoutes,
    LibraryScanPage,
    BooksPage,
    BookDetailPage,
    BookReaderPage,
    AudiobooksPage,
    AudiobookDetailPage,
    AudiobookPlayerPage,
    PhotoAlbumsPage,
    PhotoAlbumPage,
    PhotoViewPage,
    PhotoSlideshowPage,
    SearchPage,
    MusicArtistsPage,
    MusicArtistPage,
    MusicAlbumPage,
    MusicTracksPage,
    MusicPlayerPage,
} from '@phlix/ui';
import '@phlix/ui/style.css';
import '@phlix/ui/fonts.css';
import { messagesForLocale, resolveLocale, documentLangFor } from './i18n';

// The boot locale is resolved ONCE and threaded through both arms of the i18n
// seam: the catalog override in the config below, and the document language
// stamped here. The static `<html lang="en">` in index.html is only the
// pre-boot default — assistive tech and search engines must see the SAME
// locale the UI actually renders in (finding phlix-server-once-045). Module
// scripts are deferred by the browser, so `document.documentElement` exists
// at this point; `documentLangFor` turns the registry key into a legal
// BCP-47 tag (pt_BR → pt-BR). The stamp is deliberately NOT deferred into
// the async boot below: a viewer whose locale chunk is still in flight must
// already be reading the right language, not the shipped default.
const bootLocale = resolveLocale();
document.documentElement.lang = documentLangFor(bootLocale);

// The catalog arm runs inside an async boot: since @phlix/ui v1.1.0 the locale
// bundles are lazy loader chunks (phlix-ui-shell-009), so resolving them is an
// await. The 'en' path resolves with no network at all (empty override, no
// chunk), keeping the dominant boot immediate.
async function boot(): Promise<void> {
    const app = createPhlixApp({
        // i18n seam (config-time, @phlix/ui R6.5c): resolve the boot locale ONCE
        // at startup (VITE_PHLIX_LOCALE → navigator.language → 'en' — no runtime
        // switcher per estate doctrine) and pass that locale's ui-catalog
        // override map, which ui's mergeMessages lays OVER its English defaults.
        // 'en' resolves to an EMPTY override, so English rendering is
        // byte-identical to omitting the field entirely (see src/i18n/index.ts
        // for the full law).
        messages: await messagesForLocale(bootLocale),
        // Top-bar nav. The shell replaces its default Browse/Settings links once
        // a `menu` is supplied, so they're restated here alongside the admin
        // entry. "Admin" is `requiresAdmin`, so the shell shows it only for an
        // admin (`useAuthStore().isAdmin`); the admin API is gated server-side
        // regardless.
        menu: [
            // `libraryLinks` expands Browse into one nav link per library
            // (Movies, TV, Anime, …), fetched from /api/v1/libraries — so each
            // library is reachable straight from the nav, matching the
            // per-library Browse sections.
            { id: 'browse', label: 'Browse', to: '/app', libraryLinks: true },
            // `requiresLibraryType` hides each media-type entry unless a library
            // of that server `type` (singular DB ENUM value) exists — fail-closed
            // while the library list is still loading. Filtering lives in
            // @phlix/ui (S25).
            { id: 'music', label: 'Music', to: '/app/music', requiresLibraryType: 'music' },
            { id: 'books', label: 'Books', to: '/app/books', requiresLibraryType: 'book' },
            { id: 'audiobooks', label: 'Audiobooks', to: '/app/audiobooks', requiresLibraryType: 'audiobook' },
            { id: 'photos', label: 'Photos', to: '/app/photo/albums', requiresLibraryType: 'photo' },
            { id: 'search', label: 'Search', to: '/app/search' },
            { id: 'settings', label: 'Settings', to: '/app/settings' },
            { id: 'admin', label: 'Admin', to: '/app/admin/dashboard', requiresAdmin: true },
        ],
        extraRoutes: [
            // The redesigned Vue admin section (AdminLayout sidebar + the 16
            // ported pages) at /app/admin/*. Reachable via the gated "Admin"
            // nav entry.
            ...buildAdminRoutes(),
            {
                // Must carry the /app prefix like every other route — the
                // router's history base is '/', so the prefix lives in the path
                // itself.
                //
                // L-4 follow-up: ADMIN-ONLY. The page lists libraries with their
                // scan controls, and b3aece4e strips absolute-fs `paths` from
                // /api/v1/libraries for non-admins — the surface exists for the
                // operator, not members. `meta.requiresAdmin` is the exact key
                // ui's authGuard checks (to.meta?.requiresAdmin === true): a
                // logged-in non-admin is bounced to home, never rendered. Pinned
                // in tests/library-scan-route.test.ts.
                path: '/app/library/scan',
                name: 'library-scan',
                meta: { requiresAdmin: true },
                component: LibraryScanPage,
            },
            // Media reader/browser pages ported to Vue in @phlix/ui but
            // previously unrouted (unreachable). Names/paths are hard-coded
            // inside the page components, so they must match exactly. Every path
            // carries the /app prefix (the router history base is '/').
            { path: '/app/books', name: 'books', component: BooksPage },
            { path: '/app/books/:id', name: 'book-detail', component: BookDetailPage },
            { path: '/app/books/:id/read', name: 'book-reader', component: BookReaderPage },
            { path: '/app/audiobooks', name: 'audiobooks', component: AudiobooksPage },
            { path: '/app/audiobooks/:id', name: 'audiobook-detail', component: AudiobookDetailPage },
            { path: '/app/audiobooks/:id/play', name: 'audiobook-player', component: AudiobookPlayerPage },
            { path: '/app/photo/albums', name: 'photo-albums', component: PhotoAlbumsPage },
            { path: '/app/photo/album/:id', name: 'photo-album', component: PhotoAlbumPage },
            { path: '/app/photo/photo/:id', name: 'photo-view', component: PhotoViewPage },
            { path: '/app/photo/slideshow', name: 'photo-slideshow', component: PhotoSlideshowPage },
            { path: '/app/search', name: 'search', component: SearchPage },
            { path: '/app/music/artists', name: 'music-artists', component: MusicArtistsPage },
            { path: '/app/music/artist/:name', name: 'music-artist', component: MusicArtistPage, props: true },
            { path: '/app/music/album/:name', name: 'music-album', component: MusicAlbumPage, props: true },
            { path: '/app/music/tracks', name: 'music-tracks', component: MusicTracksPage },
            { path: '/app/music/player', name: 'music-player', component: MusicPlayerPage },
        ],
    });
    app.mount('#phlix-app');
}

void boot();
