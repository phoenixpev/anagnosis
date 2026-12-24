# Build from repository root context so workspace and path repositories resolve:
#   docker build -f demo/Dockerfile -t anagnosis-demo:local .
# Note: Pin base images to immutable sha256 digests in production/CI registries.

FROM composer:2 AS composer-bin

FROM node:22-bookworm-slim AS node-base
RUN npm install -g pnpm@12.30.1

FROM node-base AS frontend-build
WORKDIR /workspace

COPY package.json pnpm-lock.yaml pnpm-workspace.yaml vite.config.ts tsconfig.json ./
COPY resources ./resources
COPY demo/package.json demo/vite.config.ts demo/tsconfig.json ./demo/
COPY demo/resources ./demo/resources
COPY demo/public ./demo/public

RUN pnpm install --frozen-lockfile \
    && pnpm run build \
    && pnpm --dir demo run build

FROM php:8.4-cli-bookworm AS runtime

ENV DEBIAN_FRONTEND=noninteractive \
    OMP_THREAD_LIMIT=1 \
    COMPOSER_ALLOW_SUPERUSER=1 \
    APP_ENV=local

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        unzip \
        tesseract-ocr \
        tesseract-ocr-eng \
        tesseract-ocr-deu \
        tesseract-ocr-fra \
        tesseract-ocr-spa \
        poppler-utils \
        ghostscript \
        imagemagick \
        zbar-tools \
        libmagickwand-dev \
        libicu-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libwebp-dev \
        libzip-dev \
        libsqlite3-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd intl exif pdo_sqlite zip bcmath \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && rm -rf /tmp/pear /var/lib/apt/lists/*

# Harden ImageMagick policy.xml: disable unsafe coders/delegates and cap resources.
RUN set -eux; \
    policy_found=0; \
    for policy in /etc/ImageMagick-6/policy.xml /etc/ImageMagick-7/policy.xml; do \
        if [ -f "$policy" ]; then \
            policy_found=1; \
            sed -i '/<\/policymap>/i \
  <!-- Anagnosis hardened ImageMagick policy -->\n\
  <policy domain="resource" name="memory" value="256MiB"/>\n\
  <policy domain="resource" name="map" value="512MiB"/>\n\
  <policy domain="resource" name="area" value="128MP"/>\n\
  <policy domain="resource" name="disk" value="1GiB"/>\n\
  <policy domain="resource" name="width" value="16KP"/>\n\
  <policy domain="resource" name="height" value="16KP"/>\n\
  <policy domain="resource" name="thread" value="2"/>\n\
  <policy domain="resource" name="time" value="60"/>\n\
  <policy domain="path" rights="none" pattern="@*"/>\n\
  <policy domain="delegate" rights="none" pattern="*"/>\n\
  <policy domain="coder" rights="none" pattern="{PDF,PS,PS2,PS3,EPS,XPS,MVG,SVG,MSVG,MSL,RSVG,URL,HTTP,HTTPS,FTP,LABEL,CAPTION,TEXT,SHOW,WIN,PLT,EPHEMERAL}"/>' "$policy"; \
            grep -q 'Anagnosis hardened ImageMagick policy' "$policy"; \
        fi; \
    done; \
    test "$policy_found" -eq 1

COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
COPY --from=node-base /usr/local/bin/node /usr/local/bin/node
COPY --from=node-base /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -sf /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -sf /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && npm install -g pnpm@12.30.1 \
    && npm cache clean --force

RUN groupadd --gid 1000 appuser \
    && useradd --uid 1000 --gid 1000 --create-home --shell /bin/bash appuser

WORKDIR /var/www/html

COPY --chown=appuser:appuser composer.json composer.lock ./
COPY --chown=appuser:appuser config ./config
COPY --chown=appuser:appuser database ./database
COPY --chown=appuser:appuser resources ./resources
COPY --chown=appuser:appuser routes ./routes
COPY --chown=appuser:appuser src ./src
COPY --chown=appuser:appuser stubs ./stubs
COPY --chown=appuser:appuser demo ./demo
COPY --from=frontend-build --chown=appuser:appuser /workspace/dist ./dist
COPY --from=frontend-build --chown=appuser:appuser /workspace/demo/public/build ./demo/public/build

RUN mkdir -p \
        demo/bootstrap/cache \
        demo/database \
        demo/storage/app/ocr-scratch \
        demo/storage/framework/cache \
        demo/storage/framework/sessions \
        demo/storage/framework/views \
        demo/storage/logs \
        demo/storage/samples \
    && chown -R appuser:appuser demo/bootstrap/cache demo/database demo/storage

ENV COMPOSER_ALLOW_SUPERUSER=0
USER appuser

# Install demo dependencies without running scripts in case .env/database are mounted at runtime.
RUN composer --working-dir=demo install --no-dev --no-interaction --prefer-dist --no-scripts --optimize-autoloader

EXPOSE 8000

HEALTHCHECK --interval=15s --timeout=5s --start-period=20s --retries=3 \
    CMD php -r "exit(@file_get_contents('http://127.0.0.1:8000/') === false ? 1 : 0);"

# First run: copy demo/.env.example -> demo/.env, run key:generate, migrate --seed, demo:generate-samples.
CMD ["php", "demo/artisan", "serve", "--host=0.0.0.0", "--port=8000"]
