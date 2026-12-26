<?php

namespace App\Support;

class StreetAddress
{
    /**
     * Street plus the apartment or suite number as one line. The orders and
     * addresses tables have a single street field.
     */
    public static function join(?string $line1, ?string $line2): string
    {
        $line1 = trim((string) $line1);
        $line2 = trim((string) $line2);
        if ($line1 === '' || $line2 === '') {
            return $line1;
        }

        // Already there: "Main St 5, 4B" + "4B", or "Main St 5 Apt 4B" + "Apt 4B".
        // "Main St 14" + "4" is not a repeat, so a single word needs the comma.
        $before = preg_match('/\s/', $line2) ? '[,\s]' : ',';
        if (preg_match('/' . $before . '\s*' . preg_quote($line2, '/') . '$/iu', $line1)) {
            return $line1;
        }

        return $line1 . ', ' . $line2;
    }
}
