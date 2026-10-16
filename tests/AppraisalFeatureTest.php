<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Cheft\Appraisal\Models\AppraisalCase;
use Cheft\Appraisal\Models\Media;
use Cheft\Appraisal\Models\Message;
use Cheft\Appraisal\Models\Otp;
use Cheft\Appraisal\Services\Sms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class AppraisalFeatureTest extends TestCase
{
    use RefreshDatabase;

    private int $caseOwnerSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('appraisal');

        config([
            'appraisal.disk' => 'appraisal',
            'appraisal.min_images' => 1,
            'appraisal.max_images' => 12,
            'appraisal.max_image_kb' => 20480,
            'appraisal.otp_minutes' => 3,
            'appraisal.otp_attempts' => 5,
        ]);
    }

    private function user(
        array $permissions = [],
        string $mobile = '+989351234567'
    ): User {
        $role = new Role;
        $role->name = 'test_'.bin2hex(random_bytes(4));
        $role->title = 'Test';
        $role->save();

        foreach (array_unique($permissions) as $name) {
            $permission = Permission::firstOrCreate(
                ['name' => $name],
                ['group' => 'appraisal']
            );

            $role->permissions()->attach($permission);
        }

        $user = new User;
        $user->name = 'Test User';
        $user->mobile = $mobile;
        $user->mobile_verified_at = now();
        $user->role_id = $role->id;
        $user->save();

        return $user;
    }

    private function staff(
        array $permissions,
        string $mobile = '+989121234567'
    ): User {
        return $this->user(
            ['panel.access', ...$permissions],
            $mobile
        );
    }

    private function caseFor(
        ?User $expert = null,
        string $status = 'submitted'
    ): AppraisalCase {
        $mobile = '+98935'.str_pad(
            (string) (++$this->caseOwnerSequence),
            7,
            '0',
            STR_PAD_LEFT
        );

        $user = $this->user([], $mobile);

        return AppraisalCase::create([
            'user_id' => $user->id,
            'tracking' => strtoupper(bin2hex(random_bytes(8))),
            'declared' => [
                'title' => 'اثر اعلام‌شده',
                'artist' => 'هنرمند اعلام‌شده',
            ],
            'expert_id' => $expert?->id,
            'status' => $status,
            'revision' => 1,
        ]);
    }

    private function portal(AppraisalCase $case): static
    {
        return $this->actingAs($case->user);
    }

    private function ready(AppraisalCase $case): void
    {
        $case->update([
            'review' => [
                'title' => 'اثر نهایی',
                'artist' => 'هنرمند تشخیص‌داده‌شده',
            ],
            'decision' => 'approved',
            'public_note' => 'نتیجه مستدل',
            'internal_note' => 'یادداشت محرمانه',
        ]);
    }

    private function smsMock(): array
    {
        $box = (object) ['code' => null];

        $mock = Mockery::mock(Sms::class)->makePartial();

        $mock->shouldReceive('send')
            ->andReturnUsing(function ($event, $mobile, $values) use ($box) {
                $box->code = $values['code'] ?? null;
            });

        $this->app->instance(Sms::class, $mock);

        return [$mock, $box];
    }

    private function signature(User $expert, AppraisalCase $case)
    {
        $this->actingAs($expert)
            ->post(route('panel.appraisal.signature', $case))
            ->assertRedirect(route('panel.appraisal.confirm', $case));

        $this->withCookie(
            config('session.cookie'),
            $this->app['session']->getId()
        );

        return $this->get(route('panel.appraisal.confirm', $case))
            ->assertOk();
    }

    public function test_guest_is_redirected_to_cheft_login_with_intended_url(): void
    {
        $url = route('appraisal.index');

        $this->get($url)
            ->assertRedirect(route('login'))
            ->assertSessionHas('url.intended', $url);
    }

    public function test_legacy_applicant_session_does_not_authenticate_a_guest(): void
    {
        $this->withSession([
            'appraisal_applicant' => 123,
            'appraisal_expires' => time() + 3600,
        ])->get(route('appraisal.index'))
            ->assertRedirect(route('login'));
    }

    public function test_authenticated_user_can_access_only_cases_linked_to_their_account(): void
    {
        $case = $this->caseFor();
        $owner = $case->user;

        $this->actingAs($owner)
            ->get(route('appraisal.index'))
            ->assertOk();

        $this->get(route('appraisal.show', $case))
            ->assertOk();

        $other = $this->user([], '+989361234567');

        $this->actingAs($other)
            ->get(route('appraisal.show', $case))
            ->assertNotFound();

        $this->assertDatabaseHas('appraisal_cases', [
            'id' => $case->id,
            'user_id' => $owner->id,
        ]);
    }

    public function test_applicant_cannot_read_another_case_or_image(): void
    {
        $case = $this->caseFor();
        $other = $this->user([], '+989361234567');

        $media = Media::create([
            'case_id' => $case->id,
            'path' => 'private.jpg',
            'mime' => 'image/jpeg',
            'name' => 'x.jpg',
            'bytes' => 10,
        ]);

        $this->actingAs($other)
            ->get(route('appraisal.show', $case))
            ->assertNotFound();

        $this->get(route('appraisal.media', $media))->assertNotFound();
    }

    public function test_only_assigned_expert_can_view_and_review_a_case(): void
    {
        $expert = $this->staff(['appraisal.view', 'appraisal.review']);
        $other = $this->staff(
            ['appraisal.view', 'appraisal.review'],
            '+989121234568'
        );

        $case = $this->caseFor($expert, 'assigned');

        $this->actingAs($other)
            ->get(route('panel.appraisal.show', $case))
            ->assertForbidden();

        $this->post(route('panel.appraisal.review', $case), [
            'fields' => ['title' => 'x'],
            'revision' => 1,
        ])->assertForbidden();

        $this->actingAs($expert)
            ->get(route('panel.appraisal.show', $case))
            ->assertOk();
    }

    public function test_locale_switch_after_upload_stays_on_the_case_page(): void
    {
        $case = $this->caseFor(null, 'draft');
        $this->portal($case);
        $response = $this->postJson(route('appraisal.upload', $case), [
            'category' => 'front',
            'image' => UploadedFile::fake()->image('front.jpg'),
        ])->assertCreated();
        $page = route('appraisal.show', $case);
        $this->get($page)->assertOk();
        $this->get(route('appraisal.media', $response->json('id')))->assertOk();
        $this->assertSame($page, session()->previousUrl());
        $this->post(route('locale.update'), ['locale' => 'en_US'])
            ->assertRedirect($page)->assertSessionHas('locale', 'en_US');
    }

    public function test_image_picker_is_rendered_with_the_shared_engine_and_assets(): void
    {
        $case = $this->caseFor(null, 'draft');
        $this->portal($case);
        $this->get(route('appraisal.show', $case))
            ->assertOk()
            ->assertSee('data-cheft-uploader', false)
            ->assertSee('appraisal-images-front', false)
            ->assertSee('js/uploader.js?v=', false)
            ->assertSee('vendor/cheft-appraisal/appraisal.js?v=', false)
            ->assertDontSee('ap-card-gallery', false);
    }

    public function test_applicant_routes_live_under_the_panel_and_old_urls_are_removed(): void
    {
        $case = $this->caseFor(null, 'draft');
        $this->portal($case);
        $this->assertStringContainsString('/panel/my-appraisals', route('appraisal.index'));
        $this->get(route('appraisal.index'))->assertOk();
        $this->get(route('appraisal.show', $case))->assertOk();
        $this->get('/appraisal')->assertNotFound();
        $this->get('/my-account')->assertNotFound();
        $this->get(route('panel.appraisal.index'))->assertForbidden();
    }

    public function test_ajax_upload_submission_and_private_image_access(): void
    {
        $case = $this->caseFor(null, 'draft');
        $this->portal($case);

        $response = $this->postJson(route('appraisal.upload', $case), [
            'category' => 'front',
            'image' => UploadedFile::fake()->image('art.jpg', 800, 600),
        ])->assertCreated();

        $media = Media::findOrFail($response->json('id'));

        Storage::disk('appraisal')->assertExists($media->path);

        $this->get(route('appraisal.media', $media))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        foreach (['back', 'detail'] as $category) {
            $this->postJson(route('appraisal.upload', $case), [
                'category' => $category,
                'image' => UploadedFile::fake()->image($category.'.jpg'),
            ])->assertCreated();
        }

        $this->post(route('appraisal.save', $case), [
            'fields' => [
                'title' => 'اثر',
                'artist' => 'اطلاعات مالک',
                'owner_first_name' => 'نام',
                'owner_last_name' => 'نام خانوادگی',
                'owner_mobile' => '+989121234567',
                'owner_email' => 'owner@example.com',
                'owner_city' => 'تهران',
                'other_dimensions' => '20 در 30 سانتی‌متر',
                'certificate_description' => 'توضیحات گواهی',
                'provenance' => 'سابقه مالکیت',
                'physical_condition' => 'healthy',
                'offering_price' => 1000000,
            ],
            'capacity' => 'owner',
            'action' => 'submit',
        ])->assertRedirect();

        $this->assertSame('submitted', $case->fresh()->status);

        $this->assertDatabaseHas('appraisal_messages', [
            'case_id' => $case->id,
            'event' => 'submitted',
            'status' => 'pending',
        ]);

        $this->postJson(route('appraisal.upload', $case), [
            'category' => 'front',
            'image' => UploadedFile::fake()->image('second.jpg'),
        ])->assertConflict();

        $this->assertSame(3, $case->media()->count());
    }

    public function test_image_limit_rejects_upload_without_leaving_an_orphan_file(): void
    {
        config(['appraisal.max_images' => 1]);

        $case = $this->caseFor(null, 'draft');
        $this->portal($case);

        $this->postJson(route('appraisal.upload', $case), [
            'category' => 'front',
            'image' => UploadedFile::fake()->image('first.jpg'),
        ])->assertCreated();

        $before = Storage::disk('appraisal')->allFiles();

        $this->postJson(route('appraisal.upload', $case), [
            'category' => 'back',
            'image' => UploadedFile::fake()->image('second.jpg'),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->assertSame(1, $case->media()->count());

        $after = Storage::disk('appraisal')->allFiles();
        sort($before);
        sort($after);

        $this->assertSame($before, $after);
    }

    public function test_submission_requires_an_image_and_ignores_unknown_fields(): void
    {
        $case = $this->caseFor(null, 'draft');
        $this->portal($case);

        $data = [
            'fields' => [
                'title' => 'اثر',
                'evil' => 'unexpected',
                'owner_first_name' => 'نام',
                'owner_last_name' => 'نام خانوادگی',
                'owner_mobile' => '+989121234567',
                'owner_email' => 'owner@example.com',
                'owner_city' => 'تهران',
                'other_dimensions' => '20 در 30 سانتی‌متر',
                'certificate_description' => 'توضیحات گواهی',
                'provenance' => 'سابقه مالکیت',
                'physical_condition' => 'healthy',
                'offering_price' => 1000000,
            ],
            'capacity' => 'owner',
            'action' => 'submit',
        ];

        $this->post(route('appraisal.save', $case), $data)
            ->assertSessionHasErrors('images');

        $this->assertSame('draft', $case->fresh()->status);

        $data['action'] = 'draft';

        $this->post(route('appraisal.save', $case), $data)->assertRedirect();

        $this->assertArrayNotHasKey('evil', $case->fresh()->declared);
    }

    public function test_expert_information_is_separate_and_stale_reviews_are_rejected(): void
    {
        $expert = $this->staff(['appraisal.view', 'appraisal.review']);
        $case = $this->caseFor($expert, 'assigned');
        $declared = $case->declared;

        $data = [
            'fields' => ['title' => 'اصلاح کارشناسی'],
            'revision' => 1,
            'decision' => 'approved',
            'public_note' => 'توضیح',
        ];

        $this->actingAs($expert)
            ->post(route('panel.appraisal.review', $case), $data)
            ->assertRedirect();

        $this->assertSame($declared, $case->fresh()->declared);
        $this->assertSame('اصلاح کارشناسی', $case->fresh()->review['title']);

        $this->post(route('panel.appraisal.review', $case), $data)
            ->assertSessionHasErrors('revision');
    }

    public function test_wrong_otp_attempts_persist_and_valid_otp_cannot_be_reused(): void
    {
        [, $box] = $this->smsMock();

        $expert = $this->staff(['appraisal.view', 'appraisal.review']);
        $case = $this->caseFor($expert, 'reviewing');
        $this->ready($case);

        $response = $this->signature($expert, $case);
        $challenge = $response->viewData('challenge');
        $wrong = $box->code === '111111' ? '222222' : '111111';

        $this->post(route('panel.appraisal.finalize', $case), [
            'challenge' => $challenge,
            'code' => $wrong,
        ])->assertSessionHasErrors('code');

        $this->assertSame(1, Otp::findOrFail($challenge)->attempts);
        $this->assertSame(0, $case->reports()->count());

        $this->post(route('panel.appraisal.finalize', $case), [
            'challenge' => $challenge,
            'code' => $box->code,
        ])->assertRedirect();

        $this->assertSame('finalized', $case->fresh()->status);
        $this->assertSame(1, $case->reports()->count());

        $this->post(route('panel.appraisal.finalize', $case), [
            'challenge' => $challenge,
            'code' => $box->code,
        ])->assertConflict();

        $this->assertSame(1, $case->reports()->count());

        $this->assertDatabaseHas('appraisal_messages', [
            'case_id' => $case->id,
            'event' => 'result',
        ]);
    }

    public function test_persian_digits_are_accepted_for_signature_confirmation(): void
    {
        [, $box] = $this->smsMock();

        $expert = $this->staff(['appraisal.view', 'appraisal.review']);
        $case = $this->caseFor($expert, 'reviewing');
        $this->ready($case);

        $response = $this->signature($expert, $case);

        $code = strtr($box->code, [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳',
            '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷',
            '8' => '۸', '9' => '۹',
        ]);

        $this->post(route('panel.appraisal.finalize', $case), [
            'challenge' => $response->viewData('challenge'),
            'code' => $code,
        ])->assertRedirect();

        $this->assertSame('finalized', $case->fresh()->status);
        $this->assertSame(1, $case->reports()->count());
    }

    public function test_changed_report_invalidates_the_signature_otp(): void
    {
        [, $box] = $this->smsMock();

        $expert = $this->staff(['appraisal.view', 'appraisal.review']);
        $case = $this->caseFor($expert, 'reviewing');
        $this->ready($case);

        $response = $this->signature($expert, $case);

        $case->update([
            'public_note' => 'نسخه تغییر کرده',
            'revision' => 2,
        ]);

        $this->post(route('panel.appraisal.finalize', $case), [
            'challenge' => $response->viewData('challenge'),
            'code' => $box->code,
        ])->assertSessionHasErrors('code');

        $this->assertSame(0, $case->reports()->count());
    }

    public function test_signature_otp_locks_after_maximum_failed_attempts(): void
    {
        [, $box] = $this->smsMock();

        $expert = $this->staff(['appraisal.view', 'appraisal.review']);
        $case = $this->caseFor($expert, 'reviewing');
        $this->ready($case);

        $response = $this->signature($expert, $case);
        $challenge = $response->viewData('challenge');
        $wrong = $box->code === '111111' ? '222222' : '111111';

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('panel.appraisal.finalize', $case), [
                'challenge' => $challenge,
                'code' => $wrong,
            ])->assertSessionHasErrors('code');
        }

        $this->post(route('panel.appraisal.finalize', $case), [
            'challenge' => $challenge,
            'code' => $box->code,
        ])->assertSessionHasErrors('code');

        $this->assertSame(5, Otp::findOrFail($challenge)->attempts);
        $this->assertSame(0, $case->reports()->count());
    }

    public function test_expired_otp_cannot_publish_a_report(): void
    {
        [, $box] = $this->smsMock();

        $expert = $this->staff(['appraisal.view', 'appraisal.review']);
        $case = $this->caseFor($expert, 'reviewing');
        $this->ready($case);

        $response = $this->signature($expert, $case);
        $challenge = $response->viewData('challenge');

        Otp::whereKey($challenge)->update([
            'expires_at' => now()->subSecond(),
        ]);

        $this->post(route('panel.appraisal.finalize', $case), [
            'challenge' => $challenge,
            'code' => $box->code,
        ])->assertSessionHasErrors('code');

        $this->assertSame(0, $case->reports()->count());
    }

    public function test_applicant_result_hides_internal_notes_and_accepts_one_response(): void
    {
        $expert = $this->staff(['appraisal.view', 'appraisal.review']);
        $case = $this->caseFor($expert, 'finalized');
        $this->ready($case);

        $case->reports()->create([
            'expert_id' => $expert->id,
            'revision' => 1,
            'fields' => $case->review,
            'decision' => 'approved',
            'public_note' => 'عمومی',
            'internal_note' => 'SECRET-INTERNAL-NOTE',
            'digest' => str_repeat('a', 64),
            'signed_at' => now(),
        ]);

        $this->portal($case)
            ->get(route('appraisal.show', $case))
            ->assertOk()
            ->assertDontSee('SECRET-INTERNAL-NOTE');

        $this->post(route('appraisal.respond', $case), [
            'choice' => 'accept',
            'comment' => 'نظر من',
        ])->assertRedirect();

        $this->post(route('appraisal.respond', $case), [
            'choice' => 'reconsider',
        ])->assertConflict();

        $this->assertSame(1, $case->responses()->count());
    }

    public function test_information_request_and_reopen_preserve_history(): void
    {
        $expert = $this->staff([
            'appraisal.view',
            'appraisal.review',
            'appraisal.manage',
        ]);

        $case = $this->caseFor($expert, 'assigned');

        $this->actingAs($expert)
            ->post(route('panel.appraisal.information', $case), [
                'information_note' => 'عکس پشت اثر',
            ])->assertRedirect();

        $this->assertSame('needs_information', $case->fresh()->status);

        $this->assertDatabaseHas('appraisal_messages', [
            'case_id' => $case->id,
            'event' => 'information',
        ]);

        $case->update(['status' => 'finalized']);

        $case->reports()->create([
            'expert_id' => $expert->id,
            'revision' => 1,
            'fields' => ['title' => 'قبلی'],
            'decision' => 'rejected',
            'public_note' => 'قبلی',
            'digest' => str_repeat('b', 64),
            'signed_at' => now(),
        ]);

        $this->post(route('panel.appraisal.reopen', $case), [
            'reason' => 'بازبینی',
        ])->assertRedirect();

        $this->assertSame('assigned', $case->fresh()->status);
        $this->assertSame(1, $case->reports()->count());
    }

    public function test_restricted_staff_and_unverified_expert_cannot_finalize(): void
    {
        $expert = $this->staff(['appraisal.view', 'appraisal.review']);
        $case = $this->caseFor($expert, 'reviewing');
        $this->ready($case);

        $expert->mobile_verified_at = null;
        $expert->save();

        $this->actingAs($expert)
            ->post(route('panel.appraisal.signature', $case))
            ->assertSessionHasErrors('mobile');

        $expert->restricted_at = now();
        $expert->save();

        $this->actingAs($expert)
            ->get(route('panel.appraisal.show', $case))
            ->assertRedirect(route('panel.restricted'));
    }

    public function test_module_settings_are_integrated_with_cheft_settings(): void
    {
        $manager = $this->staff(['appraisal.settings', 'settings.sms.view', 'sms.logs.view']);

        $this->actingAs($manager)
            ->get(route('panel.settings.index', ['tab' => 'appraisal']))
            ->assertOk()
            ->assertSee(__('appraisal::ui.settings_images'))
            ->assertDontSee('name="signature_pattern"', false);

        $this->get(route('panel.settings.index', ['tab' => 'sms']))->assertOk()
            ->assertSee(__('appraisal::ui.settings_event_signature'));

        $this->get(route('panel.appraisal.messages'))
            ->assertRedirect(route('panel.sms.logs', ['module' => 'appraisal']));

        $other = $this->staff(['appraisal.view'], '+989121234569');

        $this->actingAs($other)
            ->post(route('panel.appraisal.settings'), [])
            ->assertForbidden();
    }

    public function test_authenticated_user_can_create_multiple_cases(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->get(route('appraisal.index'))
            ->assertOk();

        $this->post(route('appraisal.create'))->assertRedirect();
        $this->post(route('appraisal.create'))->assertRedirect();

        $this->assertSame(
            2,
            AppraisalCase::where('user_id', $user->id)->count()
        );

        $this->assertSame(1, User::count());
    }

    public function test_sms_mapping_uses_the_cheft_gateway_credentials(): void
    {
        Setting::create([
            'group' => 'appraisal',
            'key' => 'submitted_provider',
            'value' => 'smsir',
        ]);

        Setting::create([
            'group' => 'appraisal',
            'key' => 'submitted_pattern',
            'value' => '12345',
        ]);

        Setting::create([
            'group' => 'appraisal',
            'key' => 'submitted_mapping',
            'value' => '{"tracking":"TRACKING"}',
        ]);

        config(['sms.providers.smsir.api_key' => 'test-key']);

        Http::preventStrayRequests();

        Http::fake([
            'api.sms.ir/*' => Http::response(['status' => 1, 'data' => ['messageId' => 89545112, 'cost' => 1.0]], 200),
        ]);

        app(Sms::class)->send(
            'submitted',
            '+989121234567',
            ['tracking' => 'ABC123']
        );

        Http::assertSent(fn ($request) => $request['mobile'] === '09121234567'
            && $request['templateId'] === 12345
            && $request['parameters'][0]['name'] === 'TRACKING'
            && $request['parameters'][0]['value'] === 'ABC123'
        );
    }

    public function test_notification_delivery_failure_does_not_undo_case_submission(): void
    {
        $case = $this->caseFor();

        $mock = Mockery::mock(Sms::class)->makePartial();

        $mock->shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('Simulated delivery failure'));

        $this->app->instance(Sms::class, $mock);

        $mock->enqueue('submitted', $case);

        $message = Message::firstOrFail();
        $mock->deliver($message);

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertSame('submitted', $case->fresh()->status);
        $this->assertSame(1, $message->fresh()->attempts);
    }

    public function test_integrated_panel_menu_respects_module_permissions(): void
    {
        $user = $this->staff(['appraisal.view', 'appraisal.manage']);

        $this->actingAs($user)
            ->get(route('panel.dashboard'))
            ->assertOk()
            ->assertSee(route('panel.appraisal.index'), false)
            ->assertDontSee('/panel/appraisal/assets', false);
    }

    public function test_install_removes_the_legacy_assets_permission(): void
    {
        $this->staff(['appraisal.assets']);

        $this->assertDatabaseHas('permissions', [
            'name' => 'appraisal.assets',
        ]);

        $this->artisan('appraisal:install')->assertSuccessful();

        $this->assertDatabaseMissing('permissions', [
            'name' => 'appraisal.assets',
        ]);
    }

    public function test_assets_page_route_is_removed(): void
    {
        $this->actingAs($this->staff(['appraisal.view']))
            ->get('/panel/appraisal/assets')
            ->assertNotFound();
    }

    public function test_single_panel_menu_links_to_the_applicants_portal(): void
    {
        $user = $this->user();

        $this->actingAs($user)
            ->get(route('panel.profile'))
            ->assertOk()
            ->assertSee(route('appraisal.index'), false);

        $this->get(route('appraisal.index'))->assertOk();
    }

    public function test_unrelated_view_namespace_does_not_break_account_navigation(): void
    {
        $this->app['view']->addNamespace('unrelated_module', __DIR__);

        $this->actingAs($this->user())
            ->get(route('panel.profile'))
            ->assertOk();
    }
}
