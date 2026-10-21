#!/usr/bin/env bash
# P-410: the ONE sanctioned way to (re)load the legacy database from a dump, and the only thing that
# writes its provenance. The code of the legacy has a trace (refresh-legacy.sh leaves a git HEAD); the
# database had none, so every "measured from the live legacy database" meant "from a copy of unknown age".
#
#   tools/legacy-db-load.sh <prokat|mandrivnyk> [dump-file-name]     # default file: <database>.sql
#
# Run by a PERSON, on purpose. Nothing here is scheduled, and P-410 itself never ran it against the real
# base: when and whether to reload is the owner's decision. The legacy-db container must be up
# (docker compose --profile legacy up -d --wait legacy-db).
#
# After a SUCCESSFUL import it appends ONE line of JSON to storage/app/legacy-db-origin.jsonl (ignored by
# git, read by `artisan legacy:db:origin`): when (UTC), which database, the dump's file NAME (no path),
# its size, its sha256 and the file's own mtime (named as the file's time - NOT the time of loading).
# Only about the file and the time; nothing from the data. A failed import writes nothing.
#
# Overrides, for the proof in a temporary place (tests/Feature/Legacy/LegacyDbLoadTraceTest.php):
#   LEGACY_DUMPS_DIR   where the dumps lie        (default ~/mandrivnyk/legacy-data/dumps)
#   LEGACY_TRACE_FILE  where the trace is written (default storage/app/legacy-db-origin.jsonl of this tree)
#   LEGACY_IMPORT_CMD  command run as: <cmd> <database> <dump-file-path>   (default: import into legacy-db)
# A fresh volume initialised by compose from ../legacy-data/init bypasses this script and leaves NO
# trace - and the reader then says "unknown", which is true.
set -euo pipefail

db="${1:-}"
case "$db" in prokat|mandrivnyk) ;; *) echo "usage: $0 <prokat|mandrivnyk> [dump-file-name]" >&2; exit 2 ;; esac
name="${2:-$db.sql}"
case "$name" in */*|"") echo "dump file is given by NAME, not by path" >&2; exit 2 ;; esac

root="$(cd "$(dirname "$0")/.." && pwd)"
dumps="${LEGACY_DUMPS_DIR:-$HOME/mandrivnyk/legacy-data/dumps}"
trace="${LEGACY_TRACE_FILE:-$root/storage/app/legacy-db-origin.jsonl}"
file="$dumps/$name"
[ -f "$file" ] || { echo "no such dump: $file" >&2; exit 1; }

size=$(stat -c %s "$file")
sha=$(sha256sum "$file" | cut -d' ' -f1)
mtime=$(date -u -d "@$(stat -c %Y "$file")" +%Y-%m-%dT%H:%M:%SZ)

if [ -n "${LEGACY_IMPORT_CMD:-}" ]; then
    $LEGACY_IMPORT_CMD "$db" "$file"
else
    (cd "$root" && docker compose --profile legacy exec -T legacy-db sh -c \
        'mariadb --protocol=socket -uroot -p"$MARIADB_ROOT_PASSWORD" "$1" < "/dumps/$2"' sh "$db" "$name" </dev/null)
fi

loaded=$(date -u +%Y-%m-%dT%H:%M:%SZ)
mkdir -p "$(dirname "$trace")"
printf '{"loaded_at":"%s","database":"%s","file":"%s","size":%s,"sha256":"%s","file_mtime":"%s"}\n' \
    "$loaded" "$db" "$name" "$size" "$sha" "$mtime" >> "$trace"
echo "legacy-db-origin: $db <- $name, $size B, sha256 ${sha:0:12}, loaded $loaded"
