<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\Document;
use App\Models\Rental;
use App\Models\User;
use App\Models\VehicleInspection;
use App\Support\LeaseExecution;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class RecordInspection
{
    public static function handle(User $user, Rental $rental, string $type, array $data): void
    {
        $company = Company::findOrFail($rental->company_id);
        if (! isset($data['inspection'])) {
            throw ValidationException::withMessages(['inspection' => 'An eleven-point inspection is required.']);
        }
        $d = $data['inspection'];
        $d['odometer'] = $data['odometer'];
        $d['engine_hours'] = $data['engine_hours'] ?? null;
        $rules = ['fuel_level_pct' => ['required', 'integer', 'between:0,100'], 'odometer' => ['required', 'integer', 'between:0,4294967295'], 'engine_hours' => ['nullable', 'numeric', 'between:0,999999999.9', 'decimal:0,1'], 'damage_notes' => ['nullable', 'string', 'max:10000'], 'customer_acknowledged_by' => ['nullable', 'string', 'max:140'], 'customer_acknowledged_at' => ['nullable', 'date', 'before_or_equal:now'], 'signature_data_url' => ['nullable', 'string', 'max:204822'], 'photos' => ['sometimes', 'array', 'max:6'], 'photos.*' => ['array:slot,file_name,mime_type,data_url,document_id,captured_at,latitude,longitude'], 'photos.*.slot' => ['required', Rule::in(LeaseExecution::SLOTS), 'distinct'], 'photos.*.file_name' => ['required', 'string', 'max:255'], 'photos.*.mime_type' => ['required', Rule::in(['image/jpeg', 'image/png', 'image/webp'])], 'photos.*.captured_at' => ['required', 'date', 'before_or_equal:now'], 'photos.*.latitude' => ['required', 'numeric', 'between:-90,90'], 'photos.*.longitude' => ['required', 'numeric', 'between:-180,180'], 'photos.*.data_url' => ['nullable', 'string', 'max:2796236'], 'photos.*.document_id' => ['nullable', 'integer', 'min:1']];
        foreach (array_unique(array_merge(LeaseExecution::CHECKS, ['tyres_ok', 'spare_tyre_ok', 'tools_ok', 'accessories_ok'])) as $check) {
            $rules[$check] = [in_array($check, LeaseExecution::CHECKS, true) ? 'required' : 'sometimes', 'boolean'];
        }
        $fields = Validator::make($d, $rules)->validate();
        if (! empty($fields['signature_data_url'])) {
            LeaseExecution::image($fields['signature_data_url'], 'signature_data_url');
            if (empty(trim($fields['customer_acknowledged_by'] ?? ''))) {
                throw ValidationException::withMessages(['customer_acknowledged_by' => 'Provide the name acknowledging this signature.']);
            }
            $fields['customer_acknowledged_at'] = now();
        }
        if ($type === 'handover') {
            foreach (LeaseExecution::CRITICAL as $check) {
                if (! $fields[$check]) {
                    throw ValidationException::withMessages(['inspection' => 'All six critical safety checks must pass before dispatch.']);
                }
            }
        }
        $photos = $fields['photos'] ?? [];
        if ($company->require_inspection_photos && count($photos) !== 6) {
            throw ValidationException::withMessages(['photos' => 'Provide all six geotagged inspection photo slots.']);
        }
        foreach ($photos as $index => $photo) {
            if (empty($photo['data_url']) === empty($photo['document_id'])) {
                throw ValidationException::withMessages(['photos' => 'Each photograph needs either an image data URL or a scoped document.']);
            }
            if (! empty($photo['data_url'])) {
                LeaseExecution::image($photo['data_url'], 'photos', false);
                if (! str_starts_with($photo['data_url'], 'data:'.$photo['mime_type'].';base64,')) {
                    throw ValidationException::withMessages(['photos' => 'Photograph MIME type does not match its contents.']);
                }
            } else {
                $document = Document::where('company_id', $rental->company_id)->where('branch_id', $rental->branch_id)->where('entity_type', 'rental')->where('entity_id', $rental->id)->where('mime_type', $photo['mime_type'])->find($photo['document_id']);
                if (! $document) {
                    throw ValidationException::withMessages(['photos' => 'Photograph document must belong to this rental.']);
                }
            }
        }
        $fields['photos'] = $photos;
        VehicleInspection::create($fields + ['company_id' => $rental->company_id, 'branch_id' => $rental->branch_id, 'rental_id' => $rental->id, 'vehicle_id' => $rental->vehicle_id, 'recorded_by' => $user->id, 'type' => $type]);
    }

    public static function difference(Rental $rental): ?array
    {
        $records = VehicleInspection::where('rental_id', $rental->id)->orderBy('id')->get();
        $out = $records->firstWhere('type', 'handover');
        $back = $records->firstWhere('type', 'return');
        if (! $out || ! $back) {
            return null;
        } $failed = [];
        foreach (LeaseExecution::CHECKS as $check) {
            if ($out->$check && ! $back->$check) {
                $failed[] = $check;
            }
        } $limit = $rental->rate_card_snapshot['daily_km_limit'] ?? null;
        $days = max(1, (int) ceil($rental->reservation->starts_at->diffInSeconds($rental->reservation->ends_at) / 86400));

        return ['fuel_shortage_pct' => max(0, $out->fuel_level_pct - $back->fuel_level_pct), 'newly_failed_checks' => $failed, 'distance_km' => max(0, $back->odometer - $out->odometer), 'excess_km' => $limit === null ? 0 : max(0, $back->odometer - $out->odometer - $days * $limit)];
    }
}
