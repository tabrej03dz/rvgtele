<?php

return [
    'enabled' => env('CALL_IDLE_REMINDERS_ENABLED', true),
    'repeat_minutes' => env('CALL_IDLE_REPEAT_MINUTES', 10),
    'start' => env('CALL_IDLE_WORK_START', '10:00'),
    'end' => env('CALL_IDLE_WORK_END', '19:00'),
    'openai_key' => env('OPENAI_API_KEY'),
    'lunch_start' => env('CALL_IDLE_LUNCH_START', '14:00'),
    'lunch_end' => env('CALL_IDLE_LUNCH_END', '14:45'),
    'early_demo_minutes' => (int) env('CALLING_EARLY_DEMO_MINUTES', 30),
    'daily_demo_target' => (int) env('CALLING_DAILY_DEMO_TARGET', 30),
    'roles' => [
        'employee',
        'telecaller',
        'sales_executive',
        'field_sales_executive',
        'team_leader',
    ],
];