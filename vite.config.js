import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [laravel({ input: ['resources/css/app.css', 'resources/ts/app.ts'], refresh: true })],
    server: { host: '127.0.0.1', port: 10701, watch: { ignored: ['**/storage/framework/views/**'] } },
});
