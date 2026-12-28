<?php

return [
    'allow_native_materialization' => env('ARKAN_NATIVE_MATERIALIZATION_APPROVED', false),
    // Enabled production direct-SQL or verified HTTPS Connector profiles authorize read-only staging.
    'allow_operational_reads' => env('ARKAN_OPERATIONAL_READS_APPROVED', true),
    'allow_real_source_trials' => env('ARKAN_REAL_SOURCE_TRIALS_APPROVED', false),
    'allow_runtime_authority' => env('ARKAN_RUNTIME_AUTHORITY_APPROVED', false),
    'allow_scheduled_apply' => env('ARKAN_SCHEDULED_APPLY_APPROVED', false),
    // Required for B2B catalog/checkout; no arbitrary active-warehouse fallback.
    'canonical_warehouse_source_key' => env('ARKAN_CANONICAL_WAREHOUSE_SOURCE_KEY'),
    'env_overrides' => [
        'allow_native_materialization' => env('ARKAN_NATIVE_MATERIALIZATION_APPROVED'),
        'allow_operational_reads' => env('ARKAN_OPERATIONAL_READS_APPROVED'),
        'allow_real_source_trials' => env('ARKAN_REAL_SOURCE_TRIALS_APPROVED'),
        'allow_runtime_authority' => env('ARKAN_RUNTIME_AUTHORITY_APPROVED'),
        'allow_scheduled_apply' => env('ARKAN_SCHEDULED_APPLY_APPROVED'),
        'canonical_warehouse_source_key' => env('ARKAN_CANONICAL_WAREHOUSE_SOURCE_KEY'),
    ],
];
