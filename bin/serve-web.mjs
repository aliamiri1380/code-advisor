import { spawn } from 'node:child_process';

const processes = new Set();
let stopping = false;

function stop(status) {
    if (stopping) return;
    stopping = true;
    process.exitCode = status;
    for (const child of processes) child.kill('SIGTERM');
}

function start(name, executable, args) {
    const child = spawn(executable, args, { stdio: 'inherit' });
    processes.add(child);
    child.once('error', (error) => {
        processes.delete(child);
        console.error(`${name} could not start: ${error.message}`);
        stop(1);
    });
    child.once('exit', (status, signal) => {
        processes.delete(child);
        if (stopping) return;
        console.error(`${name} stopped (${signal ?? status}).`);
        stop(status || 1);
    });
}

process.once('SIGTERM', () => stop(0));
process.once('SIGINT', () => stop(0));

start('Inertia SSR', process.execPath, ['bootstrap/ssr/ssr.js']);
start('Laravel', 'php', [
    'artisan', 'serve', '--no-reload',
    `--host=${process.env.SERVER_HOST ?? '0.0.0.0'}`,
    `--port=${process.env.SERVER_PORT ?? '8000'}`,
]);
