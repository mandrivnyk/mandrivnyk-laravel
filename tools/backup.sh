#!/usr/bin/env bash
# P-444: the backup of the server, its carrying off the machine and the proof that it restores (docs/backups.md).
#
#   tools/backup.sh init-key         # once: creates the key file (mode 600); prints its PATH, never the key
#   tools/backup.sh run              # database + .env + private files, encrypted; rotate; carry off (the timer runs this)
#   tools/backup.sh restore-check    # restore the newest copy into a SCRATCH database and compare the counts
#   tools/backup.sh status           # is there a fresh copy, and did it reach the other machine (exit 1 if not)
#
# Runs on the HOST of the server, in the repository root (the same place as tools/deploy-check.sh).
# It READS the working database (mariadb-dump) and WRITES only into BACKUP_DIR - and, for restore-check, into a scratch
# database whose name must start with mandrivnyk_app_test_restore. It refuses any other name, so it cannot reach the
# working database even by a typing mistake. It prints names, sizes and counts, never a value of the .env.
#
# Environment (all optional except BACKUP_REMOTE, which is the owner's decision - docs/backups.md, section 3):
#   BACKUP_DIR           where the copies lie on this machine, default /var/backups/mandrivnyk
#   BACKUP_KEY_FILE      the encryption key, default /etc/mandrivnyk/backup.key. A COPY of it must live OFF this server
#                        (a password manager of the owner): a copy encrypted with a key that died with the machine is no copy.
#   BACKUP_REMOTE        an rsync destination on ANOTHER machine, e.g. user@host:mandrivnyk-backups  (empty = not carried off)
#   BACKUP_KEEP_DAYS     how long a copy is kept, default 30
#   BACKUP_COMPOSE       extra arguments for every `docker compose` call (a rehearsal MUST set -p, see deploy-check.sh)
#   BACKUP_RESTORE_SERVICE   the MariaDB service to restore into, default mariadb-test (a separate in-memory instance);
#                        on the server, which has no such service, set it to mariadb
#   BACKUP_RESTORE_DB    the scratch database, default mandrivnyk_app_test_restorecheck
set -uo pipefail
cd "$(dirname "$0")/.."

DIR="${BACKUP_DIR:-/var/backups/mandrivnyk}"
KEY="${BACKUP_KEY_FILE:-/etc/mandrivnyk/backup.key}"
REMOTE="${BACKUP_REMOTE:-}"
KEEP="${BACKUP_KEEP_DAYS:-30}"
RSVC="${BACKUP_RESTORE_SERVICE:-mariadb-test}"
RDB="${BACKUP_RESTORE_DB:-mandrivnyk_app_test_restorecheck}"
# shellcheck disable=SC2206
COMPOSE=(docker compose ${BACKUP_COMPOSE:-})
# The tables whose rows are counted: the ones the owner would miss first, plus the migrations as a check of the schema.
COUNTED=(orders clients order_items migrations)

die() { printf 'FAIL  %s\n' "$1" >&2; exit 1; }
say() { printf '%s\n' "$1"; }

enc() { openssl enc -aes-256-cbc -pbkdf2 -salt -pass "file:$KEY"; }
dec() { openssl enc -d -aes-256-cbc -pbkdf2 -pass "file:$KEY"; }

need_key() { [ -r "$KEY" ] || die "the key file $KEY is missing or unreadable (tools/backup.sh init-key)"; }

# Row counts of the working database, as `table=n` lines. Read only.
counts() {
    local sql="" t
    for t in "${COUNTED[@]}"; do sql+="select '$t', count(*) from \`$t\` union all "; done
    sql+="select 'tables', count(*) from information_schema.tables where table_schema = database()"
    "${COMPOSE[@]}" exec -T mariadb sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -N "$MARIADB_DATABASE" -e "$0"' "$sql" \
        | awk '{print $1 "=" $2}'
}

cmd_init_key() {
    [ -e "$KEY" ] && die "$KEY exists already; it is not overwritten (a new key makes the old copies unreadable)"
    mkdir -p "$(dirname "$KEY")" || die "cannot create $(dirname "$KEY")"
    ( umask 077 && openssl rand -base64 48 > "$KEY" ) || die "cannot write $KEY"
    say "key written to $KEY (mode 600). Put a COPY of it where the server is not - the owner's password manager."
}

cmd_run() {
    need_key
    mkdir -p "$DIR" || die "cannot create $DIR"
    local stamp; stamp="$(date -u +%Y%m%dT%H%M%SZ)"
    local before after
    before="$(counts)" || die "cannot count the rows (is the mariadb service up?)"

    # 1. the database. Written to a .partial name and renamed only when every stage of the pipe succeeded.
    "${COMPOSE[@]}" exec -T mariadb sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --events "$MARIADB_DATABASE"' \
        | gzip -9 | enc > "$DIR/db-$stamp.sql.gz.enc.partial"
    local rc=("${PIPESTATUS[@]}")
    if [ "${rc[0]}" -ne 0 ] || [ "${rc[1]}" -ne 0 ] || [ "${rc[2]}" -ne 0 ]; then
        rm -f "$DIR/db-$stamp.sql.gz.enc.partial"; die "the dump failed (exit codes ${rc[*]})"
    fi
    after="$(counts)" || die "cannot count the rows after the dump"
    mv "$DIR/db-$stamp.sql.gz.enc.partial" "$DIR/db-$stamp.sql.gz.enc"
    # The counts are taken just BEFORE and just AFTER the dump (an order may arrive meanwhile); the restore must land on one of them.
    { echo "# before"; echo "$before"; echo "# after"; echo "$after"; } > "$DIR/db-$stamp.counts"

    # 2. the .env and the private files, encrypted: the first holds secrets, the second sheets with customers' data.
    if [ -f .env ]; then enc < .env > "$DIR/env-$stamp.enc"; else say "warn  no .env here - not saved"; fi
    if [ -d storage/app/private ]; then
        tar -C storage/app -czf - --exclude='private/livewire-tmp' private | enc > "$DIR/private-$stamp.tar.gz.enc"
    fi

    # 3. rotation: what is older than KEEP days goes (of the files of this script only).
    find "$DIR" -maxdepth 1 -type f \( -name 'db-*' -o -name 'env-*.enc' -o -name 'private-*.enc' \) -mtime +"$KEEP" -delete

    say "ok    $(ls "$DIR"/db-*.sql.gz.enc | wc -l) database copies in $DIR, newest db-$stamp.sql.gz.enc ($(du -h "$DIR/db-$stamp.sql.gz.enc" | cut -f1))"

    # 4. off the machine. A copy on the same disk does not save from the loss of the disk.
    if [ -z "$REMOTE" ]; then
        say "warn  BACKUP_REMOTE is empty: the copy lies on THIS machine only"
        rm -f "$DIR/.offsite-ok"
        exit 2
    fi
    rsync -a --mkpath --delete -e "ssh -o BatchMode=yes" "$DIR/" "$REMOTE/db/" || { rm -f "$DIR/.offsite-ok"; die "carrying off to $REMOTE failed"; }
    # The uploaded images (public, not secret) are carried as they are; no --delete: a file removed here is not removed there.
    if [ -d storage/app/public ]; then
        rsync -a --mkpath -e "ssh -o BatchMode=yes" storage/app/public/ "$REMOTE/files/public/" || { rm -f "$DIR/.offsite-ok"; die "carrying off the files to $REMOTE failed"; }
    fi
    date -u +%s > "$DIR/.offsite-ok"
    say "ok    carried off to $REMOTE"
}

cmd_restore_check() {
    need_key
    case "$RDB" in
        mandrivnyk_app_test_restore*) ;;
        *) die "BACKUP_RESTORE_DB must start with mandrivnyk_app_test_restore (got a name that could be a real database)" ;;
    esac
    local file="${1:-$(ls -1 "$DIR"/db-*.sql.gz.enc 2>/dev/null | sort | tail -n1)}"
    [ -n "$file" ] && [ -f "$file" ] || die "no copy to restore in $DIR"
    local manifest="${file%.sql.gz.enc}.counts"
    [ -f "$manifest" ] || die "no counts file $manifest beside the copy"
    local sh_root='mariadb -uroot -p"$MARIADB_ROOT_PASSWORD"'
    local t0=$SECONDS
    say "restoring $(basename "$file") into $RDB on service $RSVC"
    "${COMPOSE[@]}" exec -T "$RSVC" sh -c "$sh_root -e 'DROP DATABASE IF EXISTS \`$RDB\`; CREATE DATABASE \`$RDB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_uca1400_ai_ci'" || die "cannot create $RDB"
    dec < "$file" | gunzip | "${COMPOSE[@]}" exec -T "$RSVC" sh -c "$sh_root \"$RDB\""
    local rc=("${PIPESTATUS[@]}")
    if [ "${rc[0]}" -ne 0 ] || [ "${rc[1]}" -ne 0 ] || [ "${rc[2]}" -ne 0 ]; then die "the restore failed (exit codes ${rc[*]})"; fi
    local took=$((SECONDS - t0)) sql="" t
    for t in "${COUNTED[@]}"; do sql+="select '$t', count(*) from \`$t\` union all "; done
    sql+="select 'tables', count(*) from information_schema.tables where table_schema = '$RDB'"
    local got; got="$("${COMPOSE[@]}" exec -T "$RSVC" sh -c "$sh_root -N \"$RDB\" -e \"\$0\"" "$sql" | awk '{print $1 "=" $2}')" || die "cannot count the restored rows"
    local before after; before="$(sed -n '/^# before/,/^# after/p' "$manifest" | grep -v '^#')"; after="$(sed -n '/^# after/,$p' "$manifest" | grep -v '^#')"
    say "-- restored  | taken before the dump | taken after the dump"
    paste -d'|' <(echo "$got") <(echo "$before") <(echo "$after") | sed 's/|/   |   /g'
    local verdict=0
    if [ "$got" = "$before" ] || [ "$got" = "$after" ]; then say "ok    the counts match ($took s from the start of the restore to the counts)"; else say "FAIL  the counts differ"; verdict=1; fi
    if [ "${BACKUP_KEEP_RESTORED:-0}" != "1" ]; then
        "${COMPOSE[@]}" exec -T "$RSVC" sh -c "$sh_root -e 'DROP DATABASE \`$RDB\`'" || say "warn  could not drop $RDB"
    fi
    exit $verdict
}

cmd_status() {
    local newest; newest="$(ls -1 "$DIR"/db-*.sql.gz.enc 2>/dev/null | sort | tail -n1)"
    [ -n "$newest" ] || die "no copy in $DIR"
    local age=$(( $(date +%s) - $(stat -c %Y "$newest") ))
    local bad=0
    if [ "$age" -gt $((26 * 3600)) ]; then say "FAIL  newest copy is $((age / 3600)) h old (more than 26)"; bad=1; else say "ok    newest copy is $((age / 3600)) h old"; fi
    if [ ! -f "$DIR/.offsite-ok" ]; then say "FAIL  the last run did not carry the copy off the machine"; bad=1
    else
        local oage=$(( $(date +%s) - $(cat "$DIR/.offsite-ok") ))
        if [ "$oage" -gt $((26 * 3600)) ]; then say "FAIL  last carry-off $((oage / 3600)) h ago"; bad=1; else say "ok    last carry-off $((oage / 3600)) h ago"; fi
    fi
    exit $bad
}

case "${1:-}" in
    init-key) cmd_init_key ;;
    run) cmd_run ;;
    restore-check) shift; cmd_restore_check "$@" ;;
    status) cmd_status ;;
    *) sed -n '2,9p' "$0"; exit 64 ;;
esac
