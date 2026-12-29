<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Models\Next\CaseFile as AppraisalCase;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\CategoryRecord as Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class CategoryDeletionFeatureTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function category(string $name = 'Category to remove'): Category
    {
        return Category::create(['name' => $name, 'active' => true]);
    }

    public function test_category_slug_is_saved_and_unique_across_categories(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $this->post(route('panel.appraisal.categories.save'), ['name' => 'Painting', 'slug' => 'painting', 'active' => true])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('appraisal_categories', ['name' => 'Painting', 'slug' => 'painting']);
        $this->postJson(route('panel.appraisal.categories.save'), ['name' => 'Another category', 'slug' => 'painting', 'active' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->assertDatabaseCount('appraisal_categories', 1);
    }

    public function test_manager_can_delete_category_and_stale_edit_or_delete_links_return_not_found(): void
    {
        $this->actingAs($this->makeUser(Role::SUPER_ADMIN));
        $category = $this->category();
        $other = $this->category('Remaining category');
        $delete = route('panel.appraisal.categories.delete', $category);
        $edit = route('panel.appraisal.categories', ['edit' => $category->id]);
        $this->get($edit)->assertOk()->assertSee($delete, false)
            ->assertSee(__('appraisal::flow.delete_category', ['name' => $category->name]));

        $this->delete($delete)->assertRedirect(route('panel.appraisal.categories'))
            ->assertSessionHas('status', __('appraisal::flow.category_deleted'));
        $this->assertSoftDeleted($category);
        self::assertFalse(Category::withTrashed()->findOrFail($category->id)->active);
        self::assertNull(Category::find($category->id));
        self::assertNull(CategoryRecord::find($category->id));
        self::assertNotNull(Category::find($other->id));
        $this->get(route('panel.appraisal.categories'))->assertOk()
            ->assertDontSee($category->name)->assertSee($other->name);
        $this->get($edit)->assertNotFound();
        $this->post(route('panel.appraisal.categories.save', $category), [
            'name' => 'Stale update', 'active' => true,
        ])->assertNotFound();
        $this->delete($delete)->assertNotFound();
    }

    public function test_category_delete_requires_settings_permission_even_with_panel_access(): void
    {
        $actor = $this->makeUser(Role::ADMIN);
        $actor->role->permissions()->sync(Permission::where('name', 'panel.access')->pluck('id'));
        $category = $this->category();
        $this->actingAs($actor->fresh())->delete(route('panel.appraisal.categories.delete', $category))
            ->assertForbidden();
        self::assertNotNull(Category::find($category->id));
        self::assertTrue($category->fresh()->active);
    }

    public function test_deleted_category_forms_leave_definition_list_without_breaking_related_records(): void
    {
        $manager = $this->makeUser(Role::SUPER_ADMIN);
        $this->actingAs($manager);
        $category = $this->category();
        $editor = app(DefinitionEditor::class);
        $form = $editor->createForm($manager->id, 'applicant', 'Painting', [$category->id]);
        $case = AppraisalCase::create([
            'category_id' => $category->id, 'user_id' => $manager->id,
            'tracking' => 'CATEGORYDELETE',
        ]);
        $this->delete(route('panel.appraisal.categories.delete', $category))->assertRedirect();
        self::assertSame($category->name, $case->fresh()->category->name);
        self::assertSame('Painting', $form->fresh()->title);
        $this->get(route('panel.appraisal.definitions.index'))->assertOk();
        $this->get(route('panel.appraisal.definitions.forms.show', $form))->assertOk();
        $this->post(route('panel.appraisal.definitions.forms.store'), [
            'category_ids' => [$category->id], 'scope' => 'expert', 'title' => 'Blocked',
        ])->assertSessionHasErrors('category_ids');
        $this->assertDatabaseCount('appraisal_forms', 1);
        $this->assertDatabaseCount('appraisal_cases', 1);
    }

    public function test_current_schema_has_no_retired_tables_or_columns(): void
    {
        foreach (['appraisal_field_versions', 'appraisal_form_versions', 'appraisal_reports', 'appraisal_contracts', 'appraisal_otps'] as $table) {
            self::assertFalse(Schema::hasTable($table));
        }
        foreach (['appraisal_applicant_submissions', 'appraisal_report_versions'] as $table) {
            self::assertFalse(Schema::hasColumn($table, 'answers'));
            self::assertFalse(Schema::hasColumn($table, 'schema_snapshot'));
            self::assertFalse(Schema::hasColumn($table, 'form_version_id'));
            self::assertTrue(Schema::hasColumn($table, 'form_id'));
        }
        self::assertTrue(Schema::hasTable('appraisal_form_answers'));
        self::assertTrue(Schema::hasTable('appraisal_category_forms'));
        self::assertTrue(Schema::hasColumn('appraisal_categories', 'slug'));
    }
}
