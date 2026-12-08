<?php

namespace Tests\Feature;

use App\Actions\RecordAudit;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMailSetting;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\AccountInvitation;
use App\Notifications\CompanyMailChannel;
use App\Notifications\CompanyPasswordReset;
use App\Support\CompanyMail;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class MilestoneSixteenFiveSixTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function workspace(): array
    {
        $this->freezeTime();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create();
        $admin = $this->member($company, 'system-administrator');
        Sanctum::actingAs($admin);

        return [$admin, $company];
    }

    private function member(Company $company, string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);
        $u->companies()->attach($company->id);

        return $u;
    }

    private function meeting(Company $c, array $invitees = []): int
    {
        return $this->postJson('/api/v1/meetings', ['company_id' => $c->id, 'title' => 'Dispatch briefing', 'starts_at' => now()->toISOString(), 'ends_at' => now()->addHour()->toISOString(), 'invitee_ids' => $invitees])->assertCreated()->assertJsonPath('data.provider', 'webrtc_native')->json('data.id');
    }

    public function test_native_meeting_exchanges_signals_and_removes_them_when_peer_leaves(): void
    {
        [$admin, $c] = $this->workspace();
        $other = $this->member($c, 'operations-manager');
        $id = $this->meeting($c);
        $a = $this->postJson("/api/v1/meetings/$id/rtc/join")->assertOk()->assertJsonPath('data.max_recommended_peers', 6)->json('data.peer_id');
        $this->assertDatabaseHas('meetings', ['id' => $id, 'status' => 'live']);
        Sanctum::actingAs($other);
        $b = $this->postJson("/api/v1/meetings/$id/rtc/join", ['video_enabled' => false])->assertOk()->assertJsonCount(1, 'data.peers')->json('data.peer_id');
        Sanctum::actingAs($admin);
        $offer = $this->postJson("/api/v1/meetings/$id/rtc/signals", ['from_peer_id' => $a, 'to_peer_id' => $b, 'type' => 'offer', 'payload' => ['sdp' => 'offer-sdp']])->assertCreated()->json('data.id');
        Sanctum::actingAs($other);
        $this->getJson("/api/v1/meetings/$id/rtc/signals?peer_id=$b&after_id=0&screen_sharing=1")->assertOk()->assertJsonPath('data.signals.0.id', $offer)->assertJsonPath('data.signals.0.payload.sdp', 'offer-sdp');
        $this->getJson("/api/v1/meetings/$id/rtc/signals?peer_id=$b&after_id=$offer")->assertOk()->assertJsonCount(0, 'data.signals');
        foreach (['answer', 'ice'] as $type) {
            $this->postJson("/api/v1/meetings/$id/rtc/signals", ['from_peer_id' => $b, 'to_peer_id' => $a, 'type' => $type, 'payload' => ['value' => $type]])->assertCreated();
        }
        $this->postJson("/api/v1/meetings/$id/rtc/leave", ['peer_id' => $b])->assertOk()->assertJsonPath('data.ok', true);
        $this->assertDatabaseMissing('meeting_peers', ['peer_id' => $b]);
        $this->assertDatabaseCount('meeting_signals', 0);
    }

    public function test_driver_access_is_invitation_only_and_peer_ids_cannot_be_impersonated(): void
    {
        [$admin, $c] = $this->workspace();
        $driver = $this->member($c, 'driver');
        $id = $this->meeting($c, [$driver->id]);
        $closed = $this->meeting($c);
        $a = $this->postJson("/api/v1/meetings/$id/rtc/join")->json('data.peer_id');
        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/meetings/$closed/rtc/join")->assertNotFound();
        $b = $this->postJson("/api/v1/meetings/$id/rtc/join")->assertOk()->json('data.peer_id');
        $this->getJson("/api/v1/meetings/$id/rtc/signals?peer_id=$a")->assertNotFound();
        $this->postJson("/api/v1/meetings/$id/rtc/leave", ['peer_id' => $a])->assertNotFound();
        $this->postJson("/api/v1/meetings/$id/rtc/signals", ['from_peer_id' => $a, 'to_peer_id' => $b, 'type' => 'offer', 'payload' => ['sdp' => 'x']])->assertNotFound();
        $this->postJson("/api/v1/meetings/$id/rtc/signals", ['from_peer_id' => $b, 'to_peer_id' => $a, 'type' => 'ice', 'payload' => ['candidate' => str_repeat('x', 32769)]])->assertUnprocessable();
        $this->postJson("/api/v1/meetings/$id/rtc/signals", ['from_peer_id' => $b, 'to_peer_id' => $a, 'type' => 'ice', 'payload' => 'invalid'])->assertUnprocessable();
        $outsider = $this->member(Company::factory()->create(), 'system-administrator');
        Sanctum::actingAs($outsider);
        $this->postJson("/api/v1/meetings/$id/rtc/join")->assertNotFound();
    }

    public function test_peers_expire_and_ended_meetings_reject_join_and_poll(): void
    {
        [$admin, $c] = $this->workspace();
        $id = $this->meeting($c);
        $a = $this->postJson("/api/v1/meetings/$id/rtc/join")->json('data.peer_id');
        $this->travel(16)->seconds();
        $this->getJson("/api/v1/meetings/$id/rtc/signals?peer_id=$a")->assertNotFound();
        $this->postJson("/api/v1/meetings/$id/rtc/join")->assertOk();
        $this->assertDatabaseMissing('meeting_peers', ['peer_id' => $a]);
        $this->patchJson("/api/v1/meetings/$id", ['status' => 'ended'])->assertOk();
        $this->postJson("/api/v1/meetings/$id/rtc/join")->assertConflict();
        $this->getJson("/api/v1/meetings/$id/rtc/signals?peer_id=$a")->assertConflict();
    }

    public function test_turn_credentials_are_returned_only_for_authorized_meeting_members(): void
    {
        [$admin, $c] = $this->workspace();
        config(['meetings.turn_urls' => ['turn:relay.example.com:3478'], 'meetings.turn_secret' => 'test-relay-secret']);
        $id = $this->meeting($c);
        $ice = $this->postJson("/api/v1/meetings/$id/rtc/join")->assertOk()->json('data.ice_servers.1');
        $this->assertSame(['turn:relay.example.com:3478'], $ice['urls']);
        $this->assertSame(base64_encode(hash_hmac('sha1', $ice['username'], 'test-relay-secret', true)), $ice['credential']);
    }

    public function test_user_deletion_preserves_history_revokes_tokens_and_removes_membership(): void
    {
        [$admin, $c] = $this->workspace();
        $staff = $this->member($c, 'operations-manager');
        $staff->createToken('phone');
        $message = Message::create(['company_id' => $c->id, 'sender_user_id' => $staff->id, 'channel' => 'dispatch', 'body' => 'Historical note']);
        RecordAudit::write($staff, 'message.sent', $message);
        $this->deleteJson('/api/v1/users/'.$staff->id.'?company_id='.$c->id)->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSoftDeleted($staff);
        $this->assertSame(0, $staff->tokens()->count());
        $this->assertSame($staff->name, $message->fresh()->sender->name);
        $this->getJson('/api/v1/audit-events?company_id='.$c->id.'&action=message.sent')->assertOk()->assertJsonPath('data.0.actor_name', $staff->name);
        Notification::fake([AccountInvitation::class]);
        $this->postJson('/api/v1/invitations', ['company_id' => $c->id, 'email' => $staff->email, 'role' => 'operations-manager'])->assertCreated();
        Notification::assertSentOnDemand(AccountInvitation::class);
        $this->assertDatabaseHas('audit_events', ['action' => 'user.deleted', 'subject_id' => $staff->id]);
        $this->getJson('/api/v1/users?company_id='.$c->id)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_deletion_blocks_self_last_administrator_and_privileged_hr_targets(): void
    {
        [$admin, $c] = $this->workspace();
        $this->deleteJson('/api/v1/users/'.$admin->id.'?company_id='.$c->id)->assertConflict();
        $hr = $this->member($c, 'hr-admin-manager');
        $ceo = $this->member($c, 'ceo');
        Sanctum::actingAs($hr);
        $this->deleteJson('/api/v1/users/'.$ceo->id.'?company_id='.$c->id)->assertForbidden();
        $this->deleteJson('/api/v1/users/'.$admin->id.'?company_id='.$c->id)->assertForbidden();
        $platform = User::factory()->create(['is_platform_admin' => true]);
        Sanctum::actingAs($platform);
        $this->deleteJson('/api/v1/users/'.$admin->id.'?company_id='.$c->id)->assertConflict();
        $this->assertModelExists($admin);
    }

    public function test_removing_one_membership_keeps_other_company_access_and_rejects_cross_tenant_removal(): void
    {
        [$admin, $c] = $this->workspace();
        $other = Company::factory()->create();
        $staff = $this->member($c, 'operations-manager');
        $staff->companies()->attach($other->id);
        $staff->createToken('phone');
        $this->deleteJson('/api/v1/users/'.$staff->id.'?company_id='.$other->id)->assertNotFound();
        $this->deleteJson('/api/v1/users/'.$staff->id.'?company_id='.$c->id)->assertOk();
        $this->assertNotSoftDeleted($staff);
        $this->assertSame([$other->id], $staff->companies()->pluck('companies.id')->all());
        $this->assertSame(1, $staff->fresh()->auth_version);
        $this->assertSame(0, $staff->tokens()->count());
    }

    public function test_role_overrides_change_actual_authorization_only_in_selected_company_and_reset(): void
    {
        [$admin, $c] = $this->workspace();
        $other = Company::factory()->create();
        $staff = $this->member($c, 'operations-manager');
        $staff->companies()->attach($other->id);
        $this->patchJson('/api/v1/roles/operations-manager', ['company_id' => $c->id, 'permissions' => ['companies.view', 'roles.view']])->assertOk()->assertJsonPath('data.is_customized', true);
        $roles = $this->getJson('/api/v1/roles?company_id='.$c->id)->assertOk()->json('data');
        $this->assertSame(['companies.view', 'roles.view'], collect($roles)->firstWhere('name', 'operations-manager')['permissions']);
        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/auth/me?company_id='.$c->id)->assertOk()->assertJsonPath('data.permissions', ['companies.view', 'roles.view']);
        $this->getJson('/api/v1/vehicles?company_id='.$c->id)->assertForbidden();
        $this->getJson('/api/v1/vehicles?company_id='.$other->id)->assertOk();
        $this->getJson('/api/v1/vehicles')->assertForbidden();
        $this->patchJson('/api/v1/roles/operations-manager', ['company_id' => $c->id, 'permissions' => ['vehicles.manage']])->assertForbidden();
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/roles/operations-manager/reset', ['company_id' => $c->id])->assertOk()->assertJsonPath('data.is_customized', false);
        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/vehicles?company_id='.$c->id)->assertOk();
    }

    public function test_role_lockout_unknown_permissions_and_branch_admin_are_rejected(): void
    {
        [$admin, $c] = $this->workspace();
        $this->patchJson('/api/v1/roles/system-administrator', ['company_id' => $c->id, 'permissions' => ['users.manage']])->assertUnprocessable();
        $this->patchJson('/api/v1/roles/operations-manager', ['company_id' => $c->id, 'permissions' => ['imaginary.manage']])->assertUnprocessable();
        $b = Branch::factory()->create(['company_id' => $c->id]);
        $admin->companies()->updateExistingPivot($c->id, ['branch_id' => $b->id]);
        $this->patchJson('/api/v1/roles/operations-manager', ['company_id' => $c->id, 'permissions' => []])->assertForbidden();
    }

    private function smtp(): array
    {
        return ['provider' => 'google_workspace', 'host' => 'smtp.gmail.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'mailer@example.com', 'password' => 'example-app-password', 'from_name' => 'DriveCore Company', 'from_address' => 'mailer@example.com', 'is_enabled' => true];
    }

    public function test_mail_settings_encrypt_secrets_preserve_blank_password_and_send_test(): void
    {
        [$admin, $c] = $this->workspace();
        $url = '/api/v1/companies/'.$c->id.'/mail-settings';
        $this->patchJson($url, $this->smtp())->assertOk()->assertJsonPath('data.has_password', true)->assertJsonMissingPath('data.password')->assertJsonMissingPath('data.password_encrypted');
        $encrypted = CompanyMailSetting::first()->getRawOriginal('password_encrypted');
        $this->assertStringNotContainsString('example-app-password', $encrypted);
        $this->patchJson($url, ['password' => '', 'from_name' => 'Updated company'])->assertOk();
        $this->assertSame('example-app-password', CompanyMailSetting::first()->password_encrypted);
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('raw')->once()->andReturn(new \stdClass);
        $this->mock(CompanyMail::class)->shouldReceive('mailer')->once()->with(Mockery::on(fn ($s) => $s->company_id === $c->id))->andReturn($mailer);
        $this->postJson($url.'/test', ['to_email' => 'recipient@example.com'])->assertOk()->assertJsonPath('data.ok', true);
        $this->getJson($url)->assertOk()->assertJsonPath('data.last_test_status', 'passed')->assertJsonPath('data.has_password', true);
    }

    public function test_smtp_errors_are_actionable_without_exposing_credentials_and_other_tenants_cannot_read(): void
    {
        [$admin, $c] = $this->workspace();
        $url = '/api/v1/companies/'.$c->id.'/mail-settings';
        $this->patchJson($url, $this->smtp())->assertOk();
        $this->mock(CompanyMail::class)->shouldReceive('mailer')->once()->andThrow(new \RuntimeException('secret-password in transport exception'));
        $result = $this->postJson($url.'/test', ['to_email' => 'recipient@example.com'])->assertUnprocessable();
        $this->assertStringNotContainsString('secret-password', $result->getContent());
        $this->assertDatabaseHas('company_mail_settings', ['company_id' => $c->id, 'last_test_status' => 'failed']);
        Sanctum::actingAs($this->member(Company::factory()->create(), 'system-administrator'));
        $this->getJson($url)->assertNotFound();
    }

    public function test_company_invitation_and_password_reset_select_company_mail_channel(): void
    {
        [$admin, $c] = $this->workspace();
        Notification::fake();
        $this->postJson('/api/v1/invitations', ['company_id' => $c->id, 'email' => 'invitee@example.com', 'role' => 'operations-manager'])->assertCreated();
        Notification::assertSentOnDemand(AccountInvitation::class, fn ($n, $channels) => $n->companyId === $c->id && $channels === [CompanyMailChannel::class]);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $admin->email, 'company_id' => $c->id])->assertOk();
        Notification::assertSentTo($admin, CompanyPasswordReset::class, fn ($n) => $n->companyId === $c->id);
    }

    public function test_finance_manager_can_create_quotations_after_reseed(): void
    {
        [$admin, $c] = $this->workspace();
        $finance = $this->member($c, 'finance-manager');
        $b = Branch::factory()->create(['company_id' => $c->id]);
        $customer = Customer::factory()->create(['company_id' => $c->id, 'branch_id' => $b->id]);
        $vehicle = Vehicle::factory()->create(['company_id' => $c->id, 'branch_id' => $b->id, 'status' => 'available', 'daily_rate_minor' => 10000]);
        Sanctum::actingAs($finance);
        $this->postJson('/api/v1/quotations', ['company_id' => $c->id, 'branch_id' => $b->id, 'customer_id' => $customer->id, 'vehicle_ids' => [$vehicle->id], 'starts_at' => now()->toISOString(), 'ends_at' => now()->addDay()->toISOString()])->assertCreated();
    }

    public function test_company_channel_delivers_with_isolated_mailer_and_disabled_company_uses_global_mail(): void
    {
        [$admin, $c] = $this->workspace();
        $this->patchJson('/api/v1/companies/'.$c->id.'/mail-settings', $this->smtp())->assertOk();
        $transport = new ArrayTransport;
        $mailer = new Mailer('company-test', app('view'), $transport, app('events'));
        $mailer->alwaysFrom('mailer@example.com', 'Company sender');
        $this->mock(CompanyMail::class)->shouldReceive('mailer')->once()->with(Mockery::on(fn ($settings) => $settings->company_id === $c->id))->andReturn($mailer);
        $notice = new AccountInvitation('sample-invitation-token', 'Company <script>unsafe</script>', $c->id);
        $channel = app(CompanyMailChannel::class);
        $notifiable = (new AnonymousNotifiable)->route('mail', 'invitee@example.com');

        $channel->send($notifiable, $notice);

        $message = $transport->messages()->first()->getOriginalMessage();
        $this->assertSame('mailer@example.com', $message->getFrom()[0]->getAddress());
        $this->assertSame('invitee@example.com', $message->getTo()[0]->getAddress());
        $this->assertStringNotContainsString('<script>unsafe</script>', $message->getHtmlBody());
        $this->assertStringContainsString('sample-invitation-token', $message->getHtmlBody());
        CompanyMailSetting::first()->update(['is_enabled' => false]);
        $channel->send($notifiable, $notice);
        $global = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertSame(config('mail.from.address'), $global->getFrom()[0]->getAddress());
        $this->assertCount(1, $transport->messages());
    }

    public function test_smtp_rejects_private_destinations_before_opening_a_connection(): void
    {
        $this->workspace();
        $settings = new CompanyMailSetting($this->smtp());
        $settings->host = '127.0.0.1';
        $this->expectException(ValidationException::class);

        app(CompanyMail::class)->mailer($settings);
    }

    public function test_signal_targets_cannot_cross_meetings_and_scheduled_cleanup_removes_stale_data(): void
    {
        [$admin, $c] = $this->workspace();
        $first = $this->meeting($c);
        $second = $this->meeting($c);
        $a = $this->postJson("/api/v1/meetings/$first/rtc/join")->json('data.peer_id');
        $b = $this->postJson("/api/v1/meetings/$second/rtc/join")->json('data.peer_id');
        $this->postJson("/api/v1/meetings/$first/rtc/signals", ['from_peer_id' => $a, 'to_peer_id' => $b, 'type' => 'offer', 'payload' => ['sdp' => 'x']])->assertNotFound();
        $this->travel(16)->seconds();

        $this->artisan('drivecore:prune-meeting-signaling')->assertSuccessful();

        $this->assertDatabaseCount('meeting_peers', 0);
        $this->assertDatabaseCount('meeting_signals', 0);
    }
}
