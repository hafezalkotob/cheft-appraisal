<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Persistence\Schema\OperationsSchema;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class OperationsSchemaTest extends IsolatedDatabaseTestCase
{
    private function execution(string $kind = 'main'): int
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'operations-test', 'name' => 'Test']);
        $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published', 'runtime_contract' => 'ravi.operations.v1', 'published_at' => self::TIME]);
        $case = $this->insert('appraisal_cases', ['user_id' => 2, 'tracking' => 'OPERATIONS-SCHEMA']);

        return $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'kind' => $kind, 'lifecycle' => 'active', 'creation_key' => 'test:'.$kind]);
    }

    public function test_upgrade_and_rollback_preserve_sqlite_charge_constraints_and_foreign_keys(): void
    {
        $before = DB::select("SELECT name, sql FROM sqlite_master WHERE type='trigger' AND tbl_name='appraisal_charges' ORDER BY name");
        self::assertCount(4, $before);
        $foreign = Schema::getForeignKeys('appraisal_charges');
        OperationsSchema::rollback();
        OperationsSchema::install();
        OperationsSchema::install();
        self::assertEquals($before, DB::select("SELECT name, sql FROM sqlite_master WHERE type='trigger' AND tbl_name='appraisal_charges' ORDER BY name"));
        self::assertEquals($foreign, Schema::getForeignKeys('appraisal_charges'));
        self::assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_independent_followup_can_complete_but_main_cannot_use_its_reason(): void
    {
        $run = $this->execution('followup');
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['lifecycle' => 'closed', 'closure_reason' => 'completed', 'closed_at' => self::TIME]);
        self::assertSame('completed', DB::table('appraisal_workflow_runs')->where('id', $run)->value('closure_reason'));
        $this->expectException(QueryException::class);
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['kind' => 'main']);
    }

    public function test_rollback_refuses_completed_independent_history(): void
    {
        $run = $this->execution('followup');
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['lifecycle' => 'closed', 'closure_reason' => 'completed', 'closed_at' => self::TIME]);
        $this->expectException(RuntimeException::class);
        OperationsSchema::rollback();
    }
}
