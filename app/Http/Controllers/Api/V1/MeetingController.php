<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Models\Meeting;
use App\Models\User;
use App\Support\CompanyAccess;
use App\Support\CompanyPermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MeetingController extends Controller
{
    public static function scope(Request $r): Builder
    {
        $q = CompanyAccess::scope(Meeting::query(), $r->user());
        if (! $r->user()->is_platform_admin) {
            if ($r->user()->hasRole('driver')) {
                $q->whereHas('invitees', fn (Builder $u) => $u->whereKey($r->user()->id));
            } else {
                $ids = $r->user()->companies()->pluck('companies.id')->filter(fn ($id) => CompanyPermissions::forCompany($r->user(), $id)->contains('name', 'meetings.view'));
                $q->whereIn('company_id', $ids);
            }
        }

        return $q;
    }

    public static function record(Request $r, int $id): Meeting
    {
        return self::scope($r)->findOrFail($id);
    }

    private function payload(Meeting $m): array
    {
        return $m->toArray() + ['invitee_ids' => $m->invitees()->pluck('users.id')];
    }

    public function index(Request $r): JsonResponse
    {
        $r->validate(['company_id' => ['required', 'integer', 'min:1'], 'page' => ['sometimes', 'integer', 'min:1'], 'status' => ['sometimes', Rule::in(['scheduled', 'live', 'ended', 'cancelled'])]]);
        CompanyAccess::company($r->user(), $r->integer('company_id'));
        $q = self::scope($r)->where('company_id', $r->integer('company_id'));
        if ($r->filled('status')) {
            $q->where('status', $r->input('status'));
        }
        $page = $q->with(['organizer:id,name', 'invitees:id,name'])->orderBy('starts_at')->orderBy('id')->paginate(25);

        return response()->json($page);
    }

    public function show(Request $r, int $id): JsonResponse
    {
        return response()->json(['data' => $this->payload(self::record($r, $id)->load('organizer:id,name'))]);
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate([
            'company_id' => ['required', 'integer', 'min:1'], 'branch_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:5000'],
            'provider' => ['sometimes', Rule::in(['webrtc_native', 'jitsi_embedded', 'zoom', 'teams', 'google_meet'])],
            'join_url' => ['nullable', 'url:https', 'max:2048'],
            'starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date', 'after:starts_at'],
            'invitee_ids' => ['sometimes', 'array', 'max:100'], 'invitee_ids.*' => ['integer', 'distinct', 'min:1'],
        ]);
        $c = CompanyAccess::company($r->user(), $d['company_id']);
        abort_unless($r->user()->is_platform_admin || CompanyPermissions::forCompany($r->user(), $c->id)->contains('name', 'meetings.manage'), 403);
        if (isset($d['branch_id'])) {
            CompanyAccess::branch($r->user(), $c->id, $d['branch_id']);
        } else {
            abort_unless($r->user()->is_platform_admin || $c->pivot->branch_id === null, 403);
        }
        $ids = $d['invitee_ids'] ?? [];
        $users = User::whereIn('id', $ids)->where('is_active', true)->whereHas('companies', function (Builder $q) use ($c, $d): void {
            $q->where('companies.id', $c->id);
            if (isset($d['branch_id'])) {
                $q->where(fn (Builder $b) => $b->whereNull('company_user.branch_id')->orWhere('company_user.branch_id', $d['branch_id']));
            }
        })->count();
        abort_unless($users === count($ids), 422, 'Invitees must be active members of the meeting company and branch.');
        unset($d['invitee_ids']);
        $d['provider'] ??= 'webrtc_native';
        if ($d['provider'] !== 'webrtc_native') {
            abort_unless(! empty($d['join_url']), 422, 'An HTTPS join URL is required for external meeting providers.');
        }

        return DB::transaction(function () use ($r, $d, $ids): JsonResponse {
            $m = Meeting::create($d + ['organizer_user_id' => $r->user()->id, 'status' => 'scheduled']);
            if ($m->provider === 'webrtc_native') {
                $m->update(['room_slug' => 'drivecore-'.$m->company_id.'-'.Str::random(32), 'join_url' => rtrim(config('app.url'), '/').'/companies/'.$m->company_id.'/dashboard?meeting='.$m->id]);
            }
            $m->invitees()->sync($ids);
            RecordAudit::write($r->user(), 'meeting.created', $m);

            return response()->json(['data' => $this->payload($m)], 201);
        });
    }

    public function update(Request $r, int $id): JsonResponse
    {
        $m = self::record($r, $id);
        abort_unless($r->user()->is_platform_admin || ($m->organizer_user_id === $r->user()->id && CompanyPermissions::forCompany($r->user(), $m->company_id)->contains('name', 'meetings.manage')) || $r->user()->hasAnyRole(['system-administrator', 'company-admin']), 403);
        $d = $r->validate(['status' => ['required', Rule::in(['live', 'ended', 'cancelled'])]]);

        return DB::transaction(function () use ($r, $m, $d): JsonResponse {
            $m = Meeting::lockForUpdate()->findOrFail($m->id);
            abort_if(in_array($m->status, ['ended', 'cancelled'], true), 409, 'This meeting has finished.');
            $m->update($d);
            if ($m->status !== 'live') {
                DB::table('meeting_peers')->where('meeting_id', $m->id)->delete();
            }
            RecordAudit::write($r->user(), 'meeting.'.$m->status, $m);

            return response()->json(['data' => $this->payload($m)]);
        }, 3);
    }
}
