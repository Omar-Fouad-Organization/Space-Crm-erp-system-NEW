<?php

return [
    'enabled' => env('ACCOUNTING_ENABLED', false),
    'posting_enabled' => env('ACCOUNTING_POSTING_ENABLED', false),
    'sales_posting_enabled' => env('ACCOUNTING_SALES_POSTING_ENABLED', false),
    'sales_adjustments_enabled' => env('ACCOUNTING_SALES_ADJUSTMENTS_ENABLED', false),
    'source_amendments_enabled' => env('ACCOUNTING_SOURCE_AMENDMENTS_ENABLED', false),
    'chargebacks_enabled' => env('ACCOUNTING_CHARGEBACKS_ENABLED', false),
    'fx_enabled' => env('ACCOUNTING_FX_ENABLED', false),
    'debit_notes_enabled'=>env('ACCOUNTING_DEBIT_NOTES_ENABLED',false),
    'post_invoice_prices_enabled'=>env('ACCOUNTING_POST_INVOICE_PRICES_ENABLED',false),
    'prospective_policies_enabled'=>env('ACCOUNTING_PROSPECTIVE_POLICIES_ENABLED',false),
    'historical_amendments_enabled' => env('ACCOUNTING_HISTORICAL_AMENDMENTS_ENABLED', false),
    'historical_adjustments_enabled' => env('ACCOUNTING_HISTORICAL_ADJUSTMENTS_ENABLED', false),
    'joint_opening_enabled' => env('ACCOUNTING_JOINT_OPENING_ENABLED', false),
    'historical_commissions_enabled' => env('ACCOUNTING_HISTORICAL_COMMISSIONS_ENABLED', false),
    'customer_opening_enabled' => env('ACCOUNTING_CUSTOMER_OPENING_ENABLED', false),
    'historical_opening_enabled' => env('ACCOUNTING_HISTORICAL_OPENING_ENABLED', false),
    'cutover_review_enabled' => env('ACCOUNTING_CUTOVER_REVIEW_ENABLED', false),
    'currency' => 'EGP',
    'timezone' => 'Africa/Cairo',
];
