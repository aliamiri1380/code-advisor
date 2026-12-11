import createServer from '@inertiajs/react/server';
import { renderToString } from 'preact-render-to-string';
import landingApp from './landing';

const renderPage = await landingApp;
createServer((page) => renderPage(page, renderToString), { host: '127.0.0.1', port: 13714 });
