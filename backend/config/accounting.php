<?php

return [
    'enabled' => env('ACCOUNTING_ENABLED', false),
    'posting_enabled' => env('ACCOUNTING_POSTING_ENABLED', false),
    'sales_posting_enabled' => env('ACCOUNTING_SALES_POSTING_ENABLED', false),
    'sales_adjustments_enabled' => env('ACCOUNTING_SALES_ADJUSTMENTS_ENABLED', false),
    'currency' => 'EGP',
    'timezone' => 'Africa/Cairo',
];
