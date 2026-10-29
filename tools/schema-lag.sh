#!/usr/bin/env bash
# P-552: how many migrations the schema dump does NOT contain yet. READS ONLY - it writes nothing, so
# the "tree" row of tools/verify.sh (P-397) cannot see it move. The dump itself is made by a person, with
# tools/schema-dump.sh (4 s); regenerating it inside the gate would rewrite a 118 KB tracked file DURING the
# run, which is exactly what turned "tree" red on 28.10.
#
#   tools/schema-lag.sh [migrations dir] [dump file]      # both default to the tree's own
#
# Output: the first line is the NUMBER (it is what verify.sh and the guard read), then one line per missing
# migration. Exit 2, and no number, when the dump cannot be read - "unknown" must never look like "0".
#
# HOW IT COUNTS, and why it is not a difference of two counts. Every migration name in the dump is taken
# from the `migrations` INSERT, whatever the year: the three framework ones start with `0001_01_01_`, and a
# pattern on `20…` skips them - the dump then seems to hold 153 names of 157 instead of 156, and the lag is
# overstated by three (found 2026-10-29). The lag is the names in the TREE that are not in the DUMP (a set
# difference), so a migration deleted from the tree cannot cancel one that is missing from the dump.
set -uo pipefail
cd "$(dirname "$0")/.."

dir="${1:-database/migrations}"
dump="${2:-database/schema/mariadb-schema.sql}"

if [[ ! -r "$dump" || ! -d "$dir" ]]; then echo "unknown" ; exit 2; fi

in_dump="$(sed -n '/^INSERT INTO `migrations`/,/;$/p' "$dump" | grep -oE "'[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]+_[a-z0-9_]+'" | tr -d "'" | LC_ALL=C sort -u)"
if [[ -z "$in_dump" ]]; then echo "unknown"; exit 2; fi
in_tree="$(cd "$dir" && ls -1 -- *.php 2>/dev/null | sed 's/\.php$//' | LC_ALL=C sort -u)"

missing="$(LC_ALL=C comm -13 <(printf '%s\n' "$in_dump") <(printf '%s\n' "$in_tree"))"
if [[ -z "$missing" ]]; then echo 0; else printf '%s\n' "$missing" | wc -l | tr -d ' '; printf '%s\n' "$missing"; fi
