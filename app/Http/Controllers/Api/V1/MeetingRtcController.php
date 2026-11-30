<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Meeting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MeetingRtcController extends Controller
{
    private function active(Request $r, int $id): Meeting
    {
        $m = MeetingController::record($r, $id);
        $m = Meeting::lockForUpdate()->findOrFail($m->id);
        abort_unless($m->provider === 'webrtc_native', 409, 'This meeting uses an external provider.');
        abort_if(in_array($m->status, ['cancelled', 'ended'], true), 409, 'This meeting has finished.');
        DB::table('meeting_peers')->where('meeting_id', $id)->where('last_seen_at', '<', now()->subSeconds(15))->delete();
        DB::table('meeting_signals')->where('meeting_id', $id)->where('created_at', '<', now()->subSeconds(60))->delete();

        return $m;
    }

    private function peers(int $id, string $exclude): array
    {
        return DB::table('meeting_peers')->join('users', 'users.id', '=', 'meeting_peers.user_id')->where('meeting_id', $id)->where('peer_id', '!=', $exclude)->orderBy('peer_id')->get(['peer_id', 'user_id', 'users.name', 'audio_enabled', 'video_enabled', 'screen_sharing', 'last_seen_at'])->map(fn ($p) => ['peer_id' => $p->peer_id, 'user_id' => $p->user_id, 'name' => $p->name, 'audio_enabled' => (bool) $p->audio_enabled, 'video_enabled' => (bool) $p->video_enabled, 'screen_sharing' => (bool) $p->screen_sharing, 'last_seen_at' => $p->last_seen_at])->all();
    }

    private function own(Request $r, int $id, string $peer): void
    {
        abort_unless(DB::table('meeting_peers')->where('meeting_id', $id)->where('peer_id', $peer)->where('user_id', $r->user()->id)->exists(), 404);
    }

    public function join(Request $r, int $id): JsonResponse
    {
        $d = $r->validate(['audio_enabled' => ['sometimes', 'boolean'], 'video_enabled' => ['sometimes', 'boolean']]);

        return DB::transaction(function () use ($r, $id, $d): JsonResponse {
            $m = $this->active($r, $id);
            abort_if(DB::table('meeting_peers')->where('meeting_id', $id)->count() >= 50, 409, 'This meeting has reached its peer capacity.');
            $peer = 'peer-'.Str::random(40);
            DB::table('meeting_peers')->insert(['peer_id' => $peer, 'meeting_id' => $id, 'user_id' => $r->user()->id, 'last_seen_at' => now(), 'audio_enabled' => $d['audio_enabled'] ?? true, 'video_enabled' => $d['video_enabled'] ?? true, 'screen_sharing' => false]);
            if ($m->status === 'scheduled' && ($m->organizer_user_id === $r->user()->id || $r->user()->is_platform_admin || $r->user()->hasAnyRole(['company-admin', 'system-administrator']))) {
                $m->update(['status' => 'live']);
            }
            $ice = [['urls' => ['stun:stun.l.google.com:19302']]];
            $urls = array_values(array_filter(config('meetings.turn_urls', []), fn ($url) => is_string($url) && preg_match('/^turns?:[^\s]+$/', $url)));
            if ($urls) {
                $username = config('meetings.turn_username');
                $credential = config('meetings.turn_credential');
                if ($secret = config('meetings.turn_secret')) {
                    $username = now()->addHour()->timestamp.':'.$r->user()->id;
                    $credential = base64_encode(hash_hmac('sha1', $username, $secret, true));
                }
                if ($username && $credential) {
                    $ice[] = ['urls' => $urls, 'username' => $username, 'credential' => $credential];
                }
            }

            return response()->json(['data' => ['peer_id' => $peer, 'max_recommended_peers' => 6, 'ice_servers' => $ice, 'peers' => $this->peers($id, $peer)]]);
        }, 3);
    }

    public function signals(Request $r, int $id): JsonResponse
    {
        $d = $r->validate(['peer_id' => ['required', 'string', 'max:64'], 'after_id' => ['sometimes', 'integer', 'min:0'], 'audio_enabled' => ['sometimes', 'boolean'], 'video_enabled' => ['sometimes', 'boolean'], 'screen_sharing' => ['sometimes', 'boolean']]);

        return DB::transaction(function () use ($r, $id, $d): JsonResponse {
            $this->active($r, $id);
            $this->own($r, $id, $d['peer_id']);
            DB::table('meeting_peers')->where('peer_id', $d['peer_id'])->update(collect($d)->only(['audio_enabled', 'video_enabled', 'screen_sharing'])->all() + ['last_seen_at' => now()]);
            $signals = DB::table('meeting_signals')->where('meeting_id', $id)->where('to_peer_id', $d['peer_id'])->where('id', '>', $d['after_id'] ?? 0)->orderBy('id')->limit(500)->get()->map(function ($s): array {
                $data = (array) $s;
                $data['payload'] = json_decode($s->payload, true);

                return $data;
            });

            return response()->json(['data' => ['peers' => $this->peers($id, $d['peer_id']), 'signals' => $signals]]);
        }, 3);
    }

    public function send(Request $r, int $id): JsonResponse
    {
        $d = $r->validate(['from_peer_id' => ['required', 'string', 'max:64'], 'to_peer_id' => ['required', 'string', 'max:64', 'different:from_peer_id'], 'type' => ['required', Rule::in(['offer', 'answer', 'ice'])], 'payload' => ['bail', 'present', 'array', function (string $attribute, mixed $value, \Closure $fail): void {
            if (strlen(json_encode($value, JSON_THROW_ON_ERROR)) > 32768 || (array_is_list($value) && $value !== [])) {
                $fail('The signaling payload must be an object no larger than 32 KB.');
            }
        }]]);

        return DB::transaction(function () use ($r, $id, $d): JsonResponse {
            $this->active($r, $id);
            $this->own($r, $id, $d['from_peer_id']);
            abort_unless(DB::table('meeting_peers')->where('meeting_id', $id)->where('peer_id', $d['to_peer_id'])->exists(), 404);
            abort_if(DB::table('meeting_signals')->where('meeting_id', $id)->where('to_peer_id', $d['to_peer_id'])->count() >= 1000, 429, 'This peer has too many pending signals.');
            $created = now();
            $signal = DB::table('meeting_signals')->insertGetId(['meeting_id' => $id, 'from_peer_id' => $d['from_peer_id'], 'to_peer_id' => $d['to_peer_id'], 'type' => $d['type'], 'payload' => json_encode((object) $d['payload']), 'created_at' => $created]);

            return response()->json(['data' => ['id' => $signal, 'created_at' => $created]], 201);
        }, 3);
    }

    public function leave(Request $r, int $id): JsonResponse
    {
        $d = $r->validate(['peer_id' => ['required', 'string', 'max:64']]);

        return DB::transaction(function () use ($r, $id, $d): JsonResponse {
            MeetingController::record($r, $id);
            Meeting::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->own($r, $id, $d['peer_id']);
            DB::table('meeting_peers')->where('peer_id', $d['peer_id'])->delete();

            return response()->json(['data' => ['ok' => true]]);
        }, 3);
    }
}
