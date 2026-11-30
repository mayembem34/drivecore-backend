<?php

return [
    'turn_urls' => array_values(array_filter(array_map('trim', explode(',', env('DRIVECORE_TURN_URLS', ''))))),
    'turn_username' => env('DRIVECORE_TURN_USERNAME'),
    'turn_credential' => env('DRIVECORE_TURN_CREDENTIAL'),
    'turn_secret' => env('DRIVECORE_TURN_SECRET'),
];
