<?php

return [
    // P-126: the owner's decisions "sheet model -> product", kept as a committed text file.
    'model_map' => env('FLEET_MODEL_MAP', base_path('docs/migration/fleet-model-map.tsv')),

    // P-133: the owner-confirmed proposal of P-122 (sheet, model, units) the model-map screen reads.
    'proposal' => env('FLEET_PROPOSAL', base_path('docs/migration/fleet-from-sheet.tsv')),
];
