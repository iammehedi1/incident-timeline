import { defineConfig } from 'vite';

// Static walkthrough for GitHub Pages. Relative base so it works under /incident-timeline/.
// site-data/ is written by `php artisan incident:snapshot site-data` from the seeded SQLite app.
export default defineConfig({
    root: 'walkthrough',
    base: './',
    publicDir: '../site-data',
    build: { outDir: '../dist-pages', emptyOutDir: true },
    server: { host: '127.0.0.1', port: 10702 },
    preview: { host: '127.0.0.1', port: 10703 },
});
