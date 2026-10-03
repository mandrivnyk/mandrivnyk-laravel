#!/bin/bash
# M-09, docs/tasks/M-09-test-grants-init.md: the application user needs rights on
# the per-process test databases that `artisan test --parallel` creates
# (`<DB_DATABASE>_test_test_<N>`, see P-73 and CLAUDE.md).
#
# Until now that right was granted by hand inside the running MariaDB, so it
# lived only in the `mariadb-data` volume: a fresh machine, a second developer
# or a recreated volume met `Access denied` — an error standing far away from
# its cause.
#
# MariaDB runs this only on an EMPTY data directory, so it does nothing to a
# volume that already exists. That is the point: it is for the next volume.
#
# M-11 widened the pattern from `..._test_test_%` to `..._test_%`, so a runner
# may pick its own prefix (`DB_DATABASE=mandrivnyk_app_test_pc`) and get its
# own `..._test_pc_test_<N>` databases instead of fighting over the shared
# names. The dev database, `mandrivnyk_app`, stays outside the pattern.
#
# No secret lives here. The password comes from the environment, exactly as in
# the legacy sample (../legacy-data/init/00-legacy-databases.sh).
set -euo pipefail

sql() { mariadb --protocol=socket -uroot -p"$MARIADB_ROOT_PASSWORD" "$@"; }

# In a GRANT pattern `_` is a wildcard just like `%`, so every underscore has to
# be escaped — including the ones inside the database name itself. Unescaped,
# `mandrivnyk_app_test_%` would also match `mandrivnykXappYtest...`, which would
# WIDEN the right rather than reproduce it.
escaped="${MARIADB_DATABASE//_/\\_}"
pattern="${escaped}\\_test\\_%"

echo "[test] granting the app user rights on ${pattern}"
sql -e "CREATE USER IF NOT EXISTS '${MARIADB_USER}'@'%' IDENTIFIED BY '${MARIADB_PASSWORD}';
        GRANT ALL PRIVILEGES ON \`${pattern}\`.* TO '${MARIADB_USER}'@'%';
        FLUSH PRIVILEGES;"
