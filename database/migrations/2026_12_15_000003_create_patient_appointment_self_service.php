<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_appointment_policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('self_service_enabled')->default(false);
            $table->unsignedSmallInteger('minimum_notice_hours')->default(24);
            $table->unsignedSmallInteger('maximum_days_ahead')->default(90);
            $table->unsignedSmallInteger('cancellation_notice_hours')->default(24);
            $table->unsignedSmallInteger('reschedule_notice_hours')->default(24);
            $table->timestamps();
        });

        Schema::create('patient_appointment_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patient')->restrictOnDelete();
            $table->foreignId('patient_principal_link_id');
            $table->foreignId('requested_by_principal_id');
            $table->foreignId('appointment_id')->nullable()->constrained('appointment')->restrictOnDelete();
            $table->foreignId('preferred_dentist_id')->nullable()->constrained('dentist')->nullOnDelete();
            $table->string('kind', 24);
            $table->dateTime('requested_at')->nullable();
            $table->string('status', 24)->default('pending');
            $table->text('patient_note')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampsTz();
            $table->index(['tenant_id', 'patient_id', 'status', 'created_at'], 'patient_appt_requests_patient_status_idx');
            $table->index(['tenant_id', 'status', 'created_at'], 'patient_appt_requests_queue_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_appointment_requests');
        Schema::dropIfExists('patient_appointment_policies');
    }
};
