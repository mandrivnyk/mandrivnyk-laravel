#!/usr/bin/env bash
# P-555: the proof that the newest set on the disk restores. Once a month, by hand.
#
#   tools/backup-restore-check.sh [path-to-a-set]    # default: the newest db/<id> under /mnt/backup/mandrivnyk
#
# Each dump of the set is loaded into a TEST database - mandrivnyk_app_test_restore (our own database),
# mandrivnyk_app_test_restore_prokat and mandrivnyk_app_test_restore_mandrivnyk (the two legacy ones) - on the in-memory
# test server (mariadb-test), and the restored tables and row counts are compared with the MANIFEST that
# tools/backup-disk.sh wrote beside the dump: the same tables, the same numbers. A difference FAILS with the name of the
# table. The only thing this script ever writes to a database is a name that starts with mandrivnyk_app_test_restore (it
# refuses any other name, so a typing mistake cannot reach a working database); the databases are dropped afterwards
# (BACKUP_KEEP_RESTORED=1 keeps them). It writes NOTHING on the disk with the copies.
#
# It does not start or stop any service: when mariadb-test is not running it says so and names the command. No password
# is read or printed here - the container reads its own from its environment. Exit: 0 all match, 1 a difference or a
# failure, 3 refused (disk not mounted, no set, service down).
#
# THE TRACE ON THE HOST (P-572): a run where every database matched its manifest appends one line to
# BACKUP_DISK_STATE_FILE - the ISO of the moment and the set it proved. That line is what the daily report calls
# «доведене відновлення», and it is the only thing that can say the set on the disk is more than a file. Written in the
# repository's storage/app on the HOST, never on the disk: the disk goes away, the trace must not.
#
# Environment: BACKUP_DEST (/mnt/backup), BACKUP_COMPOSE, BACKUP_RESTORE_SERVICE (mariadb-test), BACKUP_RESTORE_USER (root),
#   BACKUP_RESTORE_PASSVAR (MARIADB_ROOT_PASSWORD), BACKUP_RESTORE_DB (mandrivnyk_app_test_restore), BACKUP_KEEP_RESTORED,
#   BACKUP_DISK_STATE_FILE (storage/app/backup-disk-state.tsv)
set -uo pipefail
# Byte order of names everywhere: in a locale like en_US the hyphen is ignored when sorting, and "files/2026-10-29-131317/…" sorts BEFORE "files/2026-10-29/…" -
# the glob then names the wrong "newest" set (found on the first real run of P-555: a 3.6 GB archive was rewritten for nothing).
export LC_ALL=C
cd "$(dirname "$0")/.."

DEST="${BACKUP_DEST:-/mnt/backup}"
BASE="$DEST/mandrivnyk"
# shellcheck disable=SC2206
COMPOSE=(docker compose ${BACKUP_COMPOSE:-})
SVC="${BACKUP_RESTORE_SERVICE:-mariadb-test}"
USER_="${BACKUP_RESTORE_USER:-root}"
PASSVAR="${BACKUP_RESTORE_PASSVAR:-MARIADB_ROOT_PASSWORD}"
RDB="${BACKUP_RESTORE_DB:-mandrivnyk_app_test_restore}"

say() { printf '%s\n' "$*"; }
refuse() { printf 'REFUSED  %s\n' "$*" >&2; exit 3; }

[[ "$RDB" =~ ^mandrivnyk_app_test_restore[a-z0-9_]*$ ]] || refuse "BACKUP_RESTORE_DB must start with mandrivnyk_app_test_restore (got a name that could be a real database)"
for tool in zstd docker; do command -v "$tool" >/dev/null 2>&1 || refuse "the tool '$tool' is not installed"; done
mountpoint -q -- "$DEST" 2>/dev/null || refuse "$DEST is not a mounted disk: there is nothing to restore from"

SET="${1:-}"
if [ -z "$SET" ]; then for d in "$BASE"/db/[0-9]*; do [ -d "$d" ] && SET="$d"; done; fi
[ -n "$SET" ] && [ -d "$SET" ] || refuse "no set under $BASE/db"
"${COMPOSE[@]}" exec -T "$SVC" true </dev/null >/dev/null 2>&1 || refuse "the service '$SVC' is not running. This script does not start services; start it yourself: docker compose --profile test up -d --no-deps --wait mariadb-test"

# Runs INSIDE the container; $1 user, $2 NAME of the password variable, $3 database ('' = none), $4 the SQL or '' for stdin.
SQL_SNIPPET='MYSQL_PWD="$(printenv "$2")"; export MYSQL_PWD; if [ -n "$4" ]; then exec mariadb -u"$1" -N ${3:+"$3"} -e "$4"; else exec mariadb -u"$1" ${3:+"$3"}; fi'
sql() { "${COMPOSE[@]}" exec -T "$SVC" sh -c "$SQL_SNIPPET" sh "$USER_" "$PASSVAR" "$1" "$2" </dev/null; }

bad=0; checked=0
say "set: $SET"
for m in "$SET"/*.manifest.tsv; do
  [ -f "$m" ] || { printf 'FAIL  the set %s has no manifest: it was not made by tools/backup-disk.sh, so there is nothing to compare with\n' "$SET" >&2; exit 1; }
  label="$(basename "$m" .manifest.tsv)"
  case "$label" in
    mandrivnyk_app) target="$RDB" ;;
    legacy-prokat) target="${RDB}_prokat" ;;
    legacy-mandrivnyk) target="${RDB}_mandrivnyk" ;;
    *) target="${RDB}_$(printf '%s' "$label" | tr -c 'a-z0-9\n' '_')" ;;
  esac
  [[ "$target" =~ ^mandrivnyk_app_test_restore[a-z0-9_]*$ ]] || refuse "the restore target '$target' is not a test name"
  dump="$SET/$label.sql.zst"
  [ -f "$dump" ] || { printf 'FAIL  %s: the manifest is there but the dump %s is not\n' "$label" "$dump" >&2; bad=1; continue; }

  sql '' "DROP DATABASE IF EXISTS \`$target\`; CREATE DATABASE \`$target\` CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci" >/dev/null || { printf 'FAIL  %s: cannot create %s\n' "$label" "$target" >&2; bad=1; continue; }
  t0=$SECONDS
  zstd -dc -- "$dump" | "${COMPOSE[@]}" exec -T "$SVC" sh -c "$SQL_SNIPPET" sh "$USER_" "$PASSVAR" "$target" '' >/dev/null
  rc=("${PIPESTATUS[@]}")
  if [ "${rc[0]}" -ne 0 ] || [ "${rc[1]}" -ne 0 ]; then printf 'FAIL  %s: the dump did not load into %s (exit codes %s)\n' "$label" "$target" "${rc[*]}" >&2; bad=1; continue; fi

  names="$(sql "$target" "SELECT table_name FROM information_schema.tables WHERE table_schema = '$target' AND table_type = 'BASE TABLE' ORDER BY table_name")" || { printf 'FAIL  %s: cannot list the restored tables\n' "$label" >&2; bad=1; continue; }
  q=""
  while IFS= read -r t; do [ -n "$t" ] && q+="SELECT '$t', COUNT(*) FROM \`$t\` UNION ALL "; done <<<"$names"
  q+="SELECT '', -1 WHERE 0"
  got="$(sql "$target" "$q" | LC_ALL=C sort)" || { printf 'FAIL  %s: cannot count the restored rows\n' "$label" >&2; bad=1; continue; }
  got="$(printf '%s\n' "$got" | grep -v '^$')"

  diffs="$(awk -F'\t' 'NR == FNR { want[$1] = $2; next } { have[$1] = $2 }
    END { for (t in want) { if (!(t in have)) printf "table %s: in the manifest (%d rows), missing after the restore\n", t, want[t]
                            else if (have[t] != want[t]) printf "table %s: the manifest says %d rows, the restore has %d\n", t, want[t], have[t] }
          for (t in have) if (!(t in want)) printf "table %s: restored, but not in the manifest\n", t }' "$m" <(printf '%s\n' "$got") | LC_ALL=C sort)"
  tables="$(wc -l < "$m")"; rows="$(awk -F'\t' '{ s += $2 } END { print s + 0 }' "$m")"
  if [ -n "$diffs" ]; then
    printf 'FAIL  %s: does not match its manifest\n' "$label" >&2; printf '        %s\n' "$diffs" >&2; bad=1
  else
    say "ok    $label: $tables tables, $rows rows - the restored database equals the manifest ($((SECONDS - t0)) s)"
  fi
  checked=$((checked + 1))
  [ "${BACKUP_KEEP_RESTORED:-0}" = "1" ] || sql '' "DROP DATABASE IF EXISTS \`$target\`" >/dev/null || say "warn  could not drop $target"
done
[ "$checked" -gt 0 ] || { printf 'FAIL  no manifest in %s\n' "$SET" >&2; exit 1; }
if [ "$bad" -ne 0 ]; then printf 'FAIL  the set %s did NOT restore as it says\n' "$SET" >&2; exit 1; fi

# The proof, on the host (P-572). Only a run that got here writes; a failure leaves the previous line alone, and that line
# says no more than it should: «the last set proved to restore was that one, then».
STATE="${BACKUP_DISK_STATE_FILE:-$PWD/storage/app/backup-disk-state.tsv}"
if mkdir -p "$(dirname "$STATE")" 2>/dev/null && printf '%s\trestore\tdb/%s\n' "$(date --iso-8601=seconds)" "$(basename "$SET")" >> "$STATE"; then
    say "ok    the host was told about the proof: restore db/$(basename "$SET") -> $STATE"
else
    say "warn  the set restores, but the host trace could not be written ($STATE): the daily report will keep saying what it said before"
fi
say "done  the set $(basename "$SET") restores: $checked database(s) equal their manifests"
