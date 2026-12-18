<?php

declare(strict_types=1);

namespace App\Services;

/**
 * The song languages a job can be made in, in menu order. Keep in step with
 * CANDIDATE_LANGUAGES in python/services/whisperx_engine.py.
 */
final class Languages
{
    public const ALL = [
        'auto' => 'Auto-detect',
        'ta' => 'Tamil',
        'ml' => 'Malayalam',
        'hi' => 'Hindi',
        'en' => 'English',
        'tl' => 'Filipino (Tagalog)',
        'fr' => 'French',
        'de' => 'German',
        'id' => 'Indonesian',
        'it' => 'Italian',
        'ms' => 'Malay',
        'pt' => 'Portuguese',
        'es' => 'Spanish',
    ];

    /**
     * @return array<int, string>
     */
    public static function codes(): array
    {
        return array_keys(self::ALL);
    }
}
