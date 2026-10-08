<?php

namespace App\Support\Leftovers;

/** M-16: what the container and the working tree look like right now. Read-only. */
interface RunEnvironment
{
    /**
     * Command lines of the processes in the container, one string each.
     *
     * @return list<string>|null null when `ps` could not be run
     */
    public function processes(): ?array;

    /**
     * `git status` entries as [XY, path]; null when git is unavailable.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    public function gitStatus(): ?array;
}
