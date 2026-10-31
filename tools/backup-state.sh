#!/usr/bin/env bash
# P-559, repointed by P-572: leaves the state of the MANUAL DISK where the CONTAINER can read it.
#
# The daily report (docs:day) runs inside the app container; the copies lie on the encrypted disk the owner opens by hand
# (tools/backup-disk.sh, P-555), and that disk is UNMOUNTED most of the time. So «is there a copy» cannot be answered by
# looking at a directory - when the disk is away, neither the container nor the host sees one. The answer is read from the
# trace the disk's own runs leave on the HOST (BACKUP_DISK_STATE_FILE, storage/app/backup-disk-state.tsv by default): one
# appended line per SUCCESSFUL run, which outlives the unmount. This script turns that trace into the one line the report
# already reads - the same «host writes, container reads» as test-runs.tsv, task-dates.tsv and legacy-db-origin.jsonl -
# and the report only READS it.
#
# Until P-572 it scanned the directory of the nightly timer of P-444 instead - a timer that is not installed on this
# machine and whose directory does not exist here - so the report said «НЕМАЄ: жодної копії» while a proven set lay on
# the disk. That path is not named here any more, by the card's own demand: the only place it may be read from is the
# script that owns it. P-444 itself is untouched - tools/backup.sh and its systemd units stay in the repository for
# whenever the automatic arm is revived, and then the report may show both arms (that is another card).
#
#   tools/backup-state.sh            # read the trace, record it, print what it says; exit 1 = something is missing
#
# One line, tab-separated, into BACKUP_STATE_FILE (storage/app/backup-state.tsv by default):
#   checked(ISO, with zone)  copy(ISO of the disk's last copy, or `none`)  offsite(ISO of the last PROVEN RESTORE, or `no`)  exit  message
# `exit`/`message` are the health of the disk's last run: 1 when there is no copy at all, when no restore was ever proven,
# or when the proof names an OLDER set than the newest copy - the set id is in the trace, so that is read, not guessed.
# It copies nothing, mounts nothing and touches no disk: it reads one text file and writes another.
set -uo pipefail
cd "$(dirname "$0")/.."

DISK="${BACKUP_DISK_STATE_FILE:-storage/app/backup-disk-state.tsv}"
OUT="${BACKUP_STATE_FILE:-storage/app/backup-state.tsv}"

# The LAST line of a kind (`copy` or `restore`): the trace is appended to, never rewritten, so the last one is the newest.
last_of() { [ -f "$DISK" ] || return 0; awk -F'\t' -v kind="$1" '$2 == kind { line = $0 } END { if (line != "") print line }' "$DISK"; }
field() { printf '%s' "$1" | cut -f"$2"; }

copy_line="$(last_of copy)"
restore_line="$(last_of restore)"

code=0
message=""
if [ -z "$copy_line" ]; then
    copy="none"; offsite="no"; code=1
    message="слід диска порожній: жодного успішного прогону tools/backup-disk.sh"
else
    copy="$(field "$copy_line" 1)"
    copied_set="$(field "$copy_line" 3)"
    if [ -z "$restore_line" ]; then
        offsite="no"; code=1
        message="відновлення з диска ще не доводили: tools/backup-restore-check.sh"
    else
        offsite="$(field "$restore_line" 1)"
        proven_set="$(field "$restore_line" 3)"
        if [ "$proven_set" != "$copied_set" ]; then
            code=1
            message="доведено відновлення набору $proven_set, а остання копія — $copied_set: tools/backup-restore-check.sh"
        fi
    fi
fi

mkdir -p "$(dirname "$OUT")"
tmp="$OUT.$$"
printf '%s\t%s\t%s\t%s\t%s\n' "$(date --iso-8601=seconds)" "$copy" "$offsite" "$code" "$message" > "$tmp" && mv "$tmp" "$OUT"

printf 'copy      %s\n' "${copy_line:-none: tools/backup-disk.sh has not finished successfully yet}"
printf 'restore   %s\n' "${restore_line:-none: tools/backup-restore-check.sh has not proven a set yet}"
[ -n "$message" ] && printf '%s\n' "$message"
exit "$code"
