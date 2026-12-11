import { createInertiaApp } from '@inertiajs/react';
import '@fontsource-variable/inter';
import '@fontsource-variable/space-grotesk';
import '../css/landing.css';

const pages = import.meta.glob('./pages/*.jsx', { eager: true });

export default createInertiaApp({
    resolve: (name) => pages[`./pages/${name}.jsx`],
    progress: false,
});
