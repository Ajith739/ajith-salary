#!/bin/sh
set -e

if [ "${LOAD_DEMO_DATA:-false}" = "true" ] && [ -f /docker-seed/seed.sql ]; then
    echo "LOAD_DEMO_DATA=true -> seeding optional demo data..."
    mysql -u root -p"${MYSQL_ROOT_PASSWORD}" "${MYSQL_DATABASE}" < /docker-seed/seed.sql
else
    echo "Skipping optional demo seed data (LOAD_DEMO_DATA=${LOAD_DEMO_DATA:-false})."
fi
