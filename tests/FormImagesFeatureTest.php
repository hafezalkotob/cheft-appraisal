<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\Role;
use App\Models\User;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Intake\DefinitionFactory;
use Cheft\Appraisal\Models\Media;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Form;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class FormImagesFeatureTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private User $manager;

    private User $applicant;

    private CategoryRecord $category;

    private Form $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->withoutMiddleware(RequireProfileSections::class);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('appraisal');
        $this->manager = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        $this->applicant = $this->makeUser(Role::USER, ['mobile_verified_at' => now()]);
        $this->category = CategoryRecord::create(['name' => 'Dynamic image category']);
        $editor = app(DefinitionEditor::class);
        $publisher = app(DefinitionPublisher::class);
        $this->form = $editor->createForm($this->manager->id, 'applicant', 'image_intake', [$this->category->id]);
        $rows = [];
        foreach (['technique' => 'text', 'proof_image' => 'image', 'optional_detail' => 'image'] as $key => $type) {
            $field = $editor->createField($this->manager->id, $key, ['label' => $key, 'type' => $type]);
            $rows[] = ['field_id' => $field->id, 'required' => $key !== 'optional_detail', 'position' => count($rows)];
        }
        $editor->saveForm($this->form->id, $this->manager->id, $editor->formToken($this->form->fresh()), ['title' => $this->form->title, 'active' => true, 'category_ids' => [$this->category->id]], $rows);
        $workflow = app(DefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48);
        $publisher->publishWorkflow($workflow->id, $this->manager->id, true);
        $this->actingAs($this->applicant);
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function draft(): CaseFile
    {
        return app(CaseService::class)->create($this->applicant->id, $this->category->id, $this->key());
    }

    private function payload(CaseFile $case): array
    {
        return ['case_version' => $case->lock_version, 'form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'operation_key' => $this->key(), 'title' => 'Artwork', 'capacity' => 'owner',
            'declared_price_known' => true, 'declared_value_rial' => 2000000, 'answers' => ['technique' => 'Oil']];
    }

    public function test_registration_uses_direct_form_without_expert_form_or_fixed_image_categories(): void
    {
        $this->get(route('appraisal.intake.create'))->assertOk()->assertSee($this->category->name);
        $this->post(route('appraisal.intake.store'), ['category_id' => $this->category->id, 'operation_key' => $this->key()])->assertRedirect();
        $case = CaseFile::firstOrFail();
        self::assertNull($case->expert_form_id);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('technique')
            ->assertSee('name="images[proof_image]"', false)->assertSee('name="images[optional_detail]"', false)
            ->assertDontSee('name="category"', false)->assertDontSee('appraisal::');
        foreach (['/panel/my-appraisals', '/panel/my-appraisals/cases/OLD', '/panel/appraisal/cases/OLD', '/appraisal/request'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    public function test_required_image_uses_response_metadata_and_is_saved_privately_with_text_answers(): void
    {
        $case = $this->draft();
        $payload = $this->payload($case);
        $this->post(route('appraisal.intake.save', $case->id), $payload)->assertSessionHasNoErrors();
        $case->refresh();
        $this->post(route('appraisal.intake.submit', $case->id), ['case_version' => $case->lock_version, 'form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'operation_key' => $this->key()])
            ->assertSessionHasErrors('answers.proof_image');
        $payload = $this->payload($case);
        $payload['images'] = ['proof_image' => UploadedFile::fake()->image('customer-private-name.png', 20, 20)];
        $this->post(route('appraisal.intake.save', $case->id), $payload)->assertSessionHasNoErrors();
        $case->refresh();
        $media = Media::firstOrFail();
        self::assertSame('proof_image', $media->form_input_key);
        self::assertNotSame('customer-private-name.png', $media->name);
        self::assertSame((int) $media->id, $case->currentSubmission->answers['proof_image']);
        self::assertSame('Oil', $case->currentSubmission->answers['technique']);
        Storage::disk('appraisal')->assertExists($media->path);
        $url = route('appraisal.intake.images.show', ['case' => $case->id, 'media' => $media->id]);
        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()
            ->assertSee('name="remove_images[proof_image]"', false);
        $this->post(route('appraisal.intake.save', $case->id), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('appraisal_media', 1);
        $this->post(route('appraisal.intake.submit', $case->id), ['case_version' => $case->lock_version, 'form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'operation_key' => $this->key()])->assertSessionHasNoErrors();
        self::assertNotNull($case->fresh()->main_run_id);
        $this->actingAs($this->makeUser(Role::USER, ['mobile_verified_at' => now()]))->get($url)->assertNotFound();
    }

    public function test_saved_images_render_distinct_removal_controls_and_can_be_removed_individually(): void
    {
        $case = $this->draft();
        $payload = $this->payload($case);
        $payload['images'] = [
            'proof_image' => UploadedFile::fake()->image('proof.png', 20, 20),
            'optional_detail' => UploadedFile::fake()->image('detail.png', 20, 20),
        ];
        $this->post(route('appraisal.intake.save', $case->id), $payload)->assertSessionHasNoErrors();
        $case->refresh();
        $answers = $case->currentSubmission->answers;
        $response = $this->get(route('appraisal.intake.show', $case->id))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        foreach (['proof_image', 'optional_detail'] as $key) {
            $id = 'request-'.$case->id.'-'.$key;
            self::assertSame(1, $xpath->query('//input[@type="checkbox" and @id="'.$id.'-remove" and @name="remove_images['.$key.']"]')->length);
            self::assertSame(1, $xpath->query('//label[@for="'.$id.'-remove"]')->length);
            self::assertSame(1, $xpath->query('//input[@type="file" and @id="'.$id.'"]')->length);
        }

        $payload = $this->payload($case);
        $payload['answers'] = $answers;
        $payload['remove_images'] = ['optional_detail' => true];
        $this->post(route('appraisal.intake.save', $case->id), $payload)->assertSessionHasNoErrors();
        $case->refresh();
        self::assertSame($answers['proof_image'], $case->currentSubmission->answers['proof_image']);
        self::assertNull($case->currentSubmission->answers['optional_detail'] ?? null);
        self::assertSame('stored', Media::findOrFail($answers['proof_image'])->state);
        self::assertSame('retired', Media::findOrFail($answers['optional_detail'])->state);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()
            ->assertSee('name="remove_images[proof_image]"', false)
            ->assertDontSee('name="remove_images[optional_detail]"', false)
            ->assertSee('name="images[optional_detail]"', false);
    }

    public function test_foreign_image_ids_unknown_keys_and_invalid_file_types_are_rejected(): void
    {
        $case = $this->draft();
        $payload = $this->payload($case);
        $payload['images'] = ['proof_image' => UploadedFile::fake()->image('proof.png')];
        $this->post(route('appraisal.intake.save', $case->id), $payload)->assertSessionHasNoErrors();
        $other = $this->draft();
        $payload = $this->payload($other);
        $payload['answers']['proof_image'] = Media::firstOrFail()->id;
        $this->post(route('appraisal.intake.save', $other->id), $payload)->assertSessionHasErrors('answers.proof_image');
        $payload = $this->payload($other);
        $payload['images'] = ['unknown_key' => UploadedFile::fake()->image('unknown.png')];
        $this->post(route('appraisal.intake.save', $other->id), $payload)->assertSessionHasErrors('images');
        $payload['images'] = ['proof_image' => UploadedFile::fake()->create('payload.svg', 1, 'image/svg+xml')];
        $this->post(route('appraisal.intake.save', $other->id), $payload)->assertSessionHasErrors('images.proof_image');
        $this->assertDatabaseCount('appraisal_media', 1);
        self::assertSame(0, $other->fresh()->lock_version);
    }

    public function test_failed_multi_upload_rolls_back_metadata_and_cleans_written_files(): void
    {
        config(['appraisal.max_images' => 1]);
        $case = $this->draft();
        $payload = $this->payload($case);
        $payload['images'] = ['proof_image' => UploadedFile::fake()->image('one.png'), 'optional_detail' => UploadedFile::fake()->image('two.png')];
        $this->post(route('appraisal.intake.save', $case->id), $payload)->assertSessionHasErrors('images.optional_detail');
        $this->assertDatabaseCount('appraisal_media', 0);
        self::assertSame([], Storage::disk('appraisal')->allFiles());
        self::assertSame(0, $case->fresh()->lock_version);
    }

    public function test_changed_active_form_does_not_change_existing_image_requirements(): void
    {
        $old = $this->draft();
        $editor = app(DefinitionEditor::class);
        $next = $editor->cloneForm($this->form->id, $this->manager->id);
        $editor->saveForm($next->id, $this->manager->id, $editor->formToken($next), ['title' => 'Empty intake', 'active' => true, 'category_ids' => [$this->category->id]], []);
        $new = $this->draft();
        $this->get(route('appraisal.intake.show', $old->id))->assertOk()->assertSee('name="images[proof_image]"', false);
        $this->get(route('appraisal.intake.show', $new->id))->assertOk()->assertDontSee('type="file"', false);
        $payload = $this->payload($new);
        $payload['answers'] = [];
        $this->post(route('appraisal.intake.save', $new->id), $payload)->assertSessionHasNoErrors();
        $this->post(route('appraisal.intake.submit', $new->id), ['case_version' => $new->fresh()->lock_version, 'operation_key' => $this->key()])->assertSessionHasNoErrors();
    }
}
