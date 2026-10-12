<?php

namespace App\Support\Leftovers;

/** P-253: which prefixes have a test running on them right now. */
interface LiveRunPrefixes
{
    /**
     * @param  list<string>  $psLines  lines of `ps -eo pid=,etime=,args=`
     * @return list<string>|null prefixes (process suffix stripped); null when a running test's database cannot be read
     */
    public function prefixes(array $psLines): ?array;
}
