<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // ── issue_types ────────────────────────────────────────────────────────
        // Defines available issue types (medical_problem, allergy, medication, etc.)
        // Mirrors: CREATE TABLE `issue_types` in OpenEMR
        if (!Schema::hasTable('issue_types')) {
            Schema::create('issue_types', function (Blueprint $table) {
                $table->increments('id');
                $table->string('type', 64)->unique();
                $table->string('plural', 128)->default('');
                $table->string('singular', 128)->default('');
                $table->string('abbreviation', 8)->default('');
                // 0=Standard, 1=Simplified, 2=Football Injury, 3=IPPF Abortion, 4=IPPF Contraception
                $table->tinyInteger('style')->default(0);
                $table->tinyInteger('force_show')->default(0);
                $table->integer('ordering')->default(0);
                $table->string('category', 64)->default('default');
                $table->tinyInteger('active')->default(1);
                // ACO spec "section|aco" for permission guarding
                $table->string('aco_spec', 128)->default('');
            });

            // Seed default issue types (mirrors standard OpenEMR installation)
            DB::table('issue_types')->insert([
                ['type' => 'medical_problem', 'plural' => 'Medical Problems', 'singular' => 'Medical Problem', 'abbreviation' => 'P', 'style' => 0, 'force_show' => 0, 'ordering' => 10, 'category' => 'default', 'active' => 1, 'aco_spec' => 'patients|med'],
                ['type' => 'allergy',         'plural' => 'Allergies',        'singular' => 'Allergy',         'abbreviation' => 'A', 'style' => 0, 'force_show' => 1, 'ordering' => 20, 'category' => 'default', 'active' => 1, 'aco_spec' => 'patients|med'],
                ['type' => 'medication',      'plural' => 'Medications',      'singular' => 'Medication',      'abbreviation' => 'M', 'style' => 0, 'force_show' => 0, 'ordering' => 30, 'category' => 'default', 'active' => 1, 'aco_spec' => 'patients|med'],
                ['type' => 'surgery',         'plural' => 'Surgeries',        'singular' => 'Surgery',         'abbreviation' => 'S', 'style' => 1, 'force_show' => 0, 'ordering' => 40, 'category' => 'default', 'active' => 1, 'aco_spec' => 'patients|med'],
                ['type' => 'dental',          'plural' => 'Dental Issues',    'singular' => 'Dental Issue',    'abbreviation' => 'D', 'style' => 1, 'force_show' => 0, 'ordering' => 50, 'category' => 'default', 'active' => 1, 'aco_spec' => 'patients|med'],
            ]);
        }

        // ── lists ──────────────────────────────────────────────────────────────
        // Core patient issue/problem list table
        // Mirrors: OpenEMR `lists` table schema
        if (!Schema::hasTable('lists')) {
            Schema::create('lists', function (Blueprint $table) {
                $table->increments('id');
                $table->datetime('date')->nullable();
                $table->integer('pid')->default(0)->index();
                $table->string('type', 64)->default('')->index();
                $table->string('title', 255)->default('');
                $table->tinyInteger('activity')->default(1);
                $table->text('comments')->nullable();
                $table->date('begdate')->nullable();
                $table->date('enddate')->nullable();
                $table->date('returndate')->nullable();
                // Diagnosis: CID JSON encoded objects or plain ICD codes separated by ';'
                $table->text('diagnosis')->nullable();
                $table->string('occurrence', 64)->default('');
                $table->integer('classification')->default(0);
                $table->string('referredby', 255)->default('');
                $table->string('user', 64)->default('');
                $table->string('groupname', 255)->default('');
                $table->string('outcome', 64)->default('');
                $table->string('destination', 255)->default('');
                $table->string('reinjury_id', 64)->default('');
                $table->string('injury_grade', 64)->default('');
                $table->string('injury_part', 64)->default('');
                $table->string('injury_type', 64)->default('');
                // reaction: pipe-separated values from reaction list_options
                $table->string('reaction', 255)->default('');
                // severity_al: severity_ccda list option key (allergy specific)
                $table->string('severity_al', 64)->default('');
                // erx fields (eRx integration)
                $table->tinyInteger('erx_uploaded')->default(0);
                $table->tinyInteger('erx_source')->default(0);
                $table->datetime('modifydate')->nullable();
                // Soft-delete (not in original OpenEMR, added for API safety)
                $table->timestamp('deleted_at')->nullable();
            });
        }

        // ── lists_touch ────────────────────────────────────────────────────────
        // Records when a user has explicitly reviewed/set a type to "None"
        // Mirrors: OpenEMR `lists_touch` table
        if (!Schema::hasTable('lists_touch')) {
            Schema::create('lists_touch', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('pid')->default(0)->index();
                $table->string('type', 64)->default('');
                $table->datetime('date')->nullable();
                $table->unique(['pid', 'type']);
            });
        }

        // ── issue_encounter ────────────────────────────────────────────────────
        // Links an issue (lists.id) to an encounter
        // Mirrors: OpenEMR `issue_encounter` table
        if (!Schema::hasTable('issue_encounter')) {
            Schema::create('issue_encounter', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('pid')->default(0)->index();
                $table->integer('list_id')->default(0)->index();
                $table->integer('encounter')->default(0)->index();
                $table->unique(['pid', 'list_id', 'encounter']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_encounter');
        Schema::dropIfExists('lists_touch');
        Schema::dropIfExists('lists');
        Schema::dropIfExists('issue_types');
    }
};
