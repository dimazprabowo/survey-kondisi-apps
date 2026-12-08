<?php

use App\Enums\CapRating;
use App\Helpers\ConfigHelper;
use App\Models\SurveyFolder;
use App\Services\FileStorageService;
use Carbon\Carbon;

if (! function_exists('get_max_upload_size')) {
    /**
     * Get maximum upload size in KB for a specific field
     *
     * @param  string|null  $fieldName  Field name from config/file_upload.php
     * @return int Size in KB
     */
    function get_max_upload_size(?string $fieldName = null): int
    {
        $config = config('file_upload.fields.'.$fieldName, config('file_upload.default'));

        return (int) $config['max_size'];
    }
}

if (! function_exists('get_allowed_mimes')) {
    /**
     * Get allowed MIME types for a specific field
     * Returns comma-separated string
     *
     * @param  string|null  $fieldName  Field name from config/file_upload.php
     */
    function get_allowed_mimes(?string $fieldName = null): string
    {
        $config = config('file_upload.fields.'.$fieldName, config('file_upload.default'));

        return implode(',', $config['mimes']);
    }
}

if (! function_exists('get_allowed_mimes_array')) {
    /**
     * Get allowed MIME types as array for a specific field
     *
     * @param  string|null  $fieldName  Field name from config/file_upload.php
     */
    function get_allowed_mimes_array(?string $fieldName = null): array
    {
        $config = config('file_upload.fields.'.$fieldName, config('file_upload.default'));

        return $config['mimes'];
    }
}

if (! function_exists('file_upload_validation_rule')) {
    /**
     * Get complete file upload validation rule string for a specific field
     * Example: "nullable|file|max:2048|mimes:jpg,jpeg,png,pdf"
     *
     * @param  string|null  $fieldName  Field name from config/file_upload.php (e.g., 'photo-config', 'file-config')
     * @param  bool  $required  Whether file is required
     */
    function file_upload_validation_rule(?string $fieldName = null, bool $required = false): string
    {
        $rules = [];

        $rules[] = $required ? 'required' : 'nullable';
        $rules[] = 'file';
        $rules[] = 'max:'.get_max_upload_size($fieldName);
        $rules[] = 'mimes:'.get_allowed_mimes($fieldName);

        return implode('|', $rules);
    }
}

if (! function_exists('get_upload_config_display')) {
    /**
     * Get human-readable upload configuration for display
     * Example: "Max: 2 MB | Types: JPG, JPEG, PNG, PDF"
     *
     * @param  string|null  $fieldName  Field name from config/file_upload.php
     */
    function get_upload_config_display(?string $fieldName = null): string
    {
        $maxSizeKB = get_max_upload_size($fieldName);
        $maxSizeMB = $maxSizeKB / 1024;
        $mimes = strtoupper(str_replace(',', ', ', get_allowed_mimes($fieldName)));

        return "Max: {$maxSizeMB} MB | Types: {$mimes}";
    }
}

// ============================================================================
// System Configuration Helpers
// ============================================================================

if (! function_exists('app_name')) {
    /**
     * Get application name from system configuration
     */
    function app_name(): string
    {
        return ConfigHelper::getAppName();
    }
}

if (! function_exists('system_config')) {
    /**
     * Get system configuration value
     *
     * @param  string  $key  Configuration key
     * @param  mixed  $default  Default value if not found
     * @return mixed
     */
    function system_config(string $key, $default = null)
    {
        return ConfigHelper::get($key, $default);
    }
}

if (! function_exists('is_registration_open')) {
    /**
     * Check if registration is currently open
     */
    function is_registration_open(): bool
    {
        return ConfigHelper::isRegistrationOpen();
    }
}

if (! function_exists('registration_deadline')) {
    /**
     * Get registration deadline as Carbon instance
     */
    function registration_deadline(): ?Carbon
    {
        return ConfigHelper::getRegistrationDeadline();
    }
}

if (! function_exists('registration_closed_message')) {
    /**
     * Get registration closed message
     */
    function registration_closed_message(): string
    {
        return ConfigHelper::getRegistrationClosedMessage();
    }
}

if (! function_exists('file_disk')) {
    /**
     * Get the configured filesystem disk for permanent file storage.
     * Uses Laravel's default filesystem disk (FILESYSTEM_DISK in .env).
     */
    function file_disk(): string
    {
        return config('filesystems.default', 'local');
    }
}

if (! function_exists('auth_layout_position')) {
    /**
     * Get the validated authentication layout position.
     *
     * Reads from config('auth_layout.position') which is sourced from
     * LOGIN_POSITION in .env. Invalid values fall back to "center".
     *
     * @return string One of: 'left', 'center', 'right'
     */
    function auth_layout_position(): string
    {
        $position = strtolower((string) config('auth_layout.position', 'center'));

        return in_array($position, ['left', 'center', 'right'], true)
            ? $position
            : 'center';
    }
}

if (! function_exists('upload_path')) {
    /**
     * Build a permanent storage path following the app-wide convention:
     *   {app_env}/{feature}/{...segments}/{slug-name}_{YmdHis}.{ext}
     *
     * Centralized via FileStorageService to avoid duplicating path logic.
     *
     * @param  string  $feature  Menu/feature name, e.g. 'personel-certificates'
     * @param  array<string>  $segments  Extra path segments (auto-slugged), e.g. [$itemSlug]
     * @param  string  $originalName  Original file name (used for extension & base name)
     * @param  string|null  $baseName  Override base file name (default: from originalName)
     */
    function upload_path(string $feature, array $segments, string $originalName, ?string $baseName = null): string
    {
        return app(FileStorageService::class)
            ->buildPath($feature, $segments, $originalName, $baseName);
    }
}

if (! function_exists('survey_score_color')) {
    /**
     * Get the color key for a survey CAP score.
     * Returns: 'green' (>=3.5), 'blue' (>=2.5), 'amber' (>=1.5), 'red' (<1.5), or null.
     */
    function survey_score_color(?float $score): ?string
    {
        return CapRating::fromScore($score)?->color();
    }
}

if (! function_exists('to_roman')) {
    /**
     * Convert an integer to a Roman numeral (1 -> I, 2 -> II, 4 -> IV, ...).
     * Used for positional numbering of survey categories in the UI.
     */
    function to_roman(int $number): string
    {
        if ($number <= 0) {
            return '';
        }

        $map = [
            1000 => 'M', 900 => 'CM', 500 => 'D', 400 => 'CD',
            100 => 'C', 90 => 'XC', 50 => 'L', 40 => 'XL',
            10 => 'X', 9 => 'IX', 5 => 'V', 4 => 'IV', 1 => 'I',
        ];

        $result = '';
        foreach ($map as $value => $numeral) {
            while ($number >= $value) {
                $result .= $numeral;
                $number -= $value;
            }
        }

        return $result;
    }
}

if (! function_exists('to_letter')) {
    /**
     * Convert an integer to lowercase Excel-style letters (1 -> a, 26 -> z, 27 -> aa, ...).
     * Used for positional numbering of survey items in the UI.
     */
    function to_letter(int $number): string
    {
        if ($number <= 0) {
            return '';
        }

        $result = '';
        while ($number > 0) {
            $number--;
            $result = chr(97 + ($number % 26)).$result;
            $number = intdiv($number, 26);
        }

        return $result;
    }
}

if (! function_exists('survey_index_url')) {
    /**
     * URL halaman index Survey Kondisi dengan konteks folder aktif
     * (query ?folder=<route key terenkripsi>) agar tombol "Kembali"
     * dan breadcrumb dari detail/form/report kembali ke dalam
     * folder tempat survey berada, bukan ke daftar utama (root).
     */
    function survey_index_url(?SurveyFolder $folder): string
    {
        return $folder
            ? route('surveys.index', ['folder' => $folder->getRouteKey()])
            : route('surveys.index');
    }
}

if (! function_exists('survey_score_badge_class')) {
    /**
     * Get the Tailwind badge class for a survey CAP score.
     * Single source of truth for score badge styling (used by survey-form & survey-cap-rating).
     */
    function survey_score_badge_class(?float $score): string
    {
        return (CapRating::fromScore($score) ?? CapRating::Cap4)->badgeClass();
    }
}

if (! function_exists('score_label_key')) {
    /**
     * Kode kolom dari entry label skor. Entry boleh "KODE" atau "KODE=Deskripsi"
     * — key dipakai untuk header kolom, kunci array scores, dan lebar kolom.
     */
    function score_label_key(string $label): string
    {
        return trim(explode('=', $label, 2)[0]);
    }
}

if (! function_exists('score_label_desc')) {
    /**
     * Deskripsi eksplisit dari entry "KODE=Deskripsi"; null bila hanya "KODE".
     */
    function score_label_desc(string $label): ?string
    {
        $parts = explode('=', $label, 2);

        return isset($parts[1]) && trim($parts[1]) !== '' ? trim($parts[1]) : null;
    }
}

if (! function_exists('score_label_descriptions')) {
    /**
     * Map key -> deskripsi legenda dari daftar entry label skor.
     * Deskripsi eksplisit ("KODE=Desc") menang; tanpa desc fallback ke map
     * bawaan C/V/F/M; kode tak dikenal tanpa desc dipetakan ke key-nya sendiri
     * (legenda "Z= Z").
     */
    function score_label_descriptions(iterable $labels): array
    {
        $defaults = ['C' => 'Coating', 'V' => 'Visual', 'F' => 'Function', 'M' => 'Maintenance'];
        $map = [];

        foreach ($labels as $label) {
            $key = score_label_key((string) $label);
            if ($key === '') {
                continue;
            }
            $map[$key] = score_label_desc((string) $label) ?? $defaults[$key] ?? $key;
        }

        return $map;
    }
}

if (! function_exists('score_legend')) {
    /**
     * Teks legenda BAB III, mis. "C= Coating    V= Visual". Single source of
     * truth untuk builder DOCX dan preview report-editor.
     */
    function score_legend(iterable $labels): string
    {
        return collect(score_label_descriptions($labels))
            ->map(fn ($desc, $key) => $key.'= '.$desc)
            ->implode('    ');
    }
}

if (! function_exists('score_labels_parse')) {
    /**
     * Parse input label skor "C, V=Visual" -> ['C', 'V=Visual'].
     * Normalisasi spasi di sekitar '=' dan dedupe by key; fallback ['C', 'V'].
     */
    function score_labels_parse(string $raw): array
    {
        $labels = [];
        foreach (explode(',', $raw) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            $key = score_label_key($token);
            $desc = score_label_desc($token);
            if ($key === '') {
                continue;
            }
            $labels[$key] = $desc !== null ? $key.'='.$desc : $key;
        }

        return array_values($labels) ?: ['C', 'V'];
    }
}
