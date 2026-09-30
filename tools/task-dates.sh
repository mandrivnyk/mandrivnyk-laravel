#!/usr/bin/env bash
# docs/tasks/M-03-tasks-report.md: dates of the task cards from git history.
#
# Runs on the HOST: the `app` container has no git, and the PHP command
# `docs:tasks:report` must not call it. Prints one line per card, tab-separated:
#
#   <ID> <date of the first commit that added the file> <date of the first commit
#   where the file has "Статус: done"> <number of commits touching the file>
#
# The third field is empty while the card is not closed. Dates are YYYY-MM-DD
# (author date). Usage:
#
#   tools/task-dates.sh > /tmp/task-dates.tsv
#   docker compose exec app php artisan docs:tasks:report --dates=/tmp/task-dates.tsv
#
# The file is derived and is not committed; the report is. (Note: the app
# container sees the repository directory, not the host's /tmp: write the file
# inside the repository, e.g. storage/app/task-dates.tsv, which is ignored.)
set -euo pipefail

repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
tasks="docs/tasks"

cd "$repo"

for path in "$tasks"/[A-Z]-[0-9][0-9]-*.md; do
    file="$(basename "$path")"
    id="${file:0:4}"

    created="$(git log --diff-filter=A --format=%as -- "$path" | tail -n 1)"
    commits="$(git log --format=%H -- "$path" | wc -l | tr -d ' ')"

    closed=""
    while read -r hash date; do
        if git show "$hash:$path" 2>/dev/null | grep -qE '^Статус:[[:space:]]*done'; then
            closed="$date"
            break
        fi
    done < <(git log --reverse --format='%H %as' -- "$path")

    printf '%s\t%s\t%s\t%s\n' "$id" "$created" "$closed" "$commits"
done
