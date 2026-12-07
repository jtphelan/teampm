<?php

namespace App\Actions\Users;

/**
 * Phone numbers on profiles are stored in E.164 form (+12015550123), which is what the flux:phone input produces.
 * This validates them and formats them for display and for tel: links.
 */
class PhoneNumber
{
    /**
     * An E.164 number: a plus, a country code that doesn't start with 0, and at most 15 digits in all.
     */
    public const string PATTERN = '/^\+[1-9]\d{6,14}$/';

    /**
     * The validation rules for an optional profile phone number.
     *
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['nullable', 'string', 'max:16', 'regex:'.self::PATTERN];
    }

    /**
     * A readable form of the number: North American numbers as "(201) 555-0123", others unchanged.
     */
    public static function display(string $number): string
    {
        if (preg_match('/^\+1(\d{3})(\d{3})(\d{4})$/', $number, $parts) === 1) {
            return "({$parts[1]}) {$parts[2]}-{$parts[3]}";
        }

        return $number;
    }

    /**
     * A tel: link for the number, with everything but the digits and the leading plus removed.
     */
    public static function uri(string $number): string
    {
        return 'tel:'.preg_replace('/(?!^\+)\D/', '', $number);
    }
}
