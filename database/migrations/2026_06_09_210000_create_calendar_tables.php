<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // ── openemr_postcalendar_categories ──────────────────────────────────
        if (!Schema::hasTable('openemr_postcalendar_categories')) {
            Schema::create('openemr_postcalendar_categories', function (Blueprint $table) {
                $table->smallIncrements('pc_catid');
                $table->string('pc_catname', 100)->default('');
                $table->string('pc_catcolor', 30)->default('');
                $table->text('pc_catdesc')->nullable();
                $table->tinyInteger('pc_recurrtype')->default(0);
                $table->integer('pc_duration')->default(0);
                $table->tinyInteger('pc_end_all_day')->default(0);
                $table->tinyInteger('pc_cattype')->default(0);   // 0=patient,1=provider,3=group
                $table->tinyInteger('pc_active')->default(1);
                $table->smallInteger('pc_seq')->default(0);
                // ACO spec for permission guard
                $table->string('aco_spec', 128)->default('');
            });

            DB::table('openemr_postcalendar_categories')->insert([
                ['pc_catid' => 5,  'pc_catname' => 'Office Visit',       'pc_catcolor' => '#FF7070', 'pc_recurrtype' => 0, 'pc_duration' => 900,  'pc_end_all_day' => 0, 'pc_cattype' => 0, 'pc_active' => 1, 'pc_seq' => 10],
                ['pc_catid' => 16, 'pc_catname' => 'New Patient',         'pc_catcolor' => '#7070FF', 'pc_recurrtype' => 0, 'pc_duration' => 1800, 'pc_end_all_day' => 0, 'pc_cattype' => 0, 'pc_active' => 1, 'pc_seq' => 20],
                ['pc_catid' => 28, 'pc_catname' => 'Follow Up Visit',     'pc_catcolor' => '#70FF70', 'pc_recurrtype' => 0, 'pc_duration' => 900,  'pc_end_all_day' => 0, 'pc_cattype' => 0, 'pc_active' => 1, 'pc_seq' => 30],
            ]);
        }

        // ── openemr_postcalendar_events ──────────────────────────────────────
        if (!Schema::hasTable('openemr_postcalendar_events')) {
            Schema::create('openemr_postcalendar_events', function (Blueprint $table) {
                $table->bigIncrements('pc_eid');
                $table->unsignedSmallInteger('pc_catid')->default(0)->index();
                // pc_multiple: groups multi-provider appointments
                $table->integer('pc_multiple')->default(0)->index();
                // pc_aid: unit/provider user id
                $table->integer('pc_aid')->default(0)->index();
                // pc_pid: patient id
                $table->integer('pc_pid')->default(0)->index();
                // pc_gid: group therapy id
                $table->integer('pc_gid')->default(0);
                $table->string('pc_title', 150)->default('');
                $table->datetime('pc_time')->nullable();
                // pc_hometext: comments
                $table->text('pc_hometext')->nullable();
                $table->integer('pc_informant')->default(0);
                $table->date('pc_eventDate')->nullable()->index();
                $table->date('pc_endDate')->nullable();
                $table->integer('pc_duration')->default(0);   // seconds
                $table->tinyInteger('pc_recurrtype')->default(0);
                // pc_recurrspec: serialized PHP array
                $table->text('pc_recurrspec')->nullable();
                $table->time('pc_startTime')->nullable();
                $table->time('pc_endTime')->nullable();
                $table->tinyInteger('pc_alldayevent')->default(0);
                // pc_apptstatus: apptstat list_options key
                $table->string('pc_apptstatus', 10)->default('-');
                $table->integer('pc_prefcatid')->default(0);
                // pc_location: serialized location array
                $table->text('pc_location')->nullable();
                $table->tinyInteger('pc_eventstatus')->default(1);
                $table->tinyInteger('pc_sharing')->default(1);
                $table->unsignedInteger('pc_facility')->default(0);
                $table->unsignedInteger('pc_billing_location')->default(0);
                $table->string('pc_room', 50)->default('');
                // pc_purpose: purpose_List_value seq
                $table->string('pc_purpose', 50)->default('');
                // pc_triage: triage list seq
                $table->string('pc_triage', 50)->default('');
                // pc_presenting_complaint: comma-separated complaint option_ids
                $table->text('pc_presenting_complaint')->nullable();
                $table->text('pc_presenting_complaint_other')->nullable();
                // pc_additional_info: serialized PHP array {unit, assoc_eid, assoc_aid, visibility_status}
                $table->text('pc_additional_info')->nullable();
                // specialty/unit columns
                $table->string('spl_dep_name', 150)->default('');
                $table->string('spl_unit', 150)->default('');
                // audit
                $table->string('last_updated_by', 100)->default('');
                // discharge
                $table->tinyInteger('pat_discharged')->default(0);
                $table->date('discharged_date')->nullable();
                $table->time('discharged_time')->nullable();
                // arrival / referral
                $table->string('pc_mode_of_arrival', 50)->default('');
                $table->string('pc_mode_arrival_other', 255)->default('');
                $table->tinyInteger('form_direct_referral')->default(0);
                $table->string('transferred_from', 255)->default('');
                $table->string('transferred_to', 255)->default('');
                // risk flags (from postcalendar_events extended)
                $table->string('pc_suicidal_risk', 10)->default('');
                $table->string('pc_prisoner_risk', 10)->default('');
                $table->string('pc_gunshot_risk', 10)->default('');
                $table->string('pc_infectious_case', 10)->default('');
                $table->integer('pc_scale')->default(0);

                $table->index(['pc_eventDate', 'pc_aid']);
                $table->index(['pc_eventDate', 'pc_pid']);
            });
        }

        // ── patient_tracker ──────────────────────────────────────────────────
        if (!Schema::hasTable('patient_tracker')) {
            Schema::create('patient_tracker', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->datetime('date')->nullable();
                $table->date('apptdate')->nullable()->index();
                $table->time('appttime')->nullable();
                $table->bigInteger('eid')->default(0)->index();
                $table->integer('pid')->default(0)->index();
                $table->string('original_user', 100)->default('');
                $table->integer('encounter')->default(0);
                $table->integer('lastseq')->default(0);
                $table->tinyInteger('is_provider_appointment')->default(0);
                $table->tinyInteger('random_drug_test')->nullable();
                $table->tinyInteger('drug_screen_completed')->default(0);
            });
        }

        // ── patient_tracker_element ──────────────────────────────────────────
        if (!Schema::hasTable('patient_tracker_element')) {
            Schema::create('patient_tracker_element', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->bigInteger('pt_tracker_id')->default(0)->index();
                $table->datetime('start_datetime')->nullable();
                $table->string('user', 100)->default('');
                $table->string('status', 10)->default('');
                $table->string('room', 50)->default('');
                $table->integer('seq')->default(1);
                $table->tinyInteger('is_provider_appointment')->default(0);
            });
        }

        // ── active_status_appt ───────────────────────────────────────────────
        // Tracks active status per appointment for unit/provider swap logic
        if (!Schema::hasTable('active_status_appt')) {
            Schema::create('active_status_appt', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->bigInteger('appt_id')->default(0)->index();
                $table->string('status', 20)->default('');
                $table->timestamps();
            });
        }

        // ── appointment_limit ────────────────────────────────────────────────
        // Daily limits per provider and per clinic/unit
        if (!Schema::hasTable('appointment_limit')) {
            Schema::create('appointment_limit', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('provider_id')->nullable()->index();
                $table->integer('facility_id')->nullable()->index();
                $table->string('speciality', 150)->default('');
                $table->string('unit', 150)->default('');
                $table->integer('daily_limit')->default(0);
                $table->enum('limit_type', ['provider', 'clinic'])->default('provider');
                $table->tinyInteger('active')->default(1);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_limit');
        Schema::dropIfExists('active_status_appt');
        Schema::dropIfExists('patient_tracker_element');
        Schema::dropIfExists('patient_tracker');
        Schema::dropIfExists('openemr_postcalendar_events');
        Schema::dropIfExists('openemr_postcalendar_categories');
    }
};
