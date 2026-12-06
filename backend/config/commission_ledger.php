<?php

return [
    'enabled' => env('COMMISSION_LEDGER_ENABLED', false),
    'new_deals_enabled' => env('COMMISSION_NEW_DEALS_ENABLED', false),
    'payouts_enabled' => env('COMMISSION_PAYOUTS_ENABLED', false),
    'historical_baselines_enabled' => env('COMMISSION_HISTORICAL_BASELINES_ENABLED', false),
];
