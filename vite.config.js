import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';
import path from 'path';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/css/battlefield-hud.css', 'resources/css/fighter-sheet.css', 'resources/js/app.js', 'resources/js/ide-bridge.js'],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                    subsets: ['latin', 'latin-ext'],
                }),
                bunny('Press Start 2P', {
                    weights: [400],
                    subsets: ['latin', 'latin-ext', 'cyrillic', 'cyrillic-ext', 'greek'],
                }),
            ],
        }),
        tailwindcss(),
    ],
    resolve: {
        alias: {
            '@battlefield': path.resolve(__dirname, 'resources/js/battlefield'),
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
