<?php

namespace App\Services\StudentRecords;

use App\Jobs\ProcessLegacyUpload;
use App\Jobs\ScanLegacyUpload;
use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\LegacyMigrationBatch;
use App\Models\LegacyMigrationUpload;
use App\Models\Semester;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Registrar-run front end for the legacy migration pipeline: keeps the uploaded Access export
 * encrypted, learns its columns, converts it with the Registrar's mapping, and then hands the
 * result to the same stage/match/preflight services the server commands use.
 */
class LegacyUploadService
{
    private const DISK = 'local';

    private const MAX_COLUMNS = 100;

    private const MAX_DISTINCT = 200;

    /** One upload is one reviewable batch; larger tables are split (for example by school year). */
    public const MAX_ROWS = 50_000;

    private const CHUNK_BYTES = 1_048_576;

    /** Batches in these states hold only staging rows and can be discarded or rebuilt. */
    public const UNAPPROVED = ['loading', 'staged', 'matched', 'preflighted'];

    public function __construct(
        private readonly LegacyMigrationStagingService $staging,
        private readonly LegacyMigrationMatcher $matcher,
        private readonly LegacyMigrationPreflight $preflight,
    ) {}

    public function create(UploadedFile $file, string $entity, User $actor): LegacyMigrationUpload
    {
        $this->purgeAbandoned();
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        if (! in_array($extension, SpreadsheetRows::EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => ['Upload an Excel workbook (.xlsx) or a CSV file.']]);
        }
        $uuid = (string) Str::uuid();
        $path = "legacy-uploads/{$uuid}.bin";
        $this->encryptTo($file->getRealPath(), $path);

        $upload = LegacyMigrationUpload::query()->create([
            'uuid' => $uuid,
            'uploaded_by' => $actor->id,
            'entity' => $entity,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'original_sha256' => hash_file('sha256', $file->getRealPath()),
            'extension' => $extension === 'txt' ? 'csv' : $extension,
            'storage_path' => $path,
            'state' => 'uploaded',
        ]);
        ScanLegacyUpload::dispatch($upload->id);

        return $upload;
    }

    /** Learn headers, a few sample rows and the distinct values of each column. */
    public function scan(LegacyMigrationUpload $upload): void
    {
        $upload->update(['state' => 'scanning', 'error' => null]);
        $this->withPlainFile($upload, function (string $path) use ($upload): void {
            $headers = null;
            $samples = [];
            $distinct = [];
            $overflow = [];
            $rows = 0;
            foreach (SpreadsheetRows::read($path, $upload->extension) as $cells) {
                if ($headers === null) {
                    if (SpreadsheetCsv::isBlank($cells)) {
                        continue;
                    }
                    $headers = $this->headers($cells);

                    continue;
                }
                if (SpreadsheetCsv::isBlank($cells)) {
                    continue;
                }
                $rows++;
                if ($rows > self::MAX_ROWS) {
                    throw new InvalidArgumentException('This file has more than '.number_format(self::MAX_ROWS).' records. Split it into smaller files, for example one per school year or program, and upload each one.');
                }
                if (count($samples) < 5) {
                    $samples[] = array_slice(array_pad($cells, count($headers), ''), 0, count($headers));
                }
                foreach ($headers as $index => $unused) {
                    $value = trim((string) ($cells[$index] ?? ''));
                    if ($value === '' || isset($overflow[$index])) {
                        continue;
                    }
                    $distinct[$index][$value] = ($distinct[$index][$value] ?? 0) + 1;
                    if (count($distinct[$index]) > self::MAX_DISTINCT) {
                        $overflow[$index] = true;
                        unset($distinct[$index]);
                    }
                }
            }
            if ($headers === null || $rows === 0) {
                throw new InvalidArgumentException('The file has no header row or no records under it.');
            }
            $columns = [];
            foreach ($headers as $index => $name) {
                $values = $distinct[$index] ?? [];
                ksort($values, SORT_NATURAL | SORT_FLAG_CASE);
                $columns[] = ['index' => $index, 'name' => $name, 'distinct' => isset($overflow[$index]) ? null : $values];
            }
            $upload->update([
                'row_count' => $rows,
                'scan' => [
                    'columns' => $columns,
                    'samples' => $samples,
                    'suggested_mapping' => LegacyFieldRules::suggest($upload->entity, $headers),
                ],
                'state' => 'scanned',
            ]);
        });
    }

    /** Save the Registrar's mapping and queue conversion, staging, matching and preflight. */
    public function configure(LegacyMigrationUpload $upload, array $settings): LegacyMigrationUpload
    {
        if ($upload->state !== 'scanned' && $upload->state !== 'failed') {
            throw ValidationException::withMessages(['upload' => ['This file is already being checked or was imported. Change the mapping from its results instead.']]);
        }
        if ($upload->batch_id) {
            throw ValidationException::withMessages(['upload' => ['Discard the previous check before running it again.']]);
        }
        $columns = count($upload->scan['columns'] ?? []);
        foreach ($settings['mapping'] as $field => $index) {
            if ($index !== null && ($index < 0 || $index >= $columns)) {
                throw ValidationException::withMessages(["mapping.{$field}" => ['Choose a column from the uploaded file.']]);
            }
        }
        foreach (LegacyFieldRules::FIELDS[$upload->entity] as $field => $rule) {
            $hasSource = ($settings['mapping'][$field] ?? null) !== null || trim((string) ($settings['defaults'][$field] ?? '')) !== '';
            $derived = ($field === 'curriculum_code' && $settings['auto_curriculum'])
                || ($field === 'official_result' && $settings['result_from_remarks'] && ($settings['mapping']['remarks'] ?? null) !== null);
            if ($rule['required'] && ! $hasSource && ! $derived) {
                throw ValidationException::withMessages(["mapping.{$field}" => ["Choose a column or enter a value for {$rule['label']}."]]);
            }
        }
        $upload->update(['settings' => $settings, 'state' => 'queued', 'error' => null, 'skipped_count' => null]);
        ProcessLegacyUpload::dispatch($upload->id);

        return $upload;
    }

    /** Convert with the saved mapping, then run the unchanged stage, match and preflight steps. */
    public function process(LegacyMigrationUpload $upload): void
    {
        $upload->update(['state' => 'processing', 'error' => null]);
        $canonical = storage_path('app/private/legacy-uploads/'.$upload->uuid.'-canonical.csv');
        if (! is_dir(dirname($canonical))) {
            mkdir(dirname($canonical), 0700, true);
        }
        try {
            ['written' => $written, 'skipped' => $skipped] = $this->withPlainFile($upload, fn (string $path): array => $this->convert($upload, $path, $canonical));
            $upload->update(['skipped_count' => $skipped]);
            if ($written === 0) {
                throw new InvalidArgumentException($skipped > 0
                    ? "All {$skipped} students in this file are already in CDM Portal, so there is nothing new to import."
                    : 'The file has no records under its header row.');
            }
            $sha = hash_file('sha256', $canonical);
            $existing = LegacyMigrationBatch::where('entity', $upload->entity)->where('source_sha256', $sha)->first();
            if ($existing && $existing->status !== 'loading') {
                throw new InvalidArgumentException("These records, matched the same way, were already checked in batch #{$existing->id}. Open or discard that upload instead of checking them twice.");
            }
            try {
                $batch = $this->staging->stage($canonical, $upload->entity, 'registrar-upload:'.$upload->uuid);
            } catch (Throwable $exception) {
                // A half-loaded batch stays linked so the Registrar can discard it.
                $upload->update(['batch_id' => LegacyMigrationBatch::where('entity', $upload->entity)->where('source_sha256', $sha)->value('id')]);
                throw $exception;
            }
            $upload->update(['batch_id' => $batch->id]);
            $this->matcher->match($batch);
            $this->preflight->run($batch->fresh());
            $upload->update(['state' => 'ready']);
        } finally {
            if (is_file($canonical)) {
                unlink($canonical);
            }
        }
    }

    /** Re-run matching and preflight, e.g. after students were imported or terms were added. */
    public function recheck(LegacyMigrationBatch $batch): void
    {
        $this->matcher->match($batch);
        $this->preflight->run($batch->fresh());
    }

    /** Throw away an unapproved check so the same file can be mapped again. */
    public function remap(LegacyMigrationUpload $upload): LegacyMigrationUpload
    {
        if (in_array($upload->state, LegacyMigrationUpload::BUSY_STATES, true)) {
            throw ValidationException::withMessages(['upload' => ['Wait for the current check to finish.']]);
        }
        DB::transaction(function () use ($upload): void {
            if ($upload->batch_id) {
                $this->deleteUnapprovedBatch($upload->batch()->lockForUpdate()->firstOrFail());
            }
            $upload->update(['batch_id' => null, 'state' => 'scanned', 'error' => null, 'skipped_count' => null]);
        });

        return $upload->fresh();
    }

    public function discard(LegacyMigrationUpload $upload): void
    {
        if (in_array($upload->state, ['queued', 'processing'], true)) {
            throw ValidationException::withMessages(['upload' => ['Wait for the current check to finish.']]);
        }
        DB::transaction(function () use ($upload): void {
            if ($upload->batch_id) {
                $this->deleteUnapprovedBatch($upload->batch()->lockForUpdate()->firstOrFail());
            }
            $upload->update(['batch_id' => null, 'state' => 'discarded', 'scan' => null]);
        });
        $this->deleteFile($upload);
    }

    /**
     * Undo an approval before anything was imported, e.g. when the import keeps failing because a
     * student was added by hand after approval. The batch returns to "checked" so it can be checked
     * again, re-mapped or discarded. Partly imported batches keep their approval.
     */
    public function withdrawApproval(LegacyMigrationBatch $batch, User $actor): LegacyMigrationBatch
    {
        return DB::transaction(function () use ($batch, $actor): LegacyMigrationBatch {
            $locked = LegacyMigrationBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'approved' || in_array($locked->job_state, ['commit_queued', 'committing'], true)
                || $locked->rows()->where('status', 'imported')->exists()) {
                throw ValidationException::withMessages(['batch' => ['Only an approved batch with nothing imported yet, and no import running, can be withdrawn.']]);
            }
            Log::info('Legacy migration approval withdrawn', [
                'batch_id' => $locked->id, 'withdrawn_by' => $actor->id, 'approved_by' => $locked->approved_by,
                'approved_at' => $locked->approved_at?->toIso8601String(), 'approval_reference' => $locked->approval_reference,
                'backup_reference' => $locked->backup_reference, 'last_error' => $locked->job_error,
            ]);
            $locked->update([
                'status' => 'preflighted', 'approved_by' => null, 'approved_at' => null,
                'approval_reference' => null, 'backup_reference' => null, 'job_state' => null, 'job_error' => null,
            ]);

            return $locked;
        });
    }

    public function deleteUnapprovedBatch(LegacyMigrationBatch $batch): void
    {
        if (! in_array($batch->status, self::UNAPPROVED, true) || $batch->approved_by) {
            throw ValidationException::withMessages(['batch' => ['An approved or imported batch is kept as the migration record and cannot be discarded.']]);
        }
        $batch->rows()->delete();
        $batch->delete();
    }

    /** Uploaded files are only needed until their batch is imported or discarded. */
    public function deleteFile(LegacyMigrationUpload $upload): void
    {
        if ($upload->storage_path) {
            Storage::disk(self::DISK)->delete($upload->storage_path);
            $upload->update(['storage_path' => null]);
        }
    }

    /**
     * Write the portal-shaped CSV that the staging service reads. Each row also carries `file_row`,
     * its row number in the uploaded file, so problem lists point at the row the Registrar sees.
     *
     * @return array{written: int, skipped: int}
     */
    private function convert(LegacyMigrationUpload $upload, string $source, string $target): array
    {
        $settings = $upload->settings;
        $entity = $upload->entity;
        $columns = [...($entity === 'students' ? StudentRosterImportService::HEADERS : array_keys(LegacyFieldRules::FIELDS[$entity])), 'file_row'];
        $curricula = $entity === 'students' && $settings['auto_curriculum'] ? $this->singleActiveCurricula() : [];
        $spellings = $this->portalSpellings();
        $out = fopen($target, 'wb');
        if ($out === false) {
            throw new InvalidArgumentException('Temporary conversion file could not be created.');
        }
        $skipped = 0;
        $written = 0;
        try {
            fputcsv($out, $columns, ',', '"', '');
            $headerSeen = false;
            $existing = [];
            $pending = [];
            $flush = function () use (&$pending, &$existing, &$skipped, &$written, $out, $entity, $settings, $columns): void {
                if ($entity === 'students' && $settings['skip_existing'] && $pending !== []) {
                    $numbers = array_map(fn (array $row): string => $row['student_number'], $pending);
                    $existing = Student::query()->whereIn('student_number', array_filter($numbers))->pluck('student_number')
                        ->mapWithKeys(fn ($number) => [mb_strtolower($number) => true])->all();
                }
                foreach ($pending as $row) {
                    if ($entity === 'students' && $settings['skip_existing'] && isset($existing[mb_strtolower($row['student_number'])])) {
                        $skipped++;

                        continue;
                    }
                    fputcsv($out, array_map(fn (string $column): string => (string) ($row[$column] ?? ''), $columns), ',', '"', '');
                    $written++;
                }
                $pending = [];
            };
            foreach (SpreadsheetRows::read($source, $upload->extension) as $fileRow => $cells) {
                if (SpreadsheetCsv::isBlank($cells)) {
                    continue;
                }
                if (! $headerSeen) {
                    $headerSeen = true;

                    continue;
                }
                $row = LegacyFieldRules::row($entity, $cells, $settings);
                foreach ($spellings as $field => $exact) {
                    // Same code in different capitals (BSEd for BSED): use the portal's exact spelling.
                    if (isset($row[$field]) && $row[$field] !== '') {
                        $row[$field] = $exact[mb_strtolower($row[$field])] ?? $row[$field];
                    }
                }
                if ($entity === 'students' && $row['curriculum_code'] === '' && isset($curricula[$row['course_code']])) {
                    $row['curriculum_code'] = $curricula[$row['course_code']];
                }
                $row['file_row'] = (string) $fileRow;
                $pending[] = $row;
                if (count($pending) >= 500) {
                    $flush();
                }
            }
            $flush();
        } finally {
            fclose($out);
        }

        return ['written' => $written, 'skipped' => $skipped];
    }

    /**
     * Portal codes keyed by their lower-case form. A code that differs only in capitals from more than
     * one portal value is left alone, so this never chooses between two real codes.
     *
     * @return array<string, array<string, string>>
     */
    private function portalSpellings(): array
    {
        $unique = fn ($values): array => collect($values)->groupBy(fn ($value) => mb_strtolower((string) $value))
            ->filter(fn ($group) => $group->unique()->count() === 1)->map(fn ($group) => (string) $group->first())->all();

        return [
            'course_code' => $unique(Course::query()->pluck('course_code')),
            'curriculum_code' => $unique(Curriculum::query()->pluck('curriculum_code')),
            'academic_year' => $unique(AcademicYear::query()->pluck('school_year')),
            'semester' => $unique(Semester::query()->pluck('semester_name')),
        ];
    }

    /** @return array<string, string> course code => curriculum code, only where exactly one is active */
    private function singleActiveCurricula(): array
    {
        return Curriculum::query()->join('courses', 'courses.id', '=', 'curriculums.course_id')
            ->where('curriculums.status', 'active')
            ->get(['courses.course_code', 'curriculums.curriculum_code'])
            ->groupBy('course_code')
            ->filter(fn ($group) => $group->count() === 1)
            ->map(fn ($group) => $group->first()->curriculum_code)
            ->all();
    }

    /** @param  list<string>  $cells */
    private function headers(array $cells): array
    {
        if (count($cells) > self::MAX_COLUMNS) {
            throw new InvalidArgumentException('The file has more than '.self::MAX_COLUMNS.' columns. Export only the table you are importing.');
        }
        $headers = [];
        foreach ($cells as $index => $name) {
            $name = trim($name) === '' ? 'Column '.($index + 1) : trim($name);
            $headers[] = in_array($name, $headers, true) ? $name.' ('.($index + 1).')' : $name;
        }

        return $headers;
    }

    /** Encrypt in 1 MB pieces (one encrypted piece per line) so a large export never sits in memory. */
    private function encryptTo(string $source, string $target): void
    {
        $disk = Storage::disk(self::DISK);
        $disk->makeDirectory(dirname($target));
        $in = fopen($source, 'rb');
        $out = fopen($disk->path($target), 'wb');
        if ($in === false || $out === false) {
            throw ValidationException::withMessages(['file' => ['The file could not be saved. Try again.']]);
        }
        try {
            while (! feof($in)) {
                $chunk = fread($in, self::CHUNK_BYTES);
                if ($chunk !== false && $chunk !== '') {
                    fwrite($out, Crypt::encryptString($chunk)."\n");
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    private function decryptTo(string $source, string $target): void
    {
        $in = fopen(Storage::disk(self::DISK)->path($source), 'rb');
        $out = fopen($target, 'wb');
        if ($in === false || $out === false) {
            throw new InvalidArgumentException('The uploaded file could not be opened. Upload it again.');
        }
        try {
            while (($line = fgets($in)) !== false) {
                if (trim($line) !== '') {
                    fwrite($out, Crypt::decryptString(trim($line)));
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /** Decrypt the stored upload to a private temporary file for the duration of $work. */
    private function withPlainFile(LegacyMigrationUpload $upload, callable $work): mixed
    {
        if (! $upload->storage_path || ! Storage::disk(self::DISK)->exists($upload->storage_path)) {
            throw new InvalidArgumentException('The uploaded file is no longer available. Upload it again.');
        }
        $temp = tempnam(sys_get_temp_dir(), 'cdm-legacy-');
        $path = $temp.'.'.$upload->extension;
        rename($temp, $path);
        try {
            $this->decryptTo($upload->storage_path, $path);

            return $work($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /** Uploads nobody finished within a week are removed with their unapproved staging rows. */
    private function purgeAbandoned(): void
    {
        LegacyMigrationUpload::query()
            ->whereNotIn('state', ['imported', 'discarded'])
            ->where('updated_at', '<', now()->subDays(7))
            ->get()
            ->each(function (LegacyMigrationUpload $upload): void {
                if ($upload->batch && ! in_array($upload->batch->status, self::UNAPPROVED, true)) {
                    return;
                }
                try {
                    $this->discard($upload);
                } catch (Throwable) {
                    // Leave it for a person to review; never block a new upload.
                }
            });
    }
}
