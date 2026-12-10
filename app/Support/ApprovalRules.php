<?php

namespace App\Support;

use App\Models\ApprovalRequest;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

final class ApprovalRules
{
    /** @return array{up_to_pct: float|int, approver_role: ?string}|null */
    public static function discountBand(int $company, int|float|string $value): ?array
    {
        foreach (Company::findOrFail($company)->discount_approval_bands ?? [] as $band) {
            if (is_numeric($value) && (float) $value >= 0 && (float) $value <= (float) $band['up_to_pct']) {
                return $band;
            }
        }

        return null;
    }

    public static function needed(int $company, string $type, int|float|string $value, array $context = []): bool
    {
        return EnterpriseApprovals::chain($company, $type, $value, $context) !== [];
    }

    public static function check(User $user, Model $entity, string $type, string $entityType, int|float|string $value, ?int $id): void
    {
        if (! self::needed($entity->company_id, $type, $value, ['out_of_budget' => (bool) $entity->getAttribute('out_of_budget'), 'is_international' => (bool) $entity->getAttribute('is_international')])) {
            return;
        } $a = ApprovalRequest::whereKey($id)->lockForUpdate()->first();
        abort_unless($a && $a->company_id === $entity->company_id && $a->branch_id === $entity->branch_id && $a->type === $type && $a->entity_type === $entityType && $a->entity_id === $entity->id && $a->status === 'approved' && $a->requester_id !== $a->approver_id && $a->applied_at === null && $a->approved_value === (string) $value, 409, 'An independent unused approval for this exact change is required.');
        if ($type === 'vehicle_repair') {
            abort_if((bool) ($a->policy_context['out_of_budget'] ?? false) !== (bool) $entity->getAttribute('out_of_budget'), 409, 'Repair budget classification changed; request a fresh approval.');
        }
        $a->update(['applied_at' => now()]);
    }
}
