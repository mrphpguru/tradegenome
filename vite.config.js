import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/css/lab.css', 'resources/js/lab.js', 'resources/js/lab-story.js', 'resources/js/builder-payoff.js', 'resources/js/test-wait.js', 'resources/js/strategy-search.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
