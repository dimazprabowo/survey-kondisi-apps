<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    /**
     * Single source of truth untuk semua permissions.
     *
     * Idempotent — aman dijalankan berulang kali di production:
     *   php artisan db:seed --class=PermissionSeeder
     *
     * Konvensi penamaan:
     *   {entity}_{action}
     *   entity : dashboard, companies, configuration, users, roles, notifications, chat
     *   action : view, create, update, delete, export_excel, export_pdf, send
     *
     * Format ini memudahkan grouping otomatis di UI berdasarkan entity prefix.
     */
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            // Dashboard
            'dashboard_view',

            // Master Data — Perusahaan
            'companies_view',
            'companies_create',
            'companies_update',
            'companies_delete',
            'companies_export_excel',
            'companies_export_pdf',

            // Konfigurasi System
            'configuration_view',
            'configuration_update',
            'configuration_export_excel',
            'configuration_export_pdf',

            // Manajemen User
            'users_view',
            'users_create',
            'users_update',
            'users_delete',
            'users_export_excel',
            'users_export_pdf',
            'users_impersonate',
            'users_approve',

            // Roles & Permissions
            'roles_view',
            'roles_create',
            'roles_update',
            'roles_delete',
            'roles_export_excel',
            'roles_export_pdf',

            // Notifikasi
            'notifications_view',
            'notifications_send',

            // Chat / Pesan
            'chat_view',
            'chat_create',
            'chat_delete',

            // Profile - Company Management
            'manage_own_company',

            // Master Data — Kapal
            'ships_view',
            'ships_create',
            'ships_update',
            'ships_delete',
            'ships_export_excel',
            'ships_export_pdf',

            // Survey Kondisi
            'surveys_view',
            'surveys_create',
            'surveys_update',
            'surveys_delete',
            'surveys_export_excel',
            'surveys_export_pdf',

            // Folder Survey (pengelompokan survey di index)
            'survey_folders_create',
            'survey_folders_update',
            'survey_folders_delete',

            // Laporan Survey (DOCX)
            'survey_reports_view',
            'survey_reports_update',
            'survey_reports_generate',
            'survey_reports_edit_word',

            // Template Form (manajemen template survey)
            'survey_templates_view',
            'survey_templates_create',
            'survey_templates_update',
            'survey_templates_delete',
            'survey_templates_duplicate',
            'survey_templates_import',
            'survey_templates_export_excel',
            'survey_templates_export_pdf',
            'survey_templates_download_template',
            'survey_templates_upload_template',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
}
