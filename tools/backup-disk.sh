#!/usr/bin/env bash
# P-555: a set of copies onto the encrypted disk that the owner opens by hand (/mnt/backup), with a MANIFEST for every
# dump. (Not tools/backup.sh: that name is P-444's script of the server timer, with its own test; see the report of P-555.)
#
#   tools/backup-disk.sh            # one set: databases always, big files and the git bundle only when they changed
#
# Layout (the one the first, manual set of 2026-10-29 already has):
#   mandrivnyk/db/<id>/<name>.sql.zst + <name>.manifest.tsv     <id> = the date; a second set the same day = <date>-HHMMSS
#   mandrivnyk/files/<id>/legacy.tar.zst, legacy-data.tar.zst (+ .sig)        only when the content changed
#   mandrivnyk/repo/mandrivnyk-app-<id>.bundle (+ .sig)                       only when some ref moved
#   mandrivnyk/env/.env-<id>                                                  mode 600, only when it differs
#
# WHY A MANIFEST (the lesson of 29.10: a dump of a wrongly named database weighed 4 KB and looked like a file). The size
# proves nothing, so the manifest - every table with its row count - is read back FROM THE COMPRESSED FILE ON THE DISK,
# not from the live database, which may change while the dump runs. The dump is made with --skip-extended-insert (one row
# = one INSERT line), which is what makes the count exact. A dump with no tables, or with fewer tables than the same
# database had in the previous set, FAILS THE WHOLE SET with the name of the database; nothing of that set stays on disk.
#
# HOW A CHANGE OF THE BIG FILES IS FOUND (and why not by a hash of the content): the signature is the sha256 of the sorted
# list "path, size, mtime, type" of every entry (find -printf), about a second for the 3.8 GB tree against tens of seconds
# for hashing its bytes - and this runs every day. What it does not see: an edit that keeps both the size and the mtime
# (touch -r). The legacy copy is read-only (chmod a-w), and an update of it goes through rsync/cp, which moves mtimes.
#
# REFUSES (exit 3), writing NOTHING, when the destination is not a mount point (no directory is created on the system
# disk), or when a needed service is not running: it never starts or stops a service (legacy-db is shared, CLAUDE.md) -
# it names the command. Exit 1: a dump or a check failed. Exit 0: the set is written.
#
# SECRETS: no password in this file or in a command line. LUKS is opened by a person. The database password is read INSIDE
# the container from its own environment (MYSQL_PWD), the host side never sees it. The output holds names, sizes and
# counts - never a value of .env.
#
# THE TRACE ON THE HOST (P-572): a successful run appends one line to BACKUP_DISK_STATE_FILE - the ISO of the moment and
# the id of the set (`db/<ID>`). It is written in the repository's storage/app on the HOST, never on the disk, because the
# disk is unmounted most of the time and the daily report must still be able to say when the last copy was made.
#
# Environment (all optional): BACKUP_DEST (/mnt/backup) BACKUP_SOURCE_ROOT (parent of the repository) BACKUP_KEEP_DAYS (30)
#   BACKUP_COMPOSE (extra `docker compose` arguments)  BACKUP_DISK_STATE_FILE (storage/app/backup-disk-state.tsv)
#   BACKUP_APP_SERVICE/DB/USER/PASSVAR   mariadb / mandrivnyk_app / root / MARIADB_ROOT_PASSWORD
#   BACKUP_LEGACY_SERVICE/USER/PASSVAR   legacy-db / legacy_ro / LEGACY_DB_RO_PASSWORD
#   BACKUP_LEGACY_PROKAT_DB / BACKUP_LEGACY_SHOP_DB   prokat / mandrivnyk
set -uo pipefail
# Byte order everywhere (in en_US the hyphen is ignored when sorting). And NOT the order of a glob over whole paths either: see
# by_id below - both were found on the real runs of P-555, where a 3.6 GB archive was rewritten for nothing.
export LC_ALL=C
cd "$(dirname "$0")/.."
REPO="$PWD"

DEST="${BACKUP_DEST:-/mnt/backup}"
BASE="$DEST/mandrivnyk"
SRC_ROOT="${BACKUP_SOURCE_ROOT:-$(dirname "$REPO")}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-30}"
# shellcheck disable=SC2206
COMPOSE=(docker compose --profile legacy ${BACKUP_COMPOSE:-})
APP_SVC="${BACKUP_APP_SERVICE:-mariadb}"
LEG_SVC="${BACKUP_LEGACY_SERVICE:-legacy-db}"

# label | service | database | user | name of the password variable INSIDE the container | extra dump options
SOURCES=(
  "mandrivnyk_app|$APP_SVC|${BACKUP_APP_DB:-mandrivnyk_app}|${BACKUP_APP_USER:-root}|${BACKUP_APP_PASSVAR:-MARIADB_ROOT_PASSWORD}|--routines --events"
  "legacy-prokat|$LEG_SVC|${BACKUP_LEGACY_PROKAT_DB:-prokat}|${BACKUP_LEGACY_USER:-legacy_ro}|${BACKUP_LEGACY_PASSVAR:-LEGACY_DB_RO_PASSWORD}|"
  "legacy-mandrivnyk|$LEG_SVC|${BACKUP_LEGACY_SHOP_DB:-mandrivnyk}|${BACKUP_LEGACY_USER:-legacy_ro}|${BACKUP_LEGACY_PASSVAR:-LEGACY_DB_RO_PASSWORD}|"
)
# Runs INSIDE the container: $1 user, $2 NAME of the password variable, $3 database, $4 extra options. Only --single-transaction:
# no table is locked on the working database.
DUMP_SNIPPET='MYSQL_PWD="$(printenv "$2")"; export MYSQL_PWD; exec mariadb-dump -u"$1" --single-transaction --quick --skip-extended-insert --hex-blob $4 "$3"'

say() { printf '%s\n' "$*"; }
refuse() { printf 'REFUSED  %s\n' "$*" >&2; exit 3; }
fail() { printf 'FAIL  %s\n' "$*" >&2; }

# The paths that exist, oldest first, ordered by the ID inside the name (2026-10-29 < 2026-10-29-131346), not by the whole path:
# a glob compares whole paths, and there "…29-1313…" sorts BEFORE "…29/…" and "…29.bundle" (the hyphen, 0x2D, is below "/" and ".").
by_id() {
  local f id
  for f in "$@"; do
    [ -e "$f" ] || continue
    id="$(printf '%s' "$f" | grep -oE '[0-9]{4}-[0-9]{2}-[0-9]{2}(-[0-9]{6})?' | tail -n1)"
    printf '%s\t%s\n' "$id" "$f"
  done | LC_ALL=C sort -t "$(printf '\t')" -k1,1 | cut -f2-
}
newest_of() { by_id "$@" | tail -n1; }

# "table<TAB>rows" for every base table of a mariadb-dump stream, sorted.
manifest_of_stream() {
  awk '
    /^CREATE TABLE `/ { s = $0; sub(/^CREATE TABLE `/, "", s); sub(/`.*/, "", s); if (!(s in t)) t[s] = 0; next }
    /^INSERT INTO `/  { s = $0; sub(/^INSERT INTO `/, "", s); sub(/`.*/, "", s); t[s]++ }
    END { for (k in t) printf "%s\t%d\n", k, t[k] }' | LC_ALL=C sort
}

# --- 0. refusals: nothing is written before these pass -----------------------------------------------------------------
for tool in zstd docker git tar find sha256sum; do
  command -v "$tool" >/dev/null 2>&1 || refuse "the tool '$tool' is not installed"
done
mountpoint -q -- "$DEST" 2>/dev/null || refuse "$DEST is not a mounted disk (open it: cryptsetup luksOpen + mount, see README on the disk). Nothing was written, nothing was created."
[ -w "$DEST" ] || refuse "$DEST is mounted but not writable for this user"

probe() { # <service> <how to start it>
  "${COMPOSE[@]}" exec -T "$1" true </dev/null >/dev/null 2>&1 || refuse "the service '$1' is not running. This script does not start services; start it yourself: $2"
}
probe "$APP_SVC" "docker compose up -d $APP_SVC"
probe "$LEG_SVC" "docker compose --profile legacy up -d $LEG_SVC"

# --- 1. set id, and the previous set -----------------------------------------------------------------------------------
mkdir -p "$BASE/db" "$BASE/files" "$BASE/repo" "$BASE/env" || refuse "cannot create the folders under $BASE"
ID="$(date +%F)"
# a second set the same day gets the time; two within one second (a rerun, a test) wait for the next second, never overwrite
if [ -e "$BASE/db/$ID" ] || [ -e "$BASE/db/.partial-$ID" ]; then
  ID="$ID-$(date +%H%M%S)"
  while [ -e "$BASE/db/$ID" ] || [ -e "$BASE/db/.partial-$ID" ]; do sleep 1; ID="$(date +%F-%H%M%S)"; done
fi
PREV="$(newest_of "$BASE"/db/[0-9]*)"   # the newest by the ID in the name
STAGE="$BASE/db/.partial-$ID"
rm -rf -- "$STAGE"; mkdir -p "$STAGE" || { fail "cannot create $STAGE"; exit 1; }
ERR="$(mktemp)"; trap 'rm -f "$ERR"' EXIT

# --- 2. the databases --------------------------------------------------------------------------------------------------
bad=0
declare -A TABLES ROWS
for src in "${SOURCES[@]}"; do
  IFS='|' read -r label svc db user passvar extra <<<"$src"
  out="$STAGE/$label.sql.zst"
  "${COMPOSE[@]}" exec -T "$svc" sh -c "$DUMP_SNIPPET" sh "$user" "$passvar" "$db" "$extra" </dev/null 2>"$ERR" | zstd -q -T2 -3 -c > "$out"
  rc=("${PIPESTATUS[@]}")
  if [ "${rc[0]}" -ne 0 ] || [ "${rc[1]}" -ne 0 ]; then
    fail "database '$db' ($label): the dump failed (exit codes ${rc[*]}). $(head -c 400 "$ERR" | tr '\n' ' ')"; bad=1; continue
  fi
  zstd -dc -- "$out" | manifest_of_stream > "$STAGE/$label.manifest.tsv"
  rc=("${PIPESTATUS[@]}")
  if [ "${rc[0]}" -ne 0 ] || [ "${rc[1]}" -ne 0 ]; then fail "database '$db' ($label): the dump cannot be read back (exit codes ${rc[*]})"; bad=1; continue; fi
  TABLES[$label]="$(wc -l < "$STAGE/$label.manifest.tsv")"
  ROWS[$label]="$(awk -F'\t' '{ s += $2 } END { print s + 0 }' "$STAGE/$label.manifest.tsv")"
  if [ "${TABLES[$label]}" -eq 0 ]; then
    fail "database '$db' ($label): the dump holds ZERO tables (it weighs $(stat -c %s "$out") bytes) - the set is not written"; bad=1; continue
  fi
  if [ -n "$PREV" ]; then
    if [ -f "$PREV/$label.manifest.tsv" ]; then before="$(wc -l < "$PREV/$label.manifest.tsv")"
    elif [ -f "$PREV/$label.sql.zst" ]; then before="$(zstd -dc -- "$PREV/$label.sql.zst" | manifest_of_stream | wc -l)"
    else before=0; fi
    if [ "${TABLES[$label]}" -lt "$before" ]; then
      fail "database '$db' ($label): the dump holds ${TABLES[$label]} tables, the previous set ($(basename "$PREV")) had $before - the set is not written"; bad=1; continue
    fi
  fi
done
if [ "$bad" -ne 0 ]; then rm -rf -- "$STAGE"; fail "no set was written; the previous one is untouched"; exit 1; fi
mv -- "$STAGE" "$BASE/db/$ID" || { fail "cannot put the set in place"; exit 1; }
say "ok    databases -> db/$ID"
for src in "${SOURCES[@]}"; do
  IFS='|' read -r label _ <<<"$src"
  say "        $label: ${TABLES[$label]} tables, ${ROWS[$label]} rows, $(du -h "$BASE/db/$ID/$label.sql.zst" | cut -f1)"
done

# --- 3. big files: only when the content changed -----------------------------------------------------------------------
tree_signature() { # <directory under SRC_ROOT>
  ( cd "$SRC_ROOT" && find "$1" -printf '%p\t%s\t%T@\t%y\n' | LC_ALL=C sort | sha256sum | cut -d' ' -f1 )
}
FILES_NOTE=()
archive() { # <name> [<path-under-SRC_ROOT>]  -> files/<ID>/<name>.tar.zst, when the tree differs from the last archive (path defaults to name)
  local name="$1" path="${2:-$1}" sig last
  [ -d "$SRC_ROOT/$path" ] || { say "skip  $name: $SRC_ROOT/$path does not exist"; FILES_NOTE+=("$name: no source"); return; }
  sig="$(tree_signature "$path")" || { fail "cannot list $SRC_ROOT/$path"; bad=1; return; }
  last="$(newest_of "$BASE"/files/*/"$name".tar.zst)"
  if [ -n "$last" ] && [ -f "$last.sig" ] && [ "$(cat "$last.sig")" = "$sig" ]; then
    say "same  $name unchanged since $(basename "$(dirname "$last")"): not rewritten ($(du -h "$last" | cut -f1))"
    FILES_NOTE+=("$name: unchanged, in files/$(basename "$(dirname "$last")")"); return
  fi
  mkdir -p "$BASE/files/$ID"
  local target="$BASE/files/$ID/$name.tar.zst"
  tar -C "$SRC_ROOT" -cf - "$path" 2>"$ERR" | zstd -q -T0 -3 -c > "$target.partial"
  local rc=("${PIPESTATUS[@]}")
  if [ "${rc[0]}" -ne 0 ] || [ "${rc[1]}" -ne 0 ] || ! zstd -tq -- "$target.partial" 2>/dev/null; then
    rm -f -- "$target.partial"; fail "$name: the archive failed (exit codes ${rc[*]}) $(head -c 300 "$ERR" | tr '\n' ' ')"; bad=1; return
  fi
  mv -- "$target.partial" "$target"; printf '%s\n' "$sig" > "$target.sig"
  say "ok    $name -> files/$ID/$name.tar.zst ($(du -h "$target" | cut -f1)), content changed"
  FILES_NOTE+=("$name: written to files/$ID ($(du -h "$target" | cut -f1))")
}

archive uploads app/storage/app
# the git bundle: all branches; written only when some ref moved
refsig="$(git for-each-ref --format='%(refname) %(objectname)' | sha256sum | cut -d' ' -f1)"
lastb="$(newest_of "$BASE"/repo/mandrivnyk-app-*.bundle)"
if [ -n "$lastb" ] && [ -f "$lastb.sig" ] && [ "$(cat "$lastb.sig")" = "$refsig" ]; then
  say "same  git bundle unchanged since $(basename "$lastb"): not rewritten"; FILES_NOTE+=("bundle: unchanged, $(basename "$lastb")")
else
  bt="$BASE/repo/mandrivnyk-app-$ID.bundle"
  if git bundle create "$bt.partial" --all >/dev/null 2>"$ERR" && git bundle verify "$bt.partial" >/dev/null 2>&1; then
    mv -- "$bt.partial" "$bt"; printf '%s\n' "$refsig" > "$bt.sig"; say "ok    git bundle -> repo/$(basename "$bt") ($(du -h "$bt" | cut -f1))"
    FILES_NOTE+=("bundle: $(basename "$bt")")
  else rm -f -- "$bt.partial"; fail "git bundle failed $(head -c 300 "$ERR" | tr '\n' ' ')"; bad=1; fi
fi

# .env: copied (owner's decision 29.10), mode 600, only when it differs from the newest copy. The content is never printed.
laste="$(newest_of "$BASE"/env/.env-*)"
if [ ! -f "$REPO/.env" ]; then say "skip  .env: there is none here"
elif [ -n "$laste" ] && cmp -s -- "$REPO/.env" "$laste"; then say "same  .env unchanged since $(basename "$laste")"; FILES_NOTE+=(".env: unchanged, $(basename "$laste")")
else
  ( umask 077; cp -- "$REPO/.env" "$BASE/env/.env-$ID" ) && chmod 600 -- "$BASE/env/.env-$ID" && { say "ok    .env -> env/.env-$ID (mode 600)"; FILES_NOTE+=(".env: env/.env-$ID, mode 600"); } || { fail "cannot copy .env"; bad=1; }
fi

# --- 4. old sets go by a rule - and the NEWEST of each kind never does ------------------------------------------------
[[ "$KEEP_DAYS" =~ ^[0-9]+$ ]] || KEEP_DAYS=30
cutoff="$(date -d "-$KEEP_DAYS days" +%F)"
PRUNED=0
prune_group() { # <paths in byte order of the name…>: all but the last that are older than the cutoff, with their .sig
  local -a items=("$@"); local n=${#items[@]} i p d
  for ((i = 0; i < n - 1; i++)); do   # the last element (the newest) is never a candidate
    p="${items[$i]}"
    d="$(printf '%s' "$p" | grep -oE '[0-9]{4}-[0-9]{2}-[0-9]{2}' | tail -n1)"
    [ -n "$d" ] || continue
    if [[ "$d" < "$cutoff" ]]; then
      case "$p" in "$BASE"/*) rm -rf -- "$p" "$p.sig"; PRUNED=$((PRUNED + 1)); say "prune $p (older than $KEEP_DAYS days; a newer one remains)";; esac
    fi
  done
}
prune_glob() { local -a g=(); local f; while IFS= read -r f; do [ -n "$f" ] && g+=("$f"); done < <(by_id "$@"); [ "${#g[@]}" -gt 0 ] && prune_group "${g[@]}"; return 0; }
prune_glob "$BASE"/db/[0-9]*
prune_glob "$BASE"/files/*/uploads.tar.zst
prune_glob "$BASE"/files/*/legacy.tar.zst
prune_glob "$BASE"/files/*/legacy-data.tar.zst
prune_glob "$BASE"/repo/mandrivnyk-app-*.bundle
prune_glob "$BASE"/env/.env-*
for d in "$BASE"/files/[0-9]*; do [ -d "$d" ] && rmdir -- "$d" 2>/dev/null; done

# --- 5. README on the disk: a block between markers is replaced on every run, the rest of the text is the owner's ----------
README="$DEST/README.md"
block="$(mktemp)"
{
  echo '<!-- backup-disk:begin -->'
  echo "## Остання копія: $(date '+%Y-%m-%d %H:%M') (набір db/$ID, tools/backup-disk.sh, P-555)"
  echo
  for src in "${SOURCES[@]}"; do IFS='|' read -r label _ <<<"$src"; echo "- \`db/$ID/$label.sql.zst\`: ${TABLES[$label]} таблиць, ${ROWS[$label]} рядків (маніфест поруч: \`$label.manifest.tsv\`)"; done
  for n in "${FILES_NOTE[@]}"; do echo "- $n"; done
  echo
  echo 'Якщо диск загубився або його вкрали — ключі з `env/` (Нова пошта, Telegram) перевипускаються.'
  echo 'Доведення відновленням: `tools/backup-restore-check.sh` (раз на місяць).'
  echo '<!-- backup-disk:end -->'
} > "$block"
tmp="$DEST/.README.md.new"
if [ -f "$README" ] && grep -q '<!-- backup-disk:begin -->' "$README"; then
  awk -v blockfile="$block" '
    /<!-- backup-disk:begin -->/ { while ((getline line < blockfile) > 0) print line; skip = 1; next }
    /<!-- backup-disk:end -->/ { skip = 0; next }
    !skip { print }' "$README" > "$tmp"
else
  { [ -f "$README" ] && cat "$README" && echo; cat "$block"; } > "$tmp"
fi
mv -- "$tmp" "$README"; rm -f "$block"
say "ok    README.md on the disk updated"

if [ "$bad" -ne 0 ]; then fail "the databases are in the set, but a file step failed (see above)"; exit 1; fi

# --- 6. the trace on the HOST: the disk is away most of the time, so the daily report cannot answer «is there a copy» by
# looking at it (P-572). Only a run that got this far - the whole set written - appends its line; a failed run leaves the
# previous one, and that one stays true: «the last successful copy was made then». The file lives in the repository's
# storage/app on the HOST (git-ignored), never on the disk, so it outlives the unmount. Read by tools/backup-state.sh.
STATE="${BACKUP_DISK_STATE_FILE:-$REPO/storage/app/backup-disk-state.tsv}"
if mkdir -p "$(dirname "$STATE")" 2>/dev/null && printf '%s\tcopy\tdb/%s\n' "$(date --iso-8601=seconds)" "$ID" >> "$STATE"; then
  say "ok    the host was told about this set: copy db/$ID -> $STATE"
else
  say "warn  the set is on the disk, but the host trace could not be written ($STATE): the daily report will keep saying what it said before"
fi
say "done  set $ID written; $PRUNED old item(s) pruned"
