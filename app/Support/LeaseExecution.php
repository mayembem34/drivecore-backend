<?php

namespace App\Support;

use App\Models\Document;
use App\Models\Rental;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class LeaseExecution
{
    public const CRITICAL = ['engine_oil_coolant_ok', 'hydraulics_hoses_ok', 'electrical_24v_ok', 'brakes_ok', 'tyres_tracks_ok', 'safety_gear_ok'];

    public const CHECKS = ['exterior_ok', 'interior_ok', 'documents_ok', 'engine_oil_coolant_ok', 'hydraulics_hoses_ok', 'electrical_24v_ok', 'brakes_ok', 'tyres_tracks_ok', 'safety_gear_ok', 'gps_telemetry_ok', 'tools_spare_ok'];

    public const SLOTS = ['front', 'rear', 'left_side', 'right_side', 'interior_cab', 'engine_bay'];

    public const DRIVER_FIELDS = ['driver_licence_class', 'driver_licence_expires_at', 'medical_clearance_expires_at', 'hse_certification_expires_at'];

    public static function image(string $value, string $field, bool $signature = true): void
    {
        $limit = $signature ? 153600 : 2097152;
        $valid = strlen($value) <= (int) ceil($limit * 4 / 3) + 32 && preg_match('~^data:image/(png|jpeg|webp);base64,(.+)$~sD', $value, $match);
        $raw = $valid ? base64_decode($match[2], true) : false;
        $image = $raw === false ? false : @getimagesizefromstring($raw);
        $expected = $valid ? ['png' => IMAGETYPE_PNG, 'jpeg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP][$match[1]] : null;
        if (! $image || strlen($raw) > $limit || $image[2] !== $expected || ($signature && $image[2] !== IMAGETYPE_PNG) || $image[0] * $image[1] > 16000000) {
            throw ValidationException::withMessages([$field => $signature ? 'Provide a valid PNG signature of at most 150 KB.' : 'Provide a JPEG, PNG or WebP photograph of at most 2 MB.']);
        }
    }

    public static function executionMethod(Rental $rental): string
    {
        $s = $rental->contract_signatures ?? [];
        if (! empty($s['customer_signature_data_url']) && ! empty($s['guarantor_signature_data_url'])) {
            return 'digital_esignature';
        }
        if (Document::where('company_id', $rental->company_id)->where('branch_id', $rental->branch_id)->where('entity_type', 'rental')->where('entity_id', $rental->id)->where('category', 'contract')->exists()) {
            return 'uploaded_contract';
        }
        throw ValidationException::withMessages(['contract_signatures' => 'Capture customer and guarantor signatures or upload a signed contract for this rental.']);
    }

    public static function driver(Rental $rental): void
    {
        if ($rental->driver_user_id) {
            $driver = User::whereKey($rental->driver_user_id)->lockForUpdate()->first();
            if (! $driver || ! $driver->is_active || ! $driver->companies()->where('companies.id', $rental->company_id)->where(fn ($q) => $q->whereNull('company_user.branch_id')->orWhere('company_user.branch_id', $rental->branch_id))->exists()) {
                throw ValidationException::withMessages(['driver_compliance' => 'The assigned driver must be active in this workspace.']);
            }
            foreach (array_slice(self::DRIVER_FIELDS, 1) as $field) {
                if (! $driver->$field || $driver->$field->lt(today())) {
                    throw ValidationException::withMessages(['driver_compliance' => 'The assigned driver needs valid licence, medical and HSE clearance dates.']);
                }
            }
        } else {
            $expiry = $rental->reservation->customer->driver_licence_expires_at;
            if ($expiry && CarbonImmutable::parse($expiry)->lt(today())) {
                throw ValidationException::withMessages(['driver_compliance' => 'The self-drive customer licence has expired.']);
            }
        }
    }
}
