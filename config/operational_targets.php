<?php

$definitions = [];
foreach ([
    'fleet_availability_pct' => 'Fleet availability',
    'preventive_maintenance_compliance_pct' => 'Preventive maintenance compliance',
    'scheduled_maintenance_pct' => 'Scheduled maintenance share',
    'downtime_reduction_pct' => 'Unplanned downtime reduction',
    'first_pick_availability_pct' => 'Spares first-pick availability',
    'bad_debt_pct' => 'Bad debt ceiling',
] as $key => $label) {
    $definitions[$key] = ['label' => $label, 'unit' => 'percent', 'min' => 0, 'max' => 100];
}
foreach ([
    'mtbf_hours' => 'Mean time between failures',
    'mttr_hours' => 'Mean time to repair',
    'maximum_recovery_hours' => 'Maximum recovery window',
    'asset_onboarding_hours' => 'Asset onboarding deadline',
    'availability_sync_hours' => 'Availability synchronization deadline',
    'kyc_clearance_hours' => 'KYC clearance deadline',
    'payment_confirmation_hours' => 'Payment confirmation deadline',
    'pre_dispatch_lead_hours' => 'Pre-dispatch inspection lead time',
    'handover_upload_hours' => 'Handover certificate upload deadline',
    'return_inspection_hours' => 'Return inspection deadline',
    'deposit_reconciliation_hours' => 'Deposit reconciliation deadline',
    'asset_history_update_hours' => 'Maintenance history update deadline',
    'root_cause_analysis_hours' => 'Root cause analysis deadline',
] as $key => $label) {
    $definitions[$key] = ['label' => $label, 'unit' => 'hours', 'min' => 0.01, 'max' => 87600];
}
foreach (['lead_response_business_hours' => 'Initial lead response', 'quotation_issue_business_hours' => 'Quotation issuance', 'contract_issue_business_hours' => 'Contract generation'] as $key => $label) {
    $definitions[$key] = ['label' => $label, 'unit' => 'business_hours', 'min' => 0.01, 'max' => 87600];
}
foreach (['downtime_reduction_days' => 'Downtime reduction measurement period', 'field_inspection_interval_days' => 'Field inspection interval', 'quarterly_review_deadline_days' => 'Quarter-end review deadline'] as $key => $label) {
    $definitions[$key] = ['label' => $label, 'unit' => 'days', 'min' => 1, 'max' => 3650, 'integer' => true];
}
foreach (['deposit_refund_business_days' => 'Deposit refund deadline', 'monthly_report_business_day' => 'Monthly report delivery day'] as $key => $label) {
    $definitions[$key] = ['label' => $label, 'unit' => 'business_days', 'min' => 1, 'max' => 366, 'integer' => true];
}
foreach (['monthly_invoice_day' => 'Monthly invoice issuance day', 'monthly_bank_reconciliation_day' => 'Monthly bank reconciliation day'] as $key => $label) {
    $definitions[$key] = ['label' => $label, 'unit' => 'day_of_month', 'min' => 1, 'max' => 31, 'integer' => true];
}
for ($tier = 1; $tier <= 4; $tier++) {
    foreach (['triage', 'diagnostic', 'parts', 'repair'] as $stage) {
        $definitions["tier_{$tier}_{$stage}_minutes"] = ['label' => "Tier {$tier} {$stage} deadline", 'unit' => 'minutes', 'min' => 1, 'max' => 525600, 'integer' => true];
    }
}

return $definitions;
