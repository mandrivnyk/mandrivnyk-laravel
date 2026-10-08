<?php

namespace App\Support\Leftovers;

use Symfony\Component\Process\Process;

class SystemRunEnvironment implements RunEnvironment
{
    public function processes(): ?array
    {
        $p = new Process(['ps', '-eo', 'pid=,etime=,args=']);
        $p->run();
        if (! $p->isSuccessful()) {
            return null;
        }

        return array_values(array_filter(array_map('trim', explode("\n", $p->getOutput()))));
    }

    public function gitStatus(): ?array
    {
        // -z: paths are not quoted, renames carry the old path as a separate token.
        // -uall: untracked directories are listed file by file, so a new migration
        // inside a new directory is still seen as a migration.
        $p = new Process(['git', 'status', '--porcelain', '-z', '-uall'], base_path());
        try {
            $p->run();
        } catch (\Throwable) {
            return null;
        }
        if (! $p->isSuccessful()) {
            return null;
        }

        return LeftoverReport::parseGitStatus($p->getOutput());
    }
}
