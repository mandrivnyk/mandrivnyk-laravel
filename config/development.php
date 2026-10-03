<?php

/**
 * P-81 / ADR 0030: where the Розробка screen reads from. Two paths, both under
 * docs/tasks; they are settings only so that tests can point at a fixture set.
 */
return [
    'tasks_dir' => base_path('docs/tasks'),
    'dates_file' => base_path('docs/tasks/DATES.tsv'),
    // P-82: the declared module list, written by hand and only read by the screen.
    'milestones_file' => base_path('docs/tasks/MILESTONES.md'),
    // P-88: where hashes and file paths on the screen lead. A ready HTTPS address with no
    // trailing slash, e.g. https://github.com/<owner>/<repo>; the container has no git to
    // derive it from. Empty means no links, only text.
    'repo_url' => env('DEVELOPMENT_REPO_URL'),
    'repo_branch' => env('DEVELOPMENT_REPO_BRANCH', 'main'),
];
