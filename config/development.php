<?php

/**
 * P-81 / ADR 0030: where the Розробка screen reads from. Two paths, both under
 * docs/tasks; they are settings only so that tests can point at a fixture set.
 */
return [
    'tasks_dir' => base_path('docs/tasks'),
    'dates_file' => base_path('docs/tasks/DATES.tsv'),
    // M-14: what the button on the screen writes. A second file on purpose: DATES.tsv is a
    // committed artefact, needed on a fresh machine where nobody has pressed anything yet,
    // and writing to it from the panel would leave the tree dirty after every press. The
    // screen reads whichever of the two is newer and says which one it is.
    //
    // Scoped to the environment on purpose: a file a person pressed into existence must not
    // reach a test run. Without that, pressing the button once makes the fixtures of the
    // screen's own tests lose to the real repository data, and six of them go red for a
    // reason nothing on screen explains.
    'dates_file_fresh' => storage_path('app/task-dates'.(env('APP_ENV') === 'testing' ? '-testing' : '').'.tsv'),
    // M-14: the script the button runs. It needs git and the repository, and is read-only.
    'dates_script' => base_path('tools/task-dates.sh'),
    // P-82: the declared module list, written by hand and only read by the screen.
    'milestones_file' => base_path('docs/tasks/MILESTONES.md'),
    // P-88: where hashes and file paths on the screen lead. A ready HTTPS address with no
    // trailing slash, e.g. https://github.com/<owner>/<repo>; the container has no git to
    // derive it from. Empty means no links, only text.
    'repo_url' => env('DEVELOPMENT_REPO_URL'),
    'repo_branch' => env('DEVELOPMENT_REPO_BRANCH', 'main'),
    // P-373: the repository whose `main` is compared with `origin/main` for the lag counter.
    // A setting only so that tests can point at a throwaway repository.
    'git_root' => base_path(),
    // P-399: the directory whose test files the screen lists. A setting only so that a test can point at a throwaway tree.
    'tests_dir' => base_path('tests'),
    // P-510: the daily reports the screen reads (and never writes, ADR 0030 §1). A setting only so that
    // a test can point at a throwaway directory and prove the screen really reads the files.
    'daily_dir' => base_path('docs/daily'),
];
