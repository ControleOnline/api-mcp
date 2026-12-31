#!/bin/sh
# Builds the package of the shared hosting. Usage: package-locaweb.sh <output dir> <release name>
# Layout on the host: ~/releases/<release> (code, not public) and ~/public_html (only the front controller).
# index.php is what selects the release, so publishing and rolling back is replacing that one file.
set -eu
out=${1:?usage: package-locaweb.sh <dir> <release>}
release=${2:?usage: package-locaweb.sh <dir> <release>}
root=$(cd "$(dirname "$0")/.." && pwd)
app="$out/releases/$release"
test -f "$root/vendor/autoload.php" || { echo "run composer install --no-dev first" >&2; exit 1; }
mkdir -p "$app/config" "$app/src" "$app/public" "$app/bin" "$app/var" "$out/public_html"
cp -R "$root/vendor" "$app/vendor"
cp -R "$root/config/mcp" "$app/config/mcp"
cp "$root/config/bootstrap.php" "$app/config/"
cp -R "$root/src/Mcp" "$app/src/Mcp"
cp "$root/public/index.php" "$app/public/"
cp "$root/bin/console" "$app/bin/"
cp "$root/composer.json" "$app/"
# No secret and no database: the defaults of config/mcp are the production values.
cat > "$app/.env" <<'ENV'
APP_ENV=prod
APP_DEBUG=0
TRUSTED_HOSTS='^(mcp\.controleonline\.com|mcpcontroleonlin1\.websiteseguro\.com)$'
ENV
printf "HEALTHCHECK_VERSION=%s\n" "$release" >> "$app/.env"
printf "<?php\n\nrequire __DIR__ . '/../releases/%s/public/index.php';\n" "$release" > "$out/public_html/index.php"
cp "$root/public/robots.txt" "$root/public/favicon.ico" "$out/public_html/"
cat > "$out/public_html/.htaccess" <<'APACHE'
Options -Indexes
RewriteEngine On
RewriteCond %{HTTPS} !=on
RewriteCond %{HTTP:X-Forwarded-Proto} !=https
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^ index.php [L]
APACHE
