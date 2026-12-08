<?php

namespace App\Policies;

use App\Models\SurveyTemplate;
use App\Models\User;

class SurveyTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('survey_templates_view');
    }

    public function view(User $user, SurveyTemplate $template): bool
    {
        return $user->can('survey_templates_view');
    }

    public function create(User $user): bool
    {
        return $user->can('survey_templates_create');
    }

    public function update(User $user, SurveyTemplate $template): bool
    {
        return $user->can('survey_templates_update');
    }

    public function delete(User $user, SurveyTemplate $template): bool
    {
        return $user->can('survey_templates_delete');
    }

    public function duplicate(User $user, SurveyTemplate $template): bool
    {
        return $user->can('survey_templates_duplicate');
    }

    public function toggleStatus(User $user, SurveyTemplate $template): bool
    {
        return $user->can('survey_templates_update');
    }

    /**
     * Dipakai dua level: class (SurveyTemplate::class untuk tombol unduh
     * template default di header) dan instance (unduh template custom).
     */
    public function downloadTemplate(User $user, ?SurveyTemplate $template = null): bool
    {
        return $user->can('survey_templates_download_template');
    }

    /**
     * Upload & hapus template laporan custom berbagi izin yang sama —
     * hapus hanya mengembalikan ke template default (pengawasan: satu gate).
     */
    public function uploadTemplate(User $user, SurveyTemplate $template): bool
    {
        return $user->can('survey_templates_upload_template');
    }

    public function import(User $user): bool
    {
        return $user->can('survey_templates_import');
    }

    public function exportExcel(User $user): bool
    {
        return $user->can('survey_templates_export_excel');
    }

    public function exportPdf(User $user): bool
    {
        return $user->can('survey_templates_export_pdf');
    }
}
