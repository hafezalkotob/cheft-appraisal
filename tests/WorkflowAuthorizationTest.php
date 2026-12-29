<?php

namespace Tests\Feature;

use App\Models\Role;
use Cheft\Appraisal\Workflow\GateWorkflowAuthorizer;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class WorkflowAuthorizationTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
    }

    public function test_provider_registers_core_permissions_and_an_empty_shared_registry(): void
    {
        $authorizer = app(WorkflowAuthorizer::class);
        self::assertInstanceOf(GateWorkflowAuthorizer::class, $authorizer);
        foreach (['appraisal.definitions.publish', 'appraisal.definitions.activate', 'appraisal.workflow.start', 'appraisal.workflow.advance', 'appraisal.workflow.hold', 'appraisal.workflow.pause', 'appraisal.workflow.override_assignment'] as $ability) {
            self::assertTrue($authorizer->knownAbility($ability));
            self::assertTrue(Gate::has($ability));
        }
        self::assertFalse($authorizer->knownAbility('appraisal.unknown'));
        self::assertSame(app(RuntimeRegistry::class), app(RuntimeRegistry::class));
        $this->expectException(DomainException::class);
        app(RuntimeRegistry::class)->requireRuntime('ravi.production.v1');
    }

    public function test_core_roles_control_authority_without_auto_granting_a_user(): void
    {
        $admin = $this->makeUser(Role::SUPER_ADMIN);
        $user = $this->makeUser();
        $authorizer = app(WorkflowAuthorizer::class);
        $authorizer->authorize($admin->id, 'appraisal.definitions.publish');
        self::assertTrue(true);
        $this->expectException(AuthorizationException::class);
        $authorizer->authorize($user->id, 'appraisal.definitions.publish');
    }
}
