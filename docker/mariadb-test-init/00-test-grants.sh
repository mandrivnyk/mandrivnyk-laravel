#!/bin/bash
# P-201: grants for the in-memory test instance (service `mariadb-test`).
#
# Same rights the real `mariadb` gives the app user (docker/mariadb-init, M-09):
# everything on `mandrivnyk_app_test_%`, with every underscore escaped (an
# unescaped `_` is a wildcard and would widen the right). The base database
# `mandrivnyk_app_test` itself comes from MARIADB_DATABASE: RunsLeftoversCommandTest
# asserts that the shared test database is among the server's databases.
# The dev database `mandrivnyk_app` does not exist on this instance at all.
# The data directory is tmpfs, so this runs on every start. No secrets here.
set -euo pipefail

mariadb --protocol=socket -uroot -p"$MARIADB_ROOT_PASSWORD" -e "
  CREATE USER IF NOT EXISTS '${MARIADB_USER}'@'%' IDENTIFIED BY '${MARIADB_PASSWORD}';
  GRANT ALL PRIVILEGES ON \`mandrivnyk\\_app\\_test\\_%\`.* TO '${MARIADB_USER}'@'%';
  FLUSH PRIVILEGES;"
