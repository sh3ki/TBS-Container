#!/usr/bin/env bash
set -euo pipefail

echo "🚀 Starting deployment..."

APP_DIR="/var/www/tbscontainermnl"
ENV_FILE="$APP_DIR/.env"
SFTP_ROOT="$APP_DIR/sftp/edi"
LEGACY_SFTP_ROOT="$APP_DIR/sftp"
SFTP_GROUP="edi-transfer"

set_kv() {
	local key="$1"
	local value="$2"
	if grep -q "^${key}=" "$ENV_FILE"; then
		sed -i "s|^${key}=.*|${key}=${value}|" "$ENV_FILE"
	else
		echo "${key}=${value}" >> "$ENV_FILE"
	fi
}

# Navigate to project directory
cd "$APP_DIR"

# Fix git safe directory (prevents 'dubious ownership' error when www-data owns the files)
git config --global --add safe.directory "$APP_DIR"

# Put application in maintenance mode
php artisan down || true

cleanup() {
	php artisan up || true
}
trap cleanup EXIT

# Enforce stable production environment values
set_kv "APP_NAME" '"TBS System"'
set_kv "VITE_APP_NAME" '"TBS System"'
set_kv "APP_URL" "https://tbscontainermnl.com"
set_kv "SESSION_DOMAIN" ".tbscontainermnl.com"
set_kv "SESSION_SECURE_COOKIE" "true"
set_kv "EDI_SFTP_ROOT" "$SFTP_ROOT"
set_kv "EDI_SFTP_GROUP" "$SFTP_GROUP"

# Pull latest changes
echo "📥 Pulling latest changes from GitHub..."
git stash
git fetch origin
git pull origin master

# Install/Update dependencies
echo "📦 Installing dependencies..."
composer install --optimize-autoloader --no-dev
php artisan wayfinder:generate
npm install
npm run build

# MSC delivery requires PHP cURL with SFTP protocol support.
if ! php -r 'exit(function_exists("curl_init") && in_array("sftp", curl_version()["protocols"] ?? [], true) ? 0 : 1);'; then
	echo "ERROR: PHP cURL with SFTP protocol support is required for MSC EDI delivery."
	exit 1
fi

# Run migrations
echo "🗄️  Running migrations..."
php artisan migrate --force

# Clear and cache
echo "🧹 Clearing cache..."
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Set permissions
# Only chown storage and cache — NOT the whole app (chowning .git to www-data breaks git for root)
echo "🔐 Setting permissions..."
chown -R www-data:www-data "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" "$APP_DIR/public"
chmod -R 755 "$APP_DIR"
chmod -R 775 "$APP_DIR/storage"
chmod -R 775 "$APP_DIR/bootstrap/cache"

# Protect SFTP SSH configuration and known hosts
mkdir -p "$APP_DIR/storage/app/ssh"
touch "$APP_DIR/storage/app/ssh/known_hosts"
chown -R www-data:www-data "$APP_DIR/storage/app/ssh"
chmod 750 "$APP_DIR/storage/app/ssh"
chmod 640 "$APP_DIR/storage/app/ssh/known_hosts"

# Configure the restricted inbound EDI SFTP service. The client folders are
# chroot roots and must remain root-owned. Laravel writes directly into each
# client folder through a narrowly scoped ACL; there is no outbound folder.
echo "🔐 Configuring EDI SFTP server..."
getent group "$SFTP_GROUP" >/dev/null || groupadd --system "$SFTP_GROUP"
command -v setfacl >/dev/null 2>&1 || apt-get install -y acl
mkdir -p "$SFTP_ROOT"
chown root:root "$SFTP_ROOT"
chmod 755 "$SFTP_ROOT"

# Migrate the previous /sftp/{client}/outbound layout into the new canonical
# /sftp/edi/{client} layout. Files are moved, but old empty directories remain
# for safe rollback and are never recursively deleted by deployment.
if [ -d "$LEGACY_SFTP_ROOT" ]; then
	find "$LEGACY_SFTP_ROOT" -mindepth 1 -maxdepth 1 -type d ! -name edi -print0 | while IFS= read -r -d '' legacy_client; do
		client_code="$(basename "$legacy_client")"
		mkdir -p "$SFTP_ROOT/$client_code"
		if [ -d "$legacy_client/outbound" ]; then
			find "$legacy_client/outbound" -mindepth 1 -maxdepth 1 -exec mv -n {} "$SFTP_ROOT/$client_code/" \;
		fi
	done
fi

find "$SFTP_ROOT" -mindepth 1 -maxdepth 1 -type d -exec chown root:root {} \; -exec chmod 755 {} \;
find "$SFTP_ROOT" -mindepth 1 -maxdepth 1 -type d -exec setfacl -m u:www-data:rwx {} \; -exec setfacl -d -m u:www-data:rwx,g::r-x,o::r-x {} \;

if [ -f "$APP_DIR/deploy/ssh/tbs-edi-sftp.conf" ] && [ ! -f /etc/ssh/sshd_config.d/tbs-edi-sftp.conf ]; then
	cp "$APP_DIR/deploy/ssh/tbs-edi-sftp.conf" /etc/ssh/sshd_config.d/tbs-edi-sftp.conf
	chmod 644 /etc/ssh/sshd_config.d/tbs-edi-sftp.conf
fi

# Allow only the specific account-management commands used by Laravel's SFTP
# user service. This avoids granting the web process general root access.
cat > /etc/sudoers.d/tbs-edi-sftp <<'SUDOERS'
www-data ALL=(root) NOPASSWD: /usr/bin/id, /usr/sbin/useradd, /usr/sbin/usermod, /usr/sbin/userdel, /usr/sbin/chpasswd, /usr/bin/install, /bin/mkdir, /bin/chown, /bin/chmod, /usr/bin/setfacl, /usr/sbin/sshd, /bin/systemctl reload ssh
SUDOERS
chmod 440 /etc/sudoers.d/tbs-edi-sftp
visudo -cf /etc/sudoers.d/tbs-edi-sftp
sshd -t
systemctl reload ssh

# Repoint existing Linux SFTP accounts to /sftp/edi/{client_code} and preserve
# their active/disabled state after the folder migration above.
php artisan sftp:sync-users

# Ensure temp uploads and container_pics directories exist and are writable
echo "🗂️  Ensuring image storage directories..."
mkdir -p "$APP_DIR/storage/app/temp_uploads"
chown -R www-data:www-data "$APP_DIR/storage/app/temp_uploads"
chmod -R 775 "$APP_DIR/storage/app/temp_uploads"

mkdir -p "$APP_DIR/public/container_pics"
chown -R www-data:www-data "$APP_DIR/public/container_pics"
chmod -R 775 "$APP_DIR/public/container_pics"

mkdir -p "$APP_DIR/public/videos"
chown -R www-data:www-data "$APP_DIR/public/videos"
chmod -R 775 "$APP_DIR/public/videos"

# Restart services
echo "🔄 Restarting services..."
systemctl reload nginx
systemctl restart php8.3-fpm

# Restart supervisor workers to load latest code
if command -v supervisorctl >/dev/null 2>&1; then
	echo "🔁 Restarting supervisor workers..."

	# Install supervisor config shipped in repo if present
	if [ -f "$APP_DIR/deploy/supervisor/tbs-worker.conf" ]; then
		echo "📄 Installing supervisor config for tbs-worker..."
		cp "$APP_DIR/deploy/supervisor/tbs-worker.conf" /etc/supervisor/conf.d/tbs-worker.conf || true
		supervisorctl reread || true
		supervisorctl update || true
	fi
	if [ -f "$APP_DIR/deploy/supervisor/tbs-scheduler.conf" ]; then
		echo "📄 Installing supervisor config for tbs-scheduler..."
		cp "$APP_DIR/deploy/supervisor/tbs-scheduler.conf" /etc/supervisor/conf.d/tbs-scheduler.conf || true
		supervisorctl reread || true
		supervisorctl update || true
	fi
	supervisorctl restart tbs-worker:* || true
	supervisorctl restart tbs-scheduler || true
fi

# Bring application back up
php artisan up
trap - EXIT

echo "✅ Deployment complete!"
