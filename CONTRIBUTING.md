# Contributing to CodeAdvisor

Thanks for helping improve CodeAdvisor. Bug reports, documentation fixes, scanner and provider improvements, and focused pull requests are welcome.

## Before you start

- For bugs and feature ideas, open an issue using the templates so the problem and expected behavior are clear.
- For security vulnerabilities, **do not open a public issue**. Follow [SECURITY.md](SECURITY.md).
- For larger changes, describe the approach in an issue first so we can agree on scope before you spend time implementing it.

## Development setup

CodeAdvisor is a Laravel 13 application with a Preact/HeroUI frontend and a shared PHP review engine in `packages/review`.

Requirements:

- PHP 8.3+ with Laravel's standard extensions plus `pcntl`, `mbstring`, cURL, and PDO SQLite or PostgreSQL
- Composer 2
- Node.js 22.12+
- Git 2.41+ with HTTPS support

```sh
composer install
npm ci
npm run build
cp .env.example .env
touch database/database.sqlite
php artisan key:generate
php artisan migrate
php artisan serve
```

Docker Compose is the fastest way to try the full stack:

```sh
docker compose up -d --build
```

See the [README](README.md) for Docker self-hosting, scanner setup, GitLab configuration, CLI usage, and the MCP/API surface.

## Running checks

Run the same checks as CI before opening a pull request:

```sh
composer test
npm run build
node tests/Unit/react-dom-compat.test.js
python3 -m unittest discover -s benchmarks
```

- PHP code follows PSR-12 and existing Laravel conventions in `app/`, `packages/review/src/`, and `tests/`.
- Frontend code uses Preact and HeroUI v3. Match the surrounding component and styling patterns in `resources/js` and `resources/css`.
- Behavior changes need tests. Fix a bug with a regression test; add a feature with feature or unit coverage as appropriate.
- Never commit real API keys, GitLab tokens, `.env` files, or generated runtime keys. Use fixtures such as those in `tests/Support/`.
- Update `README.md`, `ARCHITECTURE.md`, or `CHANGELOG.md` when behavior, configuration, or setup changes.

## Pull requests

1. Fork the repository and create a branch from `main`.
2. Keep the change focused and avoid unrelated refactors.
3. Add or update tests and documentation.
4. Make sure all checks above pass.
5. Open a pull request using the template and explain the problem, the approach, and how you tested it.

Maintainers may ask for changes or close stale pull requests. By contributing, you agree that your contributions are licensed under the [MIT License](LICENSE) and that you will follow the [Code of Conduct](CODE_OF_CONDUCT.md).
