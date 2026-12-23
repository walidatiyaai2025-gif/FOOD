<?php

return [
    'allow_native_materialization' => env('ARKAN_NATIVE_MATERIALIZATION_APPROVED', false),
    // Enabled production direct-SQL or verified HTTPS Connector profiles authorize read-only staging.
    'allow_operational_reads' => env('ARKAN_OPERATIONAL_READS_APPROVED', true),
    // Real-source access can be approved either via env or Super Admin Readiness Certification Gate.
    'allow_real_source_trials' => env('ARKAN_REAL_SOURCE_TRIALS_APPROVED', false),
    // Runtime price/stock authority remains OFF until source reconciliation & Super Admin approval pass.
    'allow_runtime_authority' => env('ARKAN_RUNTIME_AUTHORITY_APPROVED', false),
    // Scheduled additive/operational apply requires explicit Super Admin or env approval.
    'allow_scheduled_apply' => env('ARKAN_SCHEDULED_APPLY_APPROVED', false),
    // Explicit .env overrides allow ops emergency kill-switch to override DB approvals.
    'env_overrides' => [
        'allow_native_materialization' => env('ARKAN_NATIVE_MATERIALIZATION_APPROVED'),
        'allow_operational_reads' => env('ARKAN_OPERATIONAL_READS_APPROVED'),
        'allow_real_source_trials' => env('ARKAN_REAL_SOURCE_TRIALS_APPROVED'),
        'allow_runtime_authority' => env('ARKAN_RUNTIME_AUTHORITY_APPROVED'),
        'allow_scheduled_apply' => env('ARKAN_SCHEDULED_APPLY_APPROVED'),
    ],
];
