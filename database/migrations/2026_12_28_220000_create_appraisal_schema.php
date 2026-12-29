<?php

use Cheft\Appraisal\Persistence\Schema\FoundationSchema;
use Cheft\Appraisal\Persistence\Schema\OperationsSchema;
use Cheft\Appraisal\Persistence\Schema\VersionedSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('appraisal_cases')) {
            throw new RuntimeException('An older appraisal schema exists. Explicitly remove the module data after a backup before installing this schema.');
        }
        FoundationSchema::install();
        VersionedSchema::install();
        OperationsSchema::install();
    }

    public function down(): void
    {
        throw new RuntimeException('Use appraisal:uninstall --purge for an explicit module-data removal.');
    }
};
