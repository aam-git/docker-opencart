# OpenCart Docker Images

[![Docker](https://img.shields.io/badge/docker-%230db7ed.svg?style=for-the-badge&logo=docker&logoColor=white)](https://www.docker.com/)
[![GHCR](https://img.shields.io/badge/GHCR-aam--git%2Fdocker--opencart-blue?style=for-the-badge&logo=github)](https://github.com/aam-git/docker-opencart/pkgs/container/docker-opencart)
[![MySQL](https://img.shields.io/badge/MySQL-8.0-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](https://mysql.com/)
[![License: MIT](https://img.shields.io/badge/License-MIT-green?style=for-the-badge)](https://opensource.org/licenses/MIT)

Production-ready, automated Docker images for [OpenCart](https://www.opencart.com/) **3.0.x**, **4.0.x**, and **4.1.x**, built and signed via GitHub Actions and published to GitHub Container Registry (`ghcr.io/aam-git/docker-opencart`).

This `main` branch is the repository overview and starter compose hub. Each OpenCart version lives in its own dedicated branch and publishes its own image tag — `latest` always mirrors the newest OpenCart release (`4.1.0.4`).

---

## 📦 Supported Tags & Branches

Every active branch builds `ghcr.io/aam-git/docker-opencart:<tag>` for `linux/amd64` with provenance, SBOM, and `cosign` signatures.

### OpenCart 4.1.x (Current Generation)

| Image Tag / Branch | OpenCart | PHP Base | Notes |
|---|---|---|---|
| [`latest`](https://github.com/aam-git/docker-opencart/tree/latest) | `4.1.0.4` | `php:8.4-apache` | Tracks the newest OpenCart release (clone of `4.1.0.4`) |
| [`4.1.0.4`](https://github.com/aam-git/docker-opencart/tree/4.1.0.4) | `4.1.0.4` | `php:8.4-apache` | Multi-language CLI install (`OPENCART_LANGUAGE`), OCMod OPcache reset, 4.x in-place upgrades |
| [`4.1.0.3`](https://github.com/aam-git/docker-opencart/tree/4.1.0.3) | `4.1.0.3` | `php:8.4-apache` | Multi-language CLI install, OCMod OPcache reset |
| [`4.1.0.2`](https://github.com/aam-git/docker-opencart/tree/4.1.0.2) | `4.1.0.2` | `php:8.4-apache` | Multi-language CLI install, OCMod OPcache reset |
| [`4.1.0.1`](https://github.com/aam-git/docker-opencart/tree/4.1.0.1) | `4.1.0.1` | `php:8.4-apache` | Multi-language CLI install, OCMod OPcache reset |
| [`4.1.0.0`](https://github.com/aam-git/docker-opencart/tree/4.1.0.0) | `4.1.0.0` | `php:8.4-apache` | First 4.1 release; multi-language CLI install, OCMod OPcache reset |

### OpenCart 4.0.x

| Image Tag / Branch | OpenCart | PHP Base | Notes |
|---|---|---|---|
| [`4.0.2.3`](https://github.com/aam-git/docker-opencart/tree/4.0.2.3) | `4.0.2.3` | `php:8.3-apache` | Automated CLI install & 4.x in-place upgrades |
| [`4.0.2.2`](https://github.com/aam-git/docker-opencart/tree/4.0.2.2) | `4.0.2.2` | `php:8.3-apache` | Automated CLI install & 4.x in-place upgrades |
| [`4.0.2.1`](https://github.com/aam-git/docker-opencart/tree/4.0.2.1) | `4.0.2.1` | `php:8.3-apache` | Automated CLI install & 4.x in-place upgrades |
| [`4.0.2.0`](https://github.com/aam-git/docker-opencart/tree/4.0.2.0) | `4.0.2.0` | `php:8.3-apache` | Automated CLI install & 4.x in-place upgrades |
| [`4.0.1.1`](https://github.com/aam-git/docker-opencart/tree/4.0.1.1) | `4.0.1.1` | `php:8.3-apache` | Automated CLI install (PHP 8.3 error handler & `$errcontext` compatibility, SMTP MIME blank-line fix) |
| [`4.0.1.0`](https://github.com/aam-git/docker-opencart/tree/4.0.1.0) | `4.0.1.0` | `php:8.3-apache` | Automated CLI install (PHP 8.3 compatibility + patched upstream CLI bootstrap, schema query, and SMTP MIME blank-line fix) |
| [`4.0.0.0`](https://github.com/aam-git/docker-opencart/tree/4.0.0.0) | `4.0.0.0` | `php:8.3-apache` | Automated CLI install (PHP 8.3 compatibility + patched upstream CLI bootstrap, config defines, and SMTP MIME blank-line fix) |

### OpenCart 3.0.x (PHP 8 Series)

| Image Tag / Branch | OpenCart | PHP Base | Notes |
|---|---|---|---|
| [`3.0.5.1`](https://github.com/aam-git/docker-opencart/tree/3.0.5.1) | `3.0.5.1` | `php:8.4-apache` | Latest 3.x; `utf8mb4` DB driver fix, generic `opencart-php8-repair` + opt-in `AAM-php8-repair` OCMods, in-place upgrades from `3.0.3.x`/`3.0.4.x` |
| [`3.0.5.0`](https://github.com/aam-git/docker-opencart/tree/3.0.5.0) | `3.0.5.0` | `php:8.4-apache` | `utf8mb4` DB driver fix, `opencart-php8-repair` + opt-in `AAM-php8-repair` OCMods, in-place 3.x upgrades |
| [`3.0.4.1`](https://github.com/aam-git/docker-opencart/tree/3.0.4.1) | `3.0.4.1` | `php:8.4-apache` | Modernized onto the `3.0.5.1` entrypoint & maintenance architecture (`opencart-php8-repair` + opt-in `AAM-php8-repair` OCMods) |
| [`3.0.4.0`](https://github.com/aam-git/docker-opencart/tree/3.0.4.0) | `3.0.4.0` | `php:8.4-apache` | `opencart-php8-repair` + opt-in `AAM-php8-repair` OCMods, in-place 3.x upgrades |
| [`3.0.3.9`](https://github.com/aam-git/docker-opencart/tree/3.0.3.9) | `3.0.3.9` | `php:8.4-apache` | `opencart-php8-repair` + opt-in `AAM-php8-repair` OCMods, in-place 3.x upgrades |
| [`3.0.3.8`](https://github.com/aam-git/docker-opencart/tree/3.0.3.8) | `3.0.3.8` | `php:8.4-apache` | Modernized onto `3.0.5.1` architecture (`opencart-php8-repair` + opt-in `AAM-php8-repair` OCMods, PHP 8.4 compatibility) |
| [`3.0.3.6`](https://github.com/aam-git/docker-opencart/tree/3.0.3.6) | `3.0.3.6` | `php:8.4-apache` | Modernized onto `3.0.5.1` architecture (`opencart-php8-repair` + opt-in `AAM-php8-repair` OCMods, MySQL 8 `MYSQL40` & PHP 8.4 fixes) |

### Legacy Branches

- [`testing`](https://github.com/aam-git/docker-opencart/tree/testing) — Legacy staging branch

---

## ✨ Key Features (Across All Active Branches)

- **🚀 Automated CLI or Web Installation** — Supply `DB_*` and `OPENCART_*` variables for zero-touch CLI installation; leave them unset to use OpenCart's web installer.
- **🔐 Custom Admin Directory (`OPENCART_ADMIN_DIR`)** — Optional environment variable that renames `admin/` after installation, updates admin `config.php`, and preserves the renamed directory across restarts and upgrades.
- **🔄 In-Place Upgrades** — Change the image tag within your major series (`3.0.x → 3.0.5.1` or `4.x → 4.1.0.4`) to update core files, dump a pre-upgrade SQL backup, run database migrations once under a MySQL lock, and preserve `config.php`, `image/`, storage data, and extensions.
- **🛡️ Production Security** — Enforces strong passwords on new CLI installs, removes `install/` after completion, blocks HTTP access to `config.php` and `system/storage`, and verifies downloaded OpenCart archives by MD5 at build time.
- **☁️ Cloudflare / Reverse Proxy Ready** — Apache enables `mod_remoteip` and trusts `CF-Connecting-IP` from private networks (`10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `127.0.0.1`) so OpenCart logs real visitor IPs behind Traefik or another reverse proxy.
- **⚡ OPcache & PHP Tuning** — Applies `PHP_MEMORY_LIMIT`, `PHP_MAX_EXECUTION_TIME`, upload limits, timezone, and timestamp-validated OPcache on every startup (with automatic OPcache reset when refreshing/clearing OCMod modifications on `3.0.x` and `4.1.x`).

---

## 🚀 Quick Start

```bash
# Download the starter compose and environment files
curl -sSL https://raw.githubusercontent.com/aam-git/docker-opencart/main/docker-compose.yml > docker-compose.yml
curl -sSL https://raw.githubusercontent.com/aam-git/docker-opencart/main/.env.example > .env

# Edit .env to choose your image tag, passwords, email, and optional admin dir
nano .env

# Start OpenCart and MySQL
docker compose up -d
```

- Storefront: `http://localhost`
- Admin: `http://localhost/admin` (or `http://localhost/<OPENCART_ADMIN_DIR>` if set)

To pin a specific version, set `OPENCART_IMAGE` in `.env`:

```bash
# Track the newest OpenCart 4 release
OPENCART_IMAGE=ghcr.io/aam-git/docker-opencart:latest

# Or pin an exact release
OPENCART_IMAGE=ghcr.io/aam-git/docker-opencart:4.1.0.4
OPENCART_IMAGE=ghcr.io/aam-git/docker-opencart:3.0.5.1
```

---

## ⚙️ Environment Variables

An existing configured shop reads its database settings directly from `/var/www/html/config.php` and only needs `PHP_*` / `TZ` (and optionally `OPENCART_ADMIN_DIR` if you want to rename its admin folder).

### Container & Database

| Variable | Description | Default |
|---|---|---|
| `OPENCART_IMAGE` | Image tag to run | `ghcr.io/aam-git/docker-opencart:latest` |
| `MYSQL_IMAGE` | Database image (`percona:8` is supported) | `mysql:8.0` |
| `HTTP_PORT` | Host port mapped to container port 80 | `80` |
| `MYSQL_PORT` | Host port mapped to MySQL on `127.0.0.1` | `3306` |
| `DB_HOSTNAME` | Database hostname (compose service name) | `mysql` |
| `DB_PORT` | Database port | `3306` |
| `DB_DATABASE` | Database name | `opencart` |
| `DB_USERNAME` | Database username | `root` |
| `DB_PASSWORD` | Database password (min 8 characters on new CLI install) | `please_change_this_password` |
| `DB_DRIVER` | Database driver (`mysqli` or `pdo`) | `mysqli` |
| `DB_PREFIX` | Table prefix | `oc_` |

### Store & Admin (New CLI Install)

| Variable | Description | Default |
|---|---|---|
| `OPENCART_USERNAME` | Admin username | `admin` |
| `OPENCART_PASSWORD` | Admin password (min 8 chars on 3.x; **8–20 chars** on 4.x) | `change_this_password` |
| `OPENCART_EMAIL` | Admin email address | `admin@example.com` |
| `OPENCART_SITE_URL` | Public store URL written into `config.php` | `http://localhost` |
| `OPENCART_ADMIN_DIR` | Optional custom admin directory name (`A-Za-z0-9_-`); moves `admin/` and updates admin `config.php` | unset (`admin`) |
| `OPENCART_LANGUAGE` | Initial install language on **4.1.x** (`en-gb`, `fr-fr`) | `en-gb` |
| `OPENCART_FIRSTNAME` | Optional admin first name | unset |
| `OPENCART_LASTNAME` | Optional admin last name | unset |
| `OPENCART_SITE_NAME` | Optional store name and meta title | unset |

### PHP Runtime (Applied on Every Start)

| Variable | Description | Default |
|---|---|---|
| `PHP_MEMORY_LIMIT` | PHP memory limit (e.g. `256M`, `2G`) | `256M` |
| `PHP_MAX_EXECUTION_TIME` | Max execution time in seconds | `300` |
| `PHP_MAX_INPUT_VARS` | Max input variables per request | `5000` |
| `PHP_UPLOAD_MAX_FILESIZE` | Max upload size | `64M` |
| `PHP_POST_MAX_SIZE` | Max POST body size | `64M` |
| `PHP_DISPLAY_ERRORS` | Display PHP errors in HTTP responses (`Off` recommended in production) | `Off` |
| `PHP_SESSION_GC_MAXLIFETIME` | Session garbage-collection lifetime in seconds (24 hours) | `86400` |
| `PHP_SESSION_COOKIE_LIFETIME` | Session cookie lifetime in seconds (`0` = browser session) | `0` |
| `PHP_SESSION_GC_PROBABILITY` | Session GC probability numerator | `1` |
| `PHP_SESSION_GC_DIVISOR` | Session GC probability denominator | `1000` |
| `OPENCART_SKIP_CHOWN` | Set to `1` to skip startup ownership checks on large volumes | `0` |
| `OPENCART_PHP8_REPAIR` | **3.0.x only**: generic OpenCart 3 PHP 8 repair OCMod (new installs: installed by default unless `0`; existing stores: set `1` to install/update, unset/`0` leaves `oc_modification` untouched) | `1` (new) / `0` (existing) |
| `OPENCART_AAM_PHP8_REPAIR` | **3.0.x only**: AAM Services extension PHP 8 repair OCMod (set `1` to install/update; unset/`0` leaves existing stores untouched) | `0` |
| `TZ` | PHP timezone | `UTC` |

---

## 🔄 Upgrading an Existing Store

> [!IMPORTANT]
> Always take your own database backup before upgrading. Stay within your major OpenCart series (**3.0.x → 3.0.5.1** or **4.x → 4.1.0.4**) — do not point an existing OpenCart 3.x volume/database directly at an OpenCart 4.x image, and do not mount a MySQL 8.0 data directory onto MySQL 9.

To upgrade an existing stack:

1. Keep your `/var/www` volume, database service, reverse proxy, and `PHP_MEMORY_LIMIT` as they are.
2. Change `OPENCART_IMAGE` to the target tag (for example `ghcr.io/aam-git/docker-opencart:3.0.5.1` or `ghcr.io/aam-git/docker-opencart:4.1.0.4`).
3. Restart the container (`docker compose up -d`).

On first boot the container automatically:
- Syncs the new release's core files into `/var/www/html` (and your renamed admin directory, if any), preserving `config.php`, admin `config.php`, `image/`, storage data, and third-party extensions (`extension/` on 4.x, vQmod/extensions on 3.x).
- Writes a pre-upgrade SQL dump to `<storage>/backup/`.
- Pauses enabled OCMod modifications, runs the version's database upgrade steps once under a MySQL lock, clears compiled caches, restores modifications, and removes `install/`.
- On `3.0.x`, leaves existing `oc_modification` records untouched by default (set `OPENCART_PHP8_REPAIR=1` or `OPENCART_AAM_PHP8_REPAIR=1` to install/update the split PHP 8 repair OCMods; new CLI installs always include `opencart-php8-repair` by default).

If any upgrade step fails, `config.php` is restored, `install/` is kept for inspection, and the container exits with a detailed error in `docker compose logs opencart`.

---

## 🏗️ Repository & Publishing Model

- **`main`** *(default branch)* — Multi-version overview, documentation, and starter compose files. Does not trigger image builds.
- **`latest`** — Always mirrors the newest OpenCart release (`4.1.0.4`) and publishes `ghcr.io/aam-git/docker-opencart:latest`.
- **`<version>` branches** (e.g. `4.1.0.4`, `4.0.2.3`, `3.0.5.1`) — Self-contained `Dockerfile`, `entrypoint.sh`, `opencart-maint.php`, and `.github/workflows/docker-publish.yml` that build and sign `ghcr.io/aam-git/docker-opencart:<version>` on push or manual `workflow_dispatch`.

---

## 🔗 Links

- [OpenCart](https://www.opencart.com/)
- [GitHub Container Registry Packages](https://github.com/aam-git/docker-opencart/pkgs/container/docker-opencart)
- [Docker Hub](https://hub.docker.com/r/aamservices/opencart)
