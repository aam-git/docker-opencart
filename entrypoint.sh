#!/bin/bash
# OpenCart 4.0.2.1 entrypoint.
# Existing shops keep config.php, images, extensions, and storage. The database is upgraded once.

set -eo pipefail

HTML=/var/www/html
SRC=/usr/src/opencart
MAINT=/usr/local/bin/opencart-maint.php
SOURCE_VERSION_FILE="${HTML}/.docker-source-version"
TARGET_VERSION=4.0.2.1
ADMIN_DIR=admin

log() {
    local level="$1"
    local message="$2"
    local timestamp
    timestamp=$(date '+%Y-%m-%d %H:%M:%S')
    printf '[%s] %s: %s\n' "$timestamp" "$level" "$message"
}

apply_php_ini() {
    local memory="${PHP_MEMORY_LIMIT:-256M}"
    local execution="${PHP_MAX_EXECUTION_TIME:-300}"
    local max_input_vars="${PHP_MAX_INPUT_VARS:-5000}"
    local upload="${PHP_UPLOAD_MAX_FILESIZE:-64M}"
    local post="${PHP_POST_MAX_SIZE:-64M}"
    local timezone="${TZ:-UTC}"
    local display_errors="${PHP_DISPLAY_ERRORS:-Off}"
    local session_lifetime="${PHP_SESSION_GC_MAXLIFETIME:-86400}"
    local cookie_lifetime="${PHP_SESSION_COOKIE_LIFETIME:-0}"
    local gc_probability="${PHP_SESSION_GC_PROBABILITY:-1}"
    local gc_divisor="${PHP_SESSION_GC_DIVISOR:-1000}"
    local value

    for value in "$memory" "$execution" "$max_input_vars" "$upload" "$post" "$timezone" "$display_errors" "$session_lifetime" "$cookie_lifetime" "$gc_probability" "$gc_divisor"; do
        if [[ ! "$value" =~ ^[A-Za-z0-9:._/+-]+$ ]]; then
            log "ERROR" "Refusing PHP setting that contains unsupported characters: ${value}"
            exit 1
        fi
    done

    cat > /usr/local/etc/php/conf.d/opencart.ini <<EOF
memory_limit = ${memory}
max_execution_time = ${execution}
max_input_vars = ${max_input_vars}
upload_max_filesize = ${upload}
post_max_size = ${post}
date.timezone = ${timezone}
display_errors = ${display_errors}
expose_php = Off
log_errors = On
error_log = /dev/stderr
session.gc_maxlifetime = ${session_lifetime}
session.cookie_lifetime = ${cookie_lifetime}
session.gc_probability = ${gc_probability}
session.gc_divisor = ${gc_divisor}
session.use_strict_mode = 1
session.cookie_httponly = 1
opcache.enable = 1
opcache.enable_cli = 0
opcache.validate_timestamps = 1
opcache.revalidate_freq = 0
EOF
    log "INFO" "PHP memory_limit=${memory} max_execution_time=${execution} session.gc_maxlifetime=${session_lifetime}"
}

cli_env_ready() {
    [ -n "${DB_HOSTNAME:-}" ] \
        && [ -n "${DB_USERNAME:-}" ] \
        && [ -n "${DB_PASSWORD:-}" ] \
        && [ -n "${DB_DATABASE:-}" ] \
        && [ -n "${OPENCART_USERNAME:-}" ] \
        && [ -n "${OPENCART_PASSWORD:-}" ] \
        && [ -n "${OPENCART_EMAIL:-}" ]
}

validate_passwords() {
    local weak
    if [ "${#DB_PASSWORD}" -lt 8 ]; then
        log "ERROR" "DB_PASSWORD must be at least 8 characters"
        exit 1
    fi
    if [ "${#OPENCART_PASSWORD}" -lt 8 ] || [ "${#OPENCART_PASSWORD}" -gt 20 ]; then
        log "ERROR" "OPENCART_PASSWORD must be between 8 and 20 characters for OpenCart 4"
        exit 1
    fi
    for weak in password 123456 admin root test; do
        if [ "$DB_PASSWORD" = "$weak" ] || [ "$OPENCART_PASSWORD" = "$weak" ]; then
            log "ERROR" "Weak password detected. Choose a stronger password."
            exit 1
        fi
    done
}

wait_for_db() {
    local env_file="${1:-}"
    local attempt=0
    if [ -n "$env_file" ]; then
        # shellcheck disable=SC1090
        set -a
        source "$env_file"
        set +a
    fi
    log "INFO" "Waiting for database at ${DB_HOSTNAME:-mysql}:${DB_PORT:-3306}"
    while ! php "$MAINT" ping >/dev/null 2>&1; do
        attempt=$((attempt + 1))
        if [ $((attempt % 10)) -eq 0 ]; then
            log "INFO" "Database is not ready yet"
        fi
        sleep 2
    done
    log "INFO" "Database is ready"
}

remember_source_version() {
    local current=""
    if [ -f "$SOURCE_VERSION_FILE" ]; then
        current=$(source_version || true)
        if [ -n "$current" ]; then
            php "$MAINT" check-version "$current"
        fi
        return 0
    fi
    if [ -f "${HTML}/index.php" ]; then
        current=$(php "$MAINT" version || true)
    fi
    if [ -n "$current" ]; then
        php "$MAINT" check-version "$current"
    fi
    if [ -n "$current" ] && [ "$current" != "$TARGET_VERSION" ]; then
        printf '%s\n' "$current" > "$SOURCE_VERSION_FILE"
        log "INFO" "Existing OpenCart ${current} will be upgraded to ${TARGET_VERSION}"
    fi
}

source_version() {
    if [ -f "$SOURCE_VERSION_FILE" ]; then
        tr -d '[:space:]' < "$SOURCE_VERSION_FILE"
    fi
}

resolve_admin_directory() {
    local dir
    dir=$(php "$MAINT" admin-directory)
    if [[ ! "$dir" =~ ^[A-Za-z0-9._-]+$ ]]; then
        log "ERROR" "Refusing admin directory name: ${dir}"
        exit 1
    fi
    printf '%s' "$dir"
}

validate_admin_dir_env() {
    local desired="${OPENCART_ADMIN_DIR:-}"
    if [ -z "$desired" ]; then
        return 0
    fi
    if [[ ! "$desired" =~ ^[A-Za-z0-9_-]+$ ]]; then
        log "ERROR" "OPENCART_ADMIN_DIR contains unsupported characters: ${desired}"
        exit 1
    fi
    case "${desired,,}" in
        catalog|system|image|extension|install|storage|vendor|download|cache|logs|session|upload|backup|modification)
            log "ERROR" "OPENCART_ADMIN_DIR uses a reserved name: ${desired}"
            exit 1
            ;;
    esac
}

apply_admin_directory() {
    local desired="${OPENCART_ADMIN_DIR:-}"
    if [ -z "$desired" ]; then
        return 0
    fi
    php "$MAINT" rename-admin "$desired"
    ADMIN_DIR=$(resolve_admin_directory)
}

sync_tree() {
    local mode="$1"
    local admin_dir="${2:-admin}"
    local -a excludes=(
        --exclude '/config.php'
        --exclude '/.docker-source-version'
        --exclude '/.docker-pending-store-settings'
    )
    if [ "$mode" = "existing" ]; then
        excludes+=(--exclude '/image/' --exclude '/system/storage/')
    fi
    if [ "$admin_dir" = "admin" ]; then
        excludes+=(--exclude '/admin/config.php')
        log "INFO" "Syncing OpenCart files (${mode})"
    else
        excludes+=(--exclude '/admin/')
        log "INFO" "Syncing OpenCart files (${mode}), admin directory ${admin_dir}"
    fi
    rsync -a "${excludes[@]}" "${SRC}/" "${HTML}/"
    if [ "$admin_dir" != "admin" ]; then
        log "INFO" "Syncing admin files to ${admin_dir}"
        mkdir -p "${HTML}/${admin_dir}"
        rsync -a --exclude '/config.php' "${SRC}/admin/" "${HTML}/${admin_dir}/"
        if [ -d "${HTML}/admin" ]; then
            log "WARNING" "Stock admin/ is also present. Admin files were copied to ${admin_dir}/ only."
        fi
    fi
    if [ ! -f "${HTML}/.htaccess" ] && [ -f "${HTML}/.htaccess.txt" ]; then
        cp "${HTML}/.htaccess.txt" "${HTML}/.htaccess"
    fi
    ensure_config_files "$admin_dir"
}

ensure_config_files() {
    local admin_dir="${1:-admin}"
    if [ ! -f "${HTML}/config.php" ]; then
        if [ -s "${HTML}/config-dist.php" ]; then
            cp "${HTML}/config-dist.php" "${HTML}/config.php"
        else
            : > "${HTML}/config.php"
        fi
    fi
    if [ ! -f "${HTML}/${admin_dir}/config.php" ]; then
        if [ -s "${HTML}/${admin_dir}/config-dist.php" ]; then
            cp "${HTML}/${admin_dir}/config-dist.php" "${HTML}/${admin_dir}/config.php"
        else
            : > "${HTML}/${admin_dir}/config.php"
        fi
    fi
}

sync_vendor() {
    local storage vendor_src
    vendor_src="${SRC}/system/storage/vendor/"
    if [ ! -d "$vendor_src" ]; then
        return 0
    fi
    storage=$(php "$MAINT" storage-path)
    mkdir -p "${storage}/vendor" "${storage}/cache" "${storage}/download" \
        "${storage}/logs" "${storage}/marketplace" "${storage}/session" \
        "${storage}/upload" "${storage}/backup"
    rsync -a "$vendor_src" "${storage}/vendor/"
}

fix_ownership() {
    local storage storage_trimmed
    if [ "${OPENCART_SKIP_CHOWN:-0}" = "1" ]; then
        log "INFO" "Skipping ownership update (OPENCART_SKIP_CHOWN=1)"
        return 0
    fi
    storage=$(php "$MAINT" storage-path)
    storage_trimmed="${storage%/}"
    log "INFO" "Ensuring ownership for the shop and storage"
    find "$HTML" \( ! -user www-data -o ! -group www-data \) -exec chown -h www-data:www-data {} + 2>/dev/null \
        || chown -R www-data:www-data "$HTML"
    if [ -d "$storage_trimmed" ] && [ "$storage_trimmed" != "$HTML" ] && [[ "$storage_trimmed" != "${HTML}/"* ]]; then
        find "$storage_trimmed" \( ! -user www-data -o ! -group www-data \) -exec chown -h www-data:www-data {} + 2>/dev/null \
            || chown -R www-data:www-data "$storage_trimmed"
    fi
    chmod 775 "$storage_trimmed" "${HTML}/image" "${HTML}/extension" 2>/dev/null || true
}

store_configured() {
    [ -f "${HTML}/config.php" ] && php "$MAINT" configured
}

apply_store_identity() {
    local first_name last_name site_name
    first_name="${OPENCART_FIRSTNAME:-}"
    last_name="${OPENCART_LASTNAME:-}"
    site_name="${OPENCART_SITE_NAME:-}"
    if [ -z "$first_name" ] && [ -z "$last_name" ] && [ -z "$site_name" ]; then
        rm -f "${HTML}/.docker-pending-store-settings"
        return 0
    fi
    log "INFO" "Applying optional store name and admin name"
    php "$MAINT" apply-store "$first_name" "$last_name" "$site_name"
    rm -f "${HTML}/.docker-pending-store-settings"
}

run_cli_install() {
    local site_url language install_output install_status=0
    local -a install_args
    site_url="${OPENCART_SITE_URL:-http://localhost}"
    site_url="${site_url%/}/"
    DB_PORT="${DB_PORT:-3306}"
    DB_DRIVER="${DB_DRIVER:-mysqli}"
    DB_PREFIX="${DB_PREFIX:-oc_}"
    language="${OPENCART_LANGUAGE:-en-gb}"

    # Set only when a new install supplied an optional name. A retry can finish
    # that step. Unset names keep the installer values.
    if [ -n "${OPENCART_FIRSTNAME:-}" ] || [ -n "${OPENCART_LASTNAME:-}" ] || [ -n "${OPENCART_SITE_NAME:-}" ]; then
        touch "${HTML}/.docker-pending-store-settings"
    fi

    install_args=(
        --username "$OPENCART_USERNAME"
        --email "$OPENCART_EMAIL"
        --password "$OPENCART_PASSWORD"
        --http_server "$site_url"
        --db_driver "$DB_DRIVER"
        --db_hostname "$DB_HOSTNAME"
        --db_username "$DB_USERNAME"
        --db_password "$DB_PASSWORD"
        --db_database "$DB_DATABASE"
        --db_port "$DB_PORT"
        --db_prefix "$DB_PREFIX"
    )

    if [ -f "${HTML}/install/opencart-en-gb.sql" ]; then
        if [[ ! "$language" =~ ^[A-Za-z0-9_-]+$ ]] || [ ! -f "${HTML}/install/opencart-${language}.sql" ]; then
            log "ERROR" "Install language is not available: ${language}"
            exit 1
        fi
        install_args+=(--language "$language")
        if [ -n "${DB_SSL_KEY:-}" ]; then
            install_args+=(--db_ssl_key "$DB_SSL_KEY")
        fi
        if [ -n "${DB_SSL_CERT:-}" ]; then
            install_args+=(--db_ssl_cert "$DB_SSL_CERT")
        fi
        if [ -n "${DB_SSL_CA:-}" ]; then
            install_args+=(--db_ssl_ca "$DB_SSL_CA")
        fi
        log "INFO" "Running OpenCart CLI installation (language=${language})"
    else
        log "INFO" "Running OpenCart CLI installation"
    fi

    # OpenCart 4 cli_install.php prints ERROR: on failure and still exits 0.
    install_output=$(
        cd "$HTML"
        php install/cli_install.php install "${install_args[@]}" 2>&1
    ) || install_status=$?
    printf '%s\n' "$install_output"

    if [ "$install_status" -ne 0 ] \
        || printf '%s\n' "$install_output" | grep -q '^ERROR:' \
        || ! printf '%s\n' "$install_output" | grep -q 'SUCCESS!' \
        || ! store_configured \
        || ! php "$MAINT" tables; then
        log "ERROR" "OpenCart CLI installation failed"
        exit 1
    fi

    chmod 644 "${HTML}/config.php" "${HTML}/admin/config.php"
    apply_admin_directory
    apply_store_identity
    php "$MAINT" mark
    rm -rf "${HTML}/install"
    rm -f "$SOURCE_VERSION_FILE"
    log "INFO" "OpenCart CLI installation completed"
}

finish_existing_store() {
    local previous env_file
    previous=$(source_version || true)
    env_file=$(mktemp)
    chmod 600 "$env_file"
    if store_configured; then
        php "$MAINT" export "$env_file"
        # shellcheck disable=SC1090
        set -a
        source "$env_file"
        set +a
    fi
    wait_for_db
    if [ -n "$previous" ] && [ "$previous" != "$TARGET_VERSION" ]; then
        if ! php "$MAINT" upgrade-if-needed || ! php "$MAINT" current; then
            rm -f "$env_file"
            log "ERROR" "Upgrade failed. install/ has been left in place and config.php was restored."
            exit 1
        fi
    elif ! php "$MAINT" mark; then
        rm -f "$env_file"
        log "ERROR" "Could not record the OpenCart version."
        exit 1
    fi
    rm -f "$env_file"
    apply_admin_directory
    if [ -f "${HTML}/.docker-pending-store-settings" ]; then
        apply_store_identity
    fi
    php "$MAINT" resume-modifications
    rm -rf "${HTML}/install"
    rm -f "$SOURCE_VERSION_FILE"
    chmod 644 "${HTML}/config.php" "${HTML}/${ADMIN_DIR}/config.php" 2>/dev/null || true
    log "INFO" "Existing store is ready"
}

log "INFO" "Starting OpenCart ${TARGET_VERSION}"
apply_php_ini
validate_admin_dir_env
remember_source_version

if [ -f "$SOURCE_VERSION_FILE" ] && ! store_configured; then
    problem=$(php "$MAINT" config-problem || true)
    log "ERROR" "${problem:-${HTML}/config.php cannot be read.}"
    log "ERROR" "This shop is already being upgraded. The web installer will not be started."
    exit 1
fi

if store_configured || { cli_env_ready && php "$MAINT" tables; }; then
    if store_configured; then
        ADMIN_DIR=$(resolve_admin_directory)
    fi
    sync_tree existing "$ADMIN_DIR"
    sync_vendor
    finish_existing_store
elif cli_env_ready; then
    validate_passwords
    sync_tree fresh
    sync_vendor
    chmod 666 "${HTML}/config.php" "${HTML}/admin/config.php"
    wait_for_db
    if php "$MAINT" tables; then
        log "INFO" "Database tables already exist. Skipping the CLI installer."
        finish_existing_store
    else
        run_cli_install
    fi
else
    log "INFO" "No install environment variables are set. Leaving the web installer available."
    sync_tree fresh
    sync_vendor
    chmod 666 "${HTML}/config.php" "${HTML}/admin/config.php"
fi

fix_ownership
log "INFO" "Starting Apache"
# Apache treats SIGWINCH as a graceful stop. Docker forwards that signal
# when the attached terminal is resized, which would exit the container.
# An ignored signal is kept across exec. Docker stop still uses SIGTERM.
trap '' WINCH
exec "$@"
