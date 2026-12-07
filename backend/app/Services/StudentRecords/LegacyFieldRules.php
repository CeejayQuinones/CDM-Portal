<?php

namespace App\Services\StudentRecords;

use DateTimeImmutable;

/**
 * The portal fields an MS Access table can be mapped to, and the deterministic clean-up that turns
 * common Access/Excel spellings into the exact values the existing importers validate.
 */
final class LegacyFieldRules
{
    public const FIELDS = [
        'students' => [
            'student_number' => ['label' => 'Student number', 'required' => true],
            'last_name' => ['label' => 'Last name', 'required' => true],
            'first_name' => ['label' => 'First name', 'required' => true],
            'middle_name' => ['label' => 'Middle name', 'required' => false],
            'suffix' => ['label' => 'Suffix (Jr., III)', 'required' => false],
            'gender' => ['label' => 'Sex / gender', 'required' => true],
            'birth_date' => ['label' => 'Birth date', 'required' => false],
            'course_code' => ['label' => 'Program / course', 'required' => true],
            'curriculum_code' => ['label' => 'Curriculum', 'required' => true],
            'year_level' => ['label' => 'Year level', 'required' => true],
            'student_status' => ['label' => 'Status (graduated = alumni)', 'required' => true],
            'admission_date' => ['label' => 'Admission date', 'required' => true],
            'enrollment_email' => ['label' => 'Email on the enrollment form', 'required' => false],
            'contact_number' => ['label' => 'Contact number', 'required' => false],
            'address' => ['label' => 'Address', 'required' => false],
            'record_reference' => ['label' => 'Paper record reference', 'required' => true],
        ],
        'grades' => [
            'student_number' => ['label' => 'Student number', 'required' => true],
            'academic_year' => ['label' => 'School year', 'required' => true],
            'semester' => ['label' => 'Semester', 'required' => true],
            'subject_code' => ['label' => 'Subject code', 'required' => true],
            'final_grade' => ['label' => 'Final grade', 'required' => true],
            'official_result' => ['label' => 'Result (Passed / Failed / Incomplete)', 'required' => true],
            'remarks' => ['label' => 'Remarks', 'required' => false],
            'credited_units' => ['label' => 'Credited units', 'required' => true],
            'source_reference' => ['label' => 'Grade sheet / record reference', 'required' => true],
        ],
    ];

    /** Fields whose distinct file values the Registrar can translate to portal values. */
    public const VALUE_MAPPED = ['course_code', 'curriculum_code', 'student_status', 'gender', 'academic_year', 'semester', 'official_result'];

    /** Column names commonly found in registrar Access tables, normalized like LegacyExportInspector. */
    private const EXTRA_ALIASES = [
        'student_number' => ['studno', 'stud_id', 'studentno', 'student_num', 'id_number', 'idno', 'id_no'],
        'first_name' => ['fname', 'first', 'givenname'],
        'last_name' => ['lname', 'last', 'family'],
        'middle_name' => ['mname', 'middle', 'mi', 'middle_initial'],
        'suffix' => ['ext', 'name_ext', 'name_extension', 'extension_name'],
        'gender' => ['gender', 'sex'],
        'birth_date' => ['birth_date', 'birthdate', 'date_of_birth', 'dob', 'bday', 'birthday'],
        'course_code' => ['course_code', 'program_code', 'course', 'program', 'prog_code'],
        'year_level' => ['year_level', 'yr_level', 'yrlevel', 'yr', 'level', 'year'],
        'student_status' => ['student_status', 'status'],
        'admission_date' => ['date_enrolled', 'date_admitted', 'admitted', 'date_of_admission', 'date_admission'],
        'enrollment_email' => ['email_address', 'e_mail'],
        'contact_number' => ['contact_number', 'contact_no', 'contact', 'mobile', 'mobile_no', 'phone', 'cellphone', 'cp_no'],
        'address' => ['address', 'home_address', 'permanent_address'],
        'academic_year' => ['sy', 's_y', 'schoolyear'],
        'semester' => ['sem', 'term'],
        'subject_code' => ['subj_code', 'subjcode', 'course_no', 'subject_no'],
        'final_grade' => ['rating', 'final_rating', 'finalgrade'],
        'official_result' => ['official_result', 'result'],
        'remarks' => ['remarks', 'remark'],
        'credited_units' => ['unit', 'credit_units', 'no_of_units'],
    ];

    /**
     * Suggest the source column for each portal field; each column is used at most once.
     *
     * @param  list<string>  $headers
     * @return array<string, int|null>
     */
    public static function suggest(string $entity, array $headers): array
    {
        // Compared without separators, so Access names like "DateAdmitted" match "date_admitted".
        $compact = fn (string $name): string => str_replace('_', '', $name);
        $normalized = array_map(fn (string $header): string => $compact(self::normalizeHeader($header)), $headers);
        $used = [];
        $mapping = [];
        foreach (array_keys(self::FIELDS[$entity]) as $field) {
            $aliases = array_map($compact, array_unique([$field, ...(LegacyExportInspector::ALIASES[$field] ?? []), ...(self::EXTRA_ALIASES[$field] ?? [])]));
            $mapping[$field] = null;
            foreach ($normalized as $index => $name) {
                if (! isset($used[$index]) && in_array($name, $aliases, true)) {
                    $mapping[$field] = $index;
                    $used[$index] = true;
                    break;
                }
            }
        }

        return $mapping;
    }

    public static function normalizeHeader(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($value))), '_');
    }

    /**
     * Build one portal row from one source row.
     *
     * @param  list<string>  $cells
     * @param  array{mapping: array<string, int|null>, defaults: array<string, string>, values: array<string, array<string, string>>, date_order: string, result_from_remarks?: bool}  $settings
     * @return array<string, string>
     */
    public static function row(string $entity, array $cells, array $settings): array
    {
        $row = [];
        foreach (array_keys(self::FIELDS[$entity]) as $field) {
            $index = $settings['mapping'][$field] ?? null;
            $value = $index === null ? '' : trim((string) ($cells[$index] ?? ''));
            if ($value === '') {
                $value = trim((string) ($settings['defaults'][$field] ?? ''));
            }
            $translated = $settings['values'][$field][$value] ?? null;
            $row[$field] = self::clean($field, $translated ?? $value, $settings['date_order']);
        }
        if ($entity === 'grades') {
            // Never inferred: used only when the Registrar declared that Remarks holds the official result.
            if (! empty($settings['result_from_remarks']) && $row['official_result'] === '' && $row['remarks'] !== '') {
                $row['official_result'] = self::clean('official_result', $settings['values']['official_result'][$row['remarks']] ?? $row['remarks'], $settings['date_order']);
            }
            if ($row['remarks'] === '') {
                $row['remarks'] = $row['official_result'];
            }
        }

        return $row;
    }

    public static function clean(string $field, string $value, string $dateOrder = 'mdy'): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        return match ($field) {
            'gender' => match (strtolower($value)) {
                'm', 'male' => 'Male',
                'f', 'female' => 'Female',
                'prefer not to say' => 'Prefer not to say',
                default => $value,
            },
            'student_status' => self::status($value),
            'official_result' => match (strtolower(str_replace('.', '', $value))) {
                'passed', 'pass', 'p' => 'Passed',
                'failed', 'fail', 'f' => 'Failed',
                'incomplete', 'inc' => 'Incomplete',
                default => $value,
            },
            'year_level' => self::yearLevel($value),
            'admission_date', 'birth_date' => self::date($value, $dateOrder) ?? $value,
            'enrollment_email' => mb_strtolower($value),
            // A mobile number saved as a number in Excel loses its leading zero (9171234567).
            'contact_number' => preg_match('/^9\d{9}$/', $value) ? '0'.$value : $value,
            default => $value,
        };
    }

    /** Parse an Access/Excel date; returns null when the text is not a real calendar date. */
    public static function date(string $value, string $order = 'mdy'): ?string
    {
        $value = trim($value);
        if (($serial = SpreadsheetRows::serialDate($value)) !== null) {
            return $serial;
        }
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
        }
        $date = trim((string) preg_replace('/[ T]\d{1,2}:\d{2}(:\d{2})?(\s*[AaPp][Mm])?$/', '', $value));
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $date, $m)) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})$/', $date, $m)) {
            [$first, $second] = [(int) $m[1], (int) $m[2]];
            [$month, $day] = $order === 'dmy' ? [$second, $first] : [$first, $second];
            $year = (int) $m[3];
            if (strlen($m[3]) === 2) {
                $year += $year >= 50 ? 1900 : 2000;
            }
        } elseif (preg_match('/[A-Za-z]{3,}/', $date)) {
            // Month names ("Aug 1, 2018", "01-Aug-2018") are unambiguous.
            $parsed = DateTimeImmutable::createFromFormat('!d-M-Y', $date) ?: DateTimeImmutable::createFromFormat('!d-M-y', $date)
                ?: (strtotime($date) !== false ? new DateTimeImmutable('@'.strtotime($date)) : false);

            return $parsed ? $parsed->format('Y-m-d') : null;
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    private static function status(string $value): string
    {
        $key = trim((string) preg_replace('/[^a-z]+/', '_', strtolower($value)), '_');

        return match ($key) {
            'graduate', 'graduated', 'alumni', 'alumnus', 'alumna', 'grad' => 'graduated',
            'regular', 'reg' => 'regular',
            'irregular', 'irreg' => 'irregular',
            'transferred', 'transferred_out', 'transfer', 'transferee_out' => 'transferred',
            'dropped', 'drop', 'dropout', 'dropped_out' => 'dropped',
            'loa', 'leave', 'leave_of_absence', 'on_leave' => 'leave_of_absence',
            default => $key,
        };
    }

    private static function yearLevel(string $value): string
    {
        if (preg_match('/\d+/', $value, $m)) {
            return (string) (int) $m[0];
        }
        $roman = ['i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4, 'v' => 5, 'vi' => 6];
        if (preg_match('/\b(vi|v|iv|iii|ii|i)\b/i', $value, $m)) {
            return (string) $roman[strtolower($m[1])];
        }
        $words = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5];
        foreach ($words as $word => $level) {
            if (str_contains(strtolower($value), $word)) {
                return (string) $level;
            }
        }

        return $value;
    }
}
