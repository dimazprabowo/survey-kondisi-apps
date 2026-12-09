<?php

namespace App\Enums;

/**
 * Grade kategori CAP (Condition Assessment Programme) maritim berdasarkan
 * overall_cap_score (skala 0-4, semakin tinggi semakin baik).
 * Konvensi BKI yang dipakai: CAP 4 = terbaik (>=3.5), CAP 3 (>=2.5),
 * CAP 2 (>=1.5), CAP 1 = terburuk (<1.5).
 *
 * Single source of truth untuk threshold, warna, dan label kategori —
 * helper survey_score_color()/survey_score_badge_class() mendelegasikan
 * ke enum ini agar tidak ada threshold duplikat.
 */
enum CapRating: int
{
    case Cap1 = 1;
    case Cap2 = 2;
    case Cap3 = 3;
    case Cap4 = 4;

    public static function fromScore(?float $score): ?self
    {
        if ($score === null) {
            return null;
        }

        return match (true) {
            $score >= 3.5 => self::Cap4,
            $score >= 2.5 => self::Cap3,
            $score >= 1.5 => self::Cap2,
            default => self::Cap1,
        };
    }

    public function label(): string
    {
        return 'CAP '.$this->value;
    }

    public function description(): string
    {
        return match ($this) {
            self::Cap4 => 'Sangat Baik',
            self::Cap3 => 'Baik',
            self::Cap2 => 'Cukup Memuaskan',
            self::Cap1 => 'Kurang Memuaskan',
        };
    }

    /**
     * Kunci warna per band skor (>=3.5 hijau, >=2.5 biru, >=1.5 amber,
     * <1.5 merah) — warna mengikuti kualitas, bukan nomor grade.
     */
    public function color(): string
    {
        return match ($this) {
            self::Cap4 => 'green',
            self::Cap3 => 'blue',
            self::Cap2 => 'amber',
            self::Cap1 => 'red',
        };
    }

    /**
     * Hex Tailwind-500 yang setara dengan color() — untuk grafik SVG
     * (stroke/fill) yang tidak bisa memakai kelas badge.
     */
    public function hex(): string
    {
        return match ($this) {
            self::Cap4 => '#22c55e',
            self::Cap3 => '#3b82f6',
            self::Cap2 => '#f59e0b',
            self::Cap1 => '#ef4444',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::Cap4 => 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400',
            self::Cap3 => 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400',
            self::Cap2 => 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400',
            self::Cap1 => 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-400',
        };
    }
}
