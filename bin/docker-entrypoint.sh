#!/bin/sh
set -eu

cd /app

# The app, worker, and scheduler share the storage volume, so these directories
# must exist even on a brand-new named volume.
mkdir -p \
    bootstrap/cache \
    storage/app/gitlab \
    storage/app/home \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs

# Generate one persistent application key per deployment when APP_KEY is not
# supplied. All services read the same file from the shared storage volume.
if [ -z "${APP_KEY:-}" ]; then
    key_file="${CODEADVISOR_APP_KEY_FILE:-/app/storage/app/app-key}"
    if [ ! -s "$key_file" ]; then
        umask 077
        key_file_tmp="${key_file}.tmp.$$"
        php artisan key:generate --show > "$key_file_tmp"
        mv "$key_file_tmp" "$key_file"
    fi
    APP_KEY="$(cat "$key_file")"
    export APP_KEY
fi

exec "$@"
