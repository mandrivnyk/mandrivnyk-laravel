<?php

return [
    // P-126: the owner's decisions "sheet model -> product", kept as a committed text file.
    'model_map' => env('FLEET_MODEL_MAP', base_path('docs/migration/fleet-model-map.tsv')),
];
