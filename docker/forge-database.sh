#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# Only the database container receives the bootstrap administrator password.
set -euo pipefail
psql -X --username "$POSTGRES_USER" --dbname postgres --set ON_ERROR_STOP=1 <<'SQL'
\getenv app_password SOHUB_DB_PASSWORD
CREATE ROLE sohub LOGIN PASSWORD :'app_password';
CREATE DATABASE sohub OWNER sohub;
SQL
