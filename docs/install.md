# Isolated development installation

Use PHP 8.5 with pdo_pgsql, Sodium, OpenSSL and Argon2id, Composer, PostgreSQL 18 and matching client utilities. Start with an empty database accessible only to the installation and a dedicated role. Keep secrets and the checkout outside the document root. Run the following in a fresh checkout. Supply PGUSER and PGPASSWORD through the host's secret configuration as needed.

```sh
composer install --no-dev --no-plugins --no-scripts --no-interaction
export SOHUB_DSN="pgsql:host=$PGHOST;dbname=$PGDATABASE"
export SOHUB_ORIGIN=https://hub.example.org
export SOHUB_ACCOUNT_ORIGIN=https://account.example.org
export SOHUB_MCP_ORIGIN=https://mcp.example.org
umask 077
export SOHUB_SIGNING_KEY_FILE="$PRIVATE/issuer.pem"
export SOHUB_AUDIT_KEY_FILE="$PRIVATE/audit.key"
export SOHUB_BACKUP_KEY_FILE="$PRIVATE/backup.key"
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out "$SOHUB_SIGNING_KEY_FILE"
openssl rand -out "$SOHUB_AUDIT_KEY_FILE" 32
openssl rand -out "$SOHUB_BACKUP_KEY_FILE" 32
php scripts/migrate.php
php scripts/health.php
php scripts/install.php
```

Set PRIVATE to a new private directory before running the commands. Only generate keys once. Retain them separately from database backups. The examples use local private files for development. Protected key storage and rotation must be reviewed before any wider use. Replace all three origins with distinct HTTPS sites. Configure Apache to route each site to the single front controller in `public/index.php`, with only `public/` exposed. Preserve Authorization, host and HTTPS. Disable directory listing, request body logging and query strings in access logs. Disable PHP error display. The application does not trust incoming forwarded headers. Keep the host's existing authentication separate.

The setup command reads organization, administrator name and email from three input lines. Open the private one-use link it prints, choose a password and sign in at the hub's `/app/`. Select the organization and register the first computer. Another device signs in independently and requests association using the one-time code. The computer reviews the request. Do not copy invitation links into logs or tickets. Repeating setup after activation must fail. Run migrations again before upgrades. A second run on an unchanged installation must apply nothing.

Use `php scripts/worker.php --once` to reconcile delivery references. A supervised worker without that argument performs periodic work. For optional notifications supply SOHUB_PUSH_PEM (path to a dedicated P-256 private key), SOHUB_PUSH_CONTACT (mailto address) and SOHUB_PUSH_KEY (base64 of an independent 32-byte endpoint encryption key). Keep the same settings on the hub and worker. Missing notification settings leave messaging available.

Register a trusted app using `php scripts/install.php --app NAME EXACT_HTTPS_CALLBACK` and grant access from the people page. For an assistant use `--assistant` with Claude, ChatGPT or Codex and its independently verified exact callback. No callback discovery is performed. See [identity](protocol/identity.md).

For a backup set PGHOST to the local socket directory and PGDATABASE to the source name. Run `php scripts/backup.php create /absolute/new-file` then `php scripts/backup.php verify /absolute/new-file`. To test restoration select a different, empty, isolated database with PGDATABASE and run `php scripts/backup.php restore /absolute/new-file`. Keep that copy disconnected from the web and worker. Earlier access and data can reappear. A successful integrity check alone does not permit reopening. Reconcile withdrawals and erasures before using a restored instance. Automated recovery remains open.

To exercise the conversation from an associated phone with organization administrator rights, open access management on that phone and enroll a new host. Transfer the one-time API credential only to that host. Its locally selected sessions use the [host contract](protocol/access.md). Other browsers do not inherit their contacts. The current tmux observer leaves messages waiting. Completing an account installation does not enable automatic input.

For a lost installation administrator password, run `php scripts/install.php --recover` on the private installation console. Supply the administrator email on standard input. The one-use link expires in ten minutes. A replacement invalidates the previous link. Completing recovery closes existing sign-ins and records the recovery without the link or password. This operation cannot reopen a disabled account.
