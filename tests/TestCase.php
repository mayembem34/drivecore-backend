<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function signatureImage(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a9d0AAAAASUVORK5CYII=';
    }

    protected function contractEvidence(): array
    {
        return ['customer_name' => 'Customer', 'guarantor_name' => 'Guarantor', 'customer_signature_data_url' => $this->signatureImage(), 'guarantor_signature_data_url' => $this->signatureImage()];
    }

    protected function inspectionEvidence(array $overrides = []): array
    {
        return $overrides + array_fill_keys(['exterior_ok', 'interior_ok', 'documents_ok', 'engine_oil_coolant_ok', 'hydraulics_hoses_ok', 'electrical_24v_ok', 'brakes_ok', 'tyres_tracks_ok', 'safety_gear_ok', 'gps_telemetry_ok', 'tools_spare_ok'], true) + ['fuel_level_pct' => 100];
    }
}
