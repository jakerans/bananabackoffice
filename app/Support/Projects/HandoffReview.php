<?php

namespace App\Support\Projects;

use App\Models\ProjectHandoff;
use Illuminate\Support\Str;

class HandoffReview
{
    /**
     * Compare the completed handoff only with words kept in the signed agreement.
     *
     * @param  array<string, mixed>  $signed
     * @return array{included_scope: ?string, exclusions: ?string, condition_prep: ?string}
     */
    public static function salesNotes(ProjectHandoff $handoff, array $signed): array
    {
        return [
            'included_scope' => self::additionalText($handoff->included_scope, HandoffDraft::signedScope($signed)),
            'exclusions' => self::additionalText($handoff->exclusions, $signed['scope']['exclusions'] ?? ''),
            'condition_prep' => self::additionalText($handoff->condition_prep, $signed['scope']['preparation'] ?? ''),
        ];
    }

    private static function additionalText(string $answer, string $signed): ?string
    {
        $answer = trim(str_replace("\r\n", "\n", $answer));
        $signed = trim(str_replace("\r\n", "\n", $signed));

        if (Str::squish($answer) === Str::squish($signed)) {
            return null;
        }

        if ($signed !== '' && str_starts_with($answer, $signed)) {
            $rest = substr($answer, strlen($signed));

            if (str_starts_with(ltrim($rest, " \t"), "\n") || (Str::endsWith($signed, ['.', '!', '?']) && preg_match('/^\s/u', $rest))) {
                return ltrim($rest);
            }
        }

        // A handoff can add notes between the lines of the signed option or
        // expand individual rooms with production details from the estimate.
        $signedLines = array_map(Str::squish(...), explode("\n", $signed));
        $additional = array_filter(explode("\n", $answer), fn (string $line): bool => ! in_array(Str::squish($line), $signedLines, true));
        $text = trim(implode("\n", $additional));

        return $text !== '' ? $text : null;
    }
}
