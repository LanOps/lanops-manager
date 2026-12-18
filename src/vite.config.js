import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
// import react from '@vitejs/plugin-react';
// import vue from '@vitejs/plugin-vue';

export default defineConfig({
    build: {
        // The admin rich text editor (Jodit, ~760 kB) is one lazy chunk, only fetched on editor pages
        chunkSizeWarningLimit: 800,
    },
    css: {
        preprocessorOptions: {
            scss: {
                // Bootstrap 5 still uses @import and the old global Sass functions;
                // hide those warnings until Bootstrap moves to the Sass module system
                quietDeps: true,
                silenceDeprecations: ['import', 'global-builtin', 'color-functions', 'if-function', 'slash-div'],
            },
        },
    },
    plugins: [
        laravel([
            'resources/assets/sass/app.scss',
            'resources/assets/sass/admin.scss',
            'resources/js/admin.js',
            'resources/js/app.js',
        ]),
        // react(),
        // vue({
        //     template: {
        //         transformAssetUrls: {
        //             base: null,
        //             includeAbsolute: false,
        //         },
        //     },
        // }),
    ],
});