<?php

return [
    'enabled' => env('MARKETING_DEMO_SYNC_ENABLED', false),
    'base_url' => env('MARKETING_DEMO_SYNC_BASE_URL'),
    'token' => env('MARKETING_DEMO_SYNC_TOKEN'),
    'company_id' => (int) env('MARKETING_DEMO_SYNC_COMPANY_ID', 0),
];