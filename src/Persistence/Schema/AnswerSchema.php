<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class AnswerSchema
{
    public const TABLES = ['appraisal_form_answers'];

    public static function create(): void
    {
        Schema::create('appraisal_form_answers', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'field_id', 'appraisal_fields');
            Columns::ref($t, 'applicant_submission_id', 'appraisal_applicant_submissions', true);
            Columns::ref($t, 'report_version_id', 'appraisal_report_versions', true);
            $t->string('input_key', 100);
            $t->json('value')->nullable();
            $t->string('label', 200);
            $t->string('type', 30);
            $t->string('unit', 50)->nullable();
            $t->text('description')->nullable();
            $t->json('options')->nullable();
            $t->json('validation')->nullable();
            $t->boolean('required')->default(false);
            $t->unsignedInteger('position')->default(0);
            $t->json('presentation')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_form_answers', ['applicant_submission_id', 'field_id']);
            Columns::unique($t, 'appraisal_form_answers', ['report_version_id', 'field_id']);
            Columns::index($t, 'appraisal_form_answers', ['field_id', 'unit']);
        });
        Columns::oneOf('appraisal_form_answers', ['applicant_submission_id', 'report_version_id']);
    }
}
