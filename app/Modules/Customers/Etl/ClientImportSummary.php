<?php

namespace App\Modules\Customers\Etl;

/** Plain result of `customers:clients:import`: counts only, no personal data. */
class ClientImportSummary
{
    public ClientPlan $plan;

    public int $created = 0;

    /** Existing clients whose stored values changed on this run. */
    public int $updated = 0;

    public int $unchanged = 0;

    public int $linksCreated = 0;

    /** Links moved to another client because the plan changed (a merge or a split). */
    public int $linksRepointed = 0;

    /** Clients left without any link by a merge, and removed. */
    public int $orphansRemoved = 0;

    /** Links whose legacy contact is no longer selected (no transferred order). Counted, not touched. */
    public int $staleLinks = 0;
}
