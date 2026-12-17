<?php

return [
    'source_id' => env('TRIFOLD_SYNC_SOURCE_ID'),
    'token' => env('TRIFOLD_SYNC_TOKEN'),
    'destination' => env('TRIFOLD_SYNC_DESTINATION'),
    'receive' => (bool) env('TRIFOLD_SYNC_RECEIVE', false),
];
