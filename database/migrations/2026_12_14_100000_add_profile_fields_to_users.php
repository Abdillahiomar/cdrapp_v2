<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gestion des utilisateurs : informations facultatives (téléphone, matricule, poste),
 * activation du compte (actif par défaut) et détail des actions dans le journal d'audit.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 30)->nullable()->after('email');
            $table->string('matricule', 50)->nullable()->after('phone');
            $table->string('job_title', 100)->nullable()->after('matricule');
            $table->boolean('is_active')->default(true)->after('job_title');
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            // Utilisateur visé par l'action (modification, mot de passe, activation)
            $table->foreignId('target_user_id')->nullable()->after('email')->constrained('users')->nullOnDelete();
            $table->text('details')->nullable()->after('event');
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('target_user_id');
            $table->dropColumn('details');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone', 'matricule', 'job_title', 'is_active']);
        });
    }
};
