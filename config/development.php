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
];
