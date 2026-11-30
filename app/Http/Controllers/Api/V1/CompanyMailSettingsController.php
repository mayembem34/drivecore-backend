<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RecordAudit;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyMailSetting;
use App\Support\CompanyAccess;
use App\Support\CompanyMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CompanyMailSettingsController extends Controller
{
    private function company(Request $r, int $id): Company
    {
        $c = CompanyAccess::company($r->user(), $id);
        abort_unless($r->user()->is_platform_admin || $c->pivot->branch_id === null, 403);

        return $c;
    }

    private function payload(?CompanyMailSetting $s): ?array
    {
        return $s ? $s->only(['provider', 'host', 'port', 'encryption', 'username', 'from_name', 'from_address', 'is_enabled', 'last_tested_at', 'last_test_status']) + ['has_password' => $s->getRawOriginal('password_encrypted') !== null] : null;
    }

    public function show(Request $r, int $id): JsonResponse
    {
        $this->company($r, $id);

        return response()->json(['data' => $this->payload(CompanyMailSetting::where('company_id', $id)->first())]);
    }

    public function update(Request $r, int $id): JsonResponse
    {
        $c = $this->company($r, $id);
        $required = CompanyMailSetting::where('company_id', $id)->exists() ? 'sometimes' : 'required';
        $d = $r->validate([
            'provider' => [$required, Rule::in(['google_workspace', 'microsoft_365', 'zoho', 'resend', 'sendgrid', 'postmark', 'custom_smtp'])],
            'host' => [$required, 'string', 'max:255', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9.:-]*\z/'],
            'port' => [$required, 'integer', 'between:1,65535'], 'encryption' => [$required, Rule::in(['tls', 'ssl', 'none'])],
            'username' => ['nullable', 'string', 'max:255'], 'password' => ['nullable', 'string', 'max:4096'],
            'from_name' => [$required, 'string', 'max:120', 'not_regex:/[\r\n]/'], 'from_address' => [$required, 'email', 'max:255'], 'is_enabled' => [$required, 'boolean'],
        ]);
        $password = $d['password'] ?? null;
        unset($d['password']);

        return DB::transaction(function () use ($r, $c, $d, $password): JsonResponse {
            Company::whereKey($c->id)->lockForUpdate()->firstOrFail();
            $s = CompanyMailSetting::firstOrNew(['company_id' => $c->id]);
            $s->fill($d);
            if ($password !== null && $password !== '') {
                $s->password_encrypted = $password;
            }
            $s->last_tested_at = null;
            $s->last_test_status = null;
            $s->save();
            RecordAudit::write($r->user(), 'company.mail_settings_updated', $c);

            return response()->json(['data' => $this->payload($s)]);
        }, 3);
    }

    public function test(Request $r, int $id, CompanyMail $mail): JsonResponse
    {
        $this->company($r, $id);
        $d = $r->validate(['to_email' => ['required', 'email', 'max:255']]);
        $s = CompanyMailSetting::where('company_id', $id)->firstOrFail();
        try {
            $sent = $mail->mailer($s)->raw('Your DriveCore company email configuration is working.', fn ($message) => $message->to($d['to_email'])->subject('DriveCore email configuration test'));
            if ($sent === null) {
                throw new \RuntimeException('Delivery was cancelled.');
            }
        } catch (\Throwable $e) {
            $s->forceFill(['last_tested_at' => now(), 'last_test_status' => 'failed'])->save();
            // Transport exceptions may contain credentials or message contents.
            throw ValidationException::withMessages(['mail' => 'SMTP delivery failed. Check the server hostname, port, TLS mode, credentials and provider SMTP access; then test again.']);
        }
        $s->forceFill(['last_tested_at' => now(), 'last_test_status' => 'passed'])->save();

        return response()->json(['data' => ['ok' => true, 'message' => 'The SMTP server accepted the test email.', 'tested_at' => $s->last_tested_at]]);
    }
}
