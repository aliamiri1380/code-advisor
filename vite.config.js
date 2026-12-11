import { defineConfig } from 'vite';
import { fileURLToPath } from 'node:url';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
  plugins: [
    laravel({ input: ['resources/js/app.jsx', 'resources/js/landing.jsx'], ssr: 'resources/js/ssr.jsx', refresh: true }),
    tailwindcss(),
  ],
  resolve: {
    // HeroUI and React Aria consume React's API through the Preact runtime.
    alias: [
      { find: /^react$/, replacement: 'preact/compat' },
      { find: /^react-dom$/, replacement: fileURLToPath(new URL('./resources/js/react-dom-compat.js', import.meta.url)) },
      { find: /^react-dom\/client$/, replacement: 'preact/compat/client' },
      { find: /^react-dom\/test-utils$/, replacement: 'preact/test-utils' },
      { find: /^react\/jsx-runtime$/, replacement: 'preact/compat/jsx-runtime' },
      { find: /^react\/jsx-dev-runtime$/, replacement: 'preact/compat/jsx-dev-runtime' },
    ],
  },
  // Bundle the Inertia React adapter so it also uses the Preact aliases on Node.
  ssr: { noExternal: true },
  esbuild: { jsx: 'automatic', jsxImportSource: 'preact' },
});
