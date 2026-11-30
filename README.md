# OpenCart Docker Container

[![Docker](https://img.shields.io/badge/docker-%230db7ed.svg?style=for-the-badge&logo=docker&logoColor=white)](https://www.docker.com/)
[![OpenCart](https://img.shields.io/badge/OpenCart-4.1.0.0-blue?style=for-the-badge)](https://www.opencart.com/)
[![PHP](https://img.shields.io/badge/PHP-8.4--apache-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net/)
[![MySQL](https://img.shields.io/badge/MySQL-8.0-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](https://mysql.com/)

A production-ready, fully automated Docker setup for the [OpenCart](https://www.opencart.com/) e-commerce platform. It installs a new OpenCart 4.1.0.0 shop on first start, and upgrades an existing OpenCart 4.x shop in place when you change the image tag. Your compose file, configuration, extensions, and uploaded files stay in place.

The image is published as `ghcr.io/aam-git/docker-opencart:4.1.0.0`. This branch is pinned to `4.1.0.0`; use the `latest` branch if you want to track the newest OpenCart 4 release.

## ✨ Features

- **🚀 Fully Automated Installation** - Zero manual configuration required
- **🔒 Security-First Design** - Enforced password validation and secure defaults
- **🐳 Multi-Container Architecture** - Separate database and application containers
- **⚙️ Comprehensive Configuration** - 15+ environment variables for complete customisation
- **🌍 Multi-Language Support** - Select the initial install language via `OPENCART_LANGUAGE` (`en-gb`, `fr-fr`)
- **🏪 Multi-Store Ready** - Configurable table prefixes for multiple stores
- **🔄 In-Place Upgrades** - Upgrades existing OpenCart 4.x stores automatically on tag change
- **🛡️ Production Ready** - Optimised for both development and production environments
- **💾 Persistent Data** - Docker volumes ensure data persistence across container restarts
- **🔧 Flexible Database Options** - Support for MySQL, Percona, and MariaDB with multiple drivers

## 🚀 Quick Start

Get your OpenCart store running in under 2 minutes:

```bash
# Download configuration files
curl -sSL https://raw.githubusercontent.com/aam-git/docker-opencart/4.1.0.0/docker-compose.yml > docker-compose.yml
curl -sSL https://raw.githubusercontent.com/aam-git/docker-opencart/4.1.0.0/.env.example > .env

# Configure your environment (edit passwords, email, etc.)
nano .env

# Deploy your store
docker compose up -d
```

The store is then at [http://localhost](http://localhost). The admin is at [http://localhost/admin](http://localhost/admin).

The sample compose file names the database service `mysql`, mounts the shop at `/var/www`, and uses MySQL 8.0. Set `MYSQL_IMAGE=percona:8` when you want Percona instead. MySQL is published on `127.0.0.1` only.

With the admin username, password, email, and the `DB_*` variables set, the container installs the shop for you. Without those variables it leaves the web installer in place.

## Upgrade an existing shop

Keep the compose file you already run. Change only the OpenCart image to `ghcr.io/aam-git/docker-opencart:4.1.0.0`.

Leave these as they are:

- The app volume, mounted at `/var/www`
- The database service. The hostname is read from `config.php`, so `mysql` and `database` both work
- Traefik, or whichever proxy terminates TLS and routes to port 80
- `PHP_MEMORY_LIMIT`, including a value such as `2G`

On the first start the container:

1. Copies the 4.1.0.0 core files over the shop. User extensions under `extension/`, `config.php`, the admin `config.php`, and `image/` stay in place. A renamed admin directory is read from that admin `config.php` and the new admin files are copied there.
2. Leaves storage uploads, downloads, sessions, marketplace files, and logs in place, while updating `vendor/`.
3. Writes a SQL dump into the storage `backup/` directory when it can.
4. Pauses enabled OCMod modifications (when present), runs OpenCart 4's upgrade controllers sequentially, and restores `config.php` if any step fails.
5. Clears `cache/` and compiled `extension/ocmod/` files, then removes `install/` when the upgrade succeeds.
6. Switches paused modifications back on afterwards.

Take your own backup of the database before that first start. After the shop is up, open Extensions, then Modifications, and refresh if you use OCMod modifications.

## ⚙️ Configuration

### Environment Variables

All configuration is managed through environment variables in your `.env` file. An existing shop does not need these variables; its `config.php` is used as it stands.

#### 🔐 Required for a new command-line install

| Variable | Description | Default | Required |
|----------|-------------|---------|----------|
| `DB_PASSWORD` | Database root password | `please_change_this_password` | Yes |
| `OPENCART_PASSWORD` | Admin account password (8–20 characters) | `change_this_password` | Yes |
| `OPENCART_EMAIL` | Admin email address | `admin@example.com` | Yes |

A new command-line install is refused when `DB_PASSWORD` is shorter than 8 characters, when `OPENCART_PASSWORD` is outside 8–20 characters (OpenCart 4's CLI limit), or when either password is `password`, `123456`, `admin`, `root`, or `test`.

#### 🐳 Container Configuration

| Variable | Description | Default |
|----------|-------------|---------|
| `MYSQL_IMAGE` | Database image. `percona:8` is supported. | `mysql:8.0` |
| `OPENCART_IMAGE` | OpenCart image | `ghcr.io/aam-git/docker-opencart:4.1.0.0` |
| `HTTP_PORT` | Host port published to container port 80 | `80` |
| `MYSQL_PORT` | Host port published to MySQL on localhost | `3306` |

TLS belongs on your reverse proxy. The container serves HTTP. Port 443 is exposed for that proxy and is not configured with a certificate.

#### 🗄️ Database Configuration

| Variable | Description | Default |
|----------|-------------|---------|
| `DB_HOSTNAME` | Database hostname. This is the compose service name. | `mysql` |
| `DB_PORT` | Database port | `3306` |
| `DB_DATABASE` | Database name | `opencart` |
| `DB_USERNAME` | Database username | `root` |
| `DB_DRIVER` | Database driver (`mysqli` or `pdo`) | `mysqli` |
| `DB_PREFIX` | Database table prefix | `oc_` |

On an existing shop these values are read from `config.php`.

#### 🏪 Store Configuration

| Variable | Description | Default |
|----------|-------------|---------|
| `OPENCART_USERNAME` | Admin username | `admin` |
| `OPENCART_FIRSTNAME` | Admin first name | unset, optional |
| `OPENCART_LASTNAME` | Admin last name | unset, optional |
| `OPENCART_SITE_NAME` | Store name and browser title | unset, optional |
| `OPENCART_SITE_URL` | Store URL | `http://localhost` |
| `OPENCART_ADMIN_DIR` | Custom admin directory name (moves `admin/` and updates admin `config.php` after install) | unset (`admin`) |
| `OPENCART_LANGUAGE` | Initial install language (`en-gb`, `fr-fr`) | `en-gb` |

#### ⚡ PHP Configuration

| Variable | Description | Default |
|----------|-------------|---------|
| `PHP_MEMORY_LIMIT` | PHP memory limit | `256M` |
| `PHP_MAX_EXECUTION_TIME` | Script execution timeout, in seconds | `300` |
| `PHP_UPLOAD_MAX_FILESIZE` | Maximum upload size | `64M` |
| `PHP_POST_MAX_SIZE` | Maximum form post size. Keep this at least as large as the upload limit. | `64M` |
| `PHP_MAX_INPUT_VARS` | Maximum input variables per request | `5000` |
| `PHP_DISPLAY_ERRORS` | Display PHP errors in HTTP output (`Off` recommended for production) | `Off` |
| `PHP_SESSION_GC_MAXLIFETIME` | Session garbage-collection lifetime in seconds (24 hours) | `86400` |
| `PHP_SESSION_COOKIE_LIFETIME` | Session cookie lifetime in seconds (`0` = browser session) | `0` |
| `PHP_SESSION_GC_PROBABILITY` | Session GC probability numerator | `1` |
| `PHP_SESSION_GC_DIVISOR` | Session GC probability denominator | `1000` |
| `OPENCART_SKIP_CHOWN` | Set to `1` to skip startup ownership checks on large volumes | `0` |
| `TZ` | PHP timezone | `UTC` |

OPcache checks file timestamps on every request. Refreshing or clearing modifications also resets OPcache.

## 🛡️ Security Features

- **Password validation**: a new command-line install refuses short or weak passwords
- **Automatic cleanup**: `install/` is removed after a successful install or upgrade
- **Config files stay private**: Apache denies direct requests for `config.php`, `admin/config.php`, and `system/storage`
- **Cloudflare proxy IP support**: Apache trusts `CF-Connecting-IP` from private networks (such as Traefik)
- **Volume persistence**: the shop and the database live in Docker volumes
- **Database port**: the sample compose file publishes MySQL on `127.0.0.1` only

## 🏗️ Architecture

```
┌─────────────────┐    ┌─────────────────┐
│   OpenCart      │    │     MySQL       │
│   Container     │◄──►│   Container     │
│                 │    │                 │
│ • PHP 8.4       │    │ • MySQL 8.0     │
│ • Apache        │    │ • or Percona 8  │
│ • OpenCart      │    │ • Persistent    │
│   4.1.0.0       │    │   storage       │
└─────────────────┘    └─────────────────┘
         │
         └── volume mounted at /var/www
```

## 🔗 Links

- [OpenCart](https://www.opencart.com/)
- [GitHub repository](https://github.com/aam-git/docker-opencart)
- [Image on GitHub Container Registry](https://github.com/aam-git/docker-opencart/pkgs/container/docker-opencart)
- [Docker Hub](https://hub.docker.com/r/aamservices/opencart)
