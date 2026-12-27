# Build the Preact/HeroUI client assets and the Inertia SSR bundle.
FROM node:26-bookworm-slim@sha256:91800df00693b328158b9ed5ed77eb28d63afdba500fed37789eed57dc17e214 AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
RUN npm run build

# Runtime image: PHP 8.3, Node for SSR, Git 2.41+, and every supported scanner.
FROM php:8.3-cli-trixie@sha256:19b402dd653a148ab6f93d2d7e001d17dab084563d6236c357539e105947e6be AS runtime

ARG TARGETARCH
ARG GITLEAKS_VERSION=8.30.1
ARG OSV_SCANNER_VERSION=2.8.0
ARG TRIVY_VERSION=0.77.0
ARG SEMGREP_VERSION=1.190.0
ARG CHECKOV_VERSION=3.4.15
ARG TRIVY_DB_REPOSITORY=ghcr.io/aquasecurity/trivy-db
ARG TRIVY_PRECACHE=true

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1 \
    HOME=/app/storage/app/home \
    TRIVY_CACHE_DIR=/var/cache/trivy \
    SERVER_HOST=0.0.0.0 \
    SERVER_PORT=8000

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        libpq-dev \
        libstdc++6 \
        python3 \
        python3-venv \
        unzip \
    && docker-php-ext-install -j"$(nproc)" pcntl pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

# Install the external scanner binaries and verify each download against its
# published SHA-256 checksums. TARGETARCH is supplied by BuildKit for both
# linux/amd64 and linux/arm64 builds.
RUN set -eux; \
    case "$TARGETARCH" in \
        amd64) gitleaks_arch=x64; osv_arch=amd64; trivy_arch=64bit ;; \
        arm64) gitleaks_arch=arm64; osv_arch=arm64; trivy_arch=ARM64 ;; \
        *) echo "Unsupported architecture: $TARGETARCH" >&2; exit 1 ;; \
    esac; \
    tmp="$(mktemp -d)"; \
    trap 'rm -rf "$tmp"' EXIT; \
    gitleaks_file="gitleaks_${GITLEAKS_VERSION}_linux_${gitleaks_arch}.tar.gz"; \
    curl -fsSL "https://github.com/gitleaks/gitleaks/releases/download/v${GITLEAKS_VERSION}/gitleaks_${GITLEAKS_VERSION}_checksums.txt" \
        -o "$tmp/gitleaks.sum"; \
    curl -fsSL "https://github.com/gitleaks/gitleaks/releases/download/v${GITLEAKS_VERSION}/${gitleaks_file}" \
        -o "$tmp/${gitleaks_file}"; \
    (cd "$tmp" && grep "  ${gitleaks_file}$" gitleaks.sum | sha256sum -c -); \
    tar -xzf "$tmp/${gitleaks_file}" -C /usr/local/bin gitleaks; \
    osv_file="osv-scanner_linux_${osv_arch}"; \
    curl -fsSL "https://github.com/google/osv-scanner/releases/download/v${OSV_SCANNER_VERSION}/osv-scanner_SHA256SUMS" \
        -o "$tmp/osv.sum"; \
    curl -fsSL "https://github.com/google/osv-scanner/releases/download/v${OSV_SCANNER_VERSION}/${osv_file}" \
        -o "$tmp/${osv_file}"; \
    (cd "$tmp" && grep "  ${osv_file}$" osv.sum | sha256sum -c -); \
    install -m 0755 "$tmp/${osv_file}" /usr/local/bin/osv-scanner; \
    trivy_file="trivy_${TRIVY_VERSION}_Linux-${trivy_arch}.tar.gz"; \
    curl -fsSL "https://github.com/aquasecurity/trivy/releases/download/v${TRIVY_VERSION}/trivy_${TRIVY_VERSION}_checksums.txt" \
        -o "$tmp/trivy.sum"; \
    curl -fsSL "https://github.com/aquasecurity/trivy/releases/download/v${TRIVY_VERSION}/${trivy_file}" \
        -o "$tmp/${trivy_file}"; \
    (cd "$tmp" && grep "  ${trivy_file}$" trivy.sum | sed "s|  .*|  ${trivy_file}|" | sha256sum -c -); \
    tar -xzf "$tmp/${trivy_file}" -C /usr/local/bin trivy; \
    chmod +x /usr/local/bin/gitleaks /usr/local/bin/trivy

# Semgrep and Checkov live in an isolated Python environment. The package
# cache is mounted so a retry after a dropped connection reuses downloads, and
# each install retries in-process to survive flaky registry connections.
ARG PIP_INDEX_URL=https://pypi.org/simple
ENV PIP_DISABLE_PIP_VERSION_CHECK=1 \
    PIP_DEFAULT_TIMEOUT=300
RUN python3 -m venv /opt/codeadvisor-scanners
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked \
    set -eux; \
    for attempt in 1 2 3 4 5; do \
        if /opt/codeadvisor-scanners/bin/pip install \
                --cache-dir=/root/.cache/pip \
                --retries 15 \
                --resume-retries 20 \
                "checkov==${CHECKOV_VERSION}"; then break; fi; \
        if [ "$attempt" = 5 ]; then exit 1; fi; \
        sleep $((attempt * 5)); \
    done; \
    ln -s /opt/codeadvisor-scanners/bin/checkov /usr/local/bin/checkov
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked \
    set -eux; \
    for attempt in 1 2 3 4 5; do \
        if /opt/codeadvisor-scanners/bin/pip install \
                --cache-dir=/root/.cache/pip \
                --retries 15 \
                --resume-retries 20 \
                "semgrep==${SEMGREP_VERSION}"; then break; fi; \
        if [ "$attempt" = 5 ]; then exit 1; fi; \
        sleep $((attempt * 5)); \
    done; \
    ln -s /opt/codeadvisor-scanners/bin/semgrep /usr/local/bin/semgrep

# Pre-cache the Trivy vulnerability database so the first scan does not spend
# its time limit downloading it. Set TRIVY_PRECACHE=false to skip this step.
# The database is downloaded into a persistent build cache and retried with a
# longer timeout so slow or interrupted builds can resume.
RUN --mount=type=cache,target=/tmp/trivy-cache,sharing=locked \
    set -eux; \
    mkdir -p /var/cache/trivy; \
    if [ "$TRIVY_PRECACHE" = "true" ]; then \
        for attempt in 1 2 3; do \
            if trivy image --download-db-only --timeout 60m \
                    --cache-dir /tmp/trivy-cache \
                    --db-repository "$TRIVY_DB_REPOSITORY"; then \
                cp -a /tmp/trivy-cache/. /var/cache/trivy/; \
                break; \
            fi; \
            if [ "$attempt" = 3 ]; then exit 1; fi; \
            sleep 5; \
        done; \
    fi; \
    chown -R www-data:www-data /var/cache/trivy

WORKDIR /app

COPY --from=assets /usr/local/bin/node /usr/local/bin/node
COPY composer.json composer.lock ./
RUN curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php \
    && curl -fsSL https://composer.github.io/installer.sig -o /tmp/composer-setup.sig \
    && php -r "if (hash_file('sha384', '/tmp/composer-setup.php') !== trim(file_get_contents('/tmp/composer-setup.sig'))) { fwrite(STDERR, 'Invalid Composer installer signature'.PHP_EOL); exit(1); }" \
    && php /tmp/composer-setup.php --2 --install-dir=/usr/local/bin --filename=composer \
    && rm -f /tmp/composer-setup.php /tmp/composer-setup.sig \
    && composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts --no-autoloader

COPY . .
COPY --from=assets /app/public/build ./public/build
COPY --from=assets /app/bootstrap/ssr ./bootstrap/ssr

RUN mkdir -p \
        bootstrap/cache \
        storage/app/gitlab \
        storage/app/home \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
    && composer dump-autoload --no-dev --optimize \
    && chown -R www-data:www-data bootstrap/cache storage \
    && chmod +x bin/docker-entrypoint.sh \
    && echo 'expose_php=Off' > /usr/local/etc/php/conf.d/zz-codeadvisor.ini

USER www-data
EXPOSE 8000

ENTRYPOINT ["/app/bin/docker-entrypoint.sh"]
CMD ["node", "bin/serve-web.mjs"]
