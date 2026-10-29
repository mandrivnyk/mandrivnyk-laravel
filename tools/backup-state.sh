#!/usr/bin/env bash
# P-559: leaves the answer of `tools/backup.sh status` where the CONTAINER can read it.
#
# The daily report (docs:day) runs inside the app container; the copies lie on the HOST (BACKUP_DIR, default
# /var/backups/mandrivnyk), which the container does not see at all. So the host asks and writes the answer into
# storage/app/backup-state.tsv - the same «host writes, container reads» as test-runs.tsv, task-dates.tsv and
# legacy-db-origin.jsonl - and the report only READS it.
#
#   tools/backup-state.sh            # ask, record, print what backup.sh said; exit code = backup.sh's (1 = red)
#
# One line, tab-separated:
#   checked(ISO, with zone)  copy(ISO mtime of the newest copy, or `none`)  offsite(ISO of the last carry-off, or `no`)  exit  message
# It does not copy anything and does not change tools/backup.sh: it only asks it. The gate (tools/verify.sh) does not
# call it - a schedule does not belong in the gate; whoever runs the daily report runs this first.
set -uo pipefail
cd "$(dirname "$0")/.."

DIR="${BACKUP_DIR:-/var/backups/mandrivnyk}"
OUT="${BACKUP_STATE_FILE:-storage/app/backup-state.tsv}"

answer="$(tools/backup.sh status 2>&1)"
code=$?

newest="$(LC_ALL=C ls -1 "$DIR"/db-*.sql.gz.enc 2>/dev/null | LC_ALL=C sort | tail -n1)"
if [ -n "$newest" ]; then copy="$(date -d "@$(stat -c %Y "$newest")" --iso-8601=seconds)"; else copy="none"; fi
if [ -f "$DIR/.offsite-ok" ] && [[ "$(cat "$DIR/.offsite-ok")" =~ ^[0-9]+$ ]]; then offsite="$(date -d "@$(cat "$DIR/.offsite-ok")" --iso-8601=seconds)"; else offsite="no"; fi
message="$(printf '%s' "$answer" | grep -E '^(FAIL|warn)' | tr '\n\t' ';;' | sed 's/;*$//')"

mkdir -p "$(dirname "$OUT")"
tmp="$OUT.$$"
printf '%s\t%s\t%s\t%s\t%s\n' "$(date --iso-8601=seconds)" "$copy" "$offsite" "$code" "$message" > "$tmp" && mv "$tmp" "$OUT"

printf '%s\n' "$answer"
exit "$code"
