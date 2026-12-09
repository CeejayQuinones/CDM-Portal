<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentRequestPurpose;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Document request purposes. Students read the list; the Registrar adds, renames, reorders and deletes.
 * Requests store the purpose text itself, so changes here never alter requests already made.
 */
class DocumentRequestPurposeController extends Controller
{
    /** Student form: the purposes to offer, ending with the built-in "Others". */
    public function choices(): JsonResponse
    {
        return $this->ok(DocumentRequestPurpose::choices(), 'Purposes retrieved successfully.');
    }

    public function index(): JsonResponse
    {
        return $this->ok($this->list(), 'Purposes retrieved successfully.');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $purpose = DocumentRequestPurpose::create([
            'name' => $data['name'],
            'sort_order' => $data['sort_order'] ?? ((int) DocumentRequestPurpose::max('sort_order') + 1),
        ]);

        return $this->ok($purpose, 'Purpose added.', 201);
    }

    public function update(Request $request, DocumentRequestPurpose $purpose): JsonResponse
    {
        $purpose->update($request->validate($this->rules($purpose), $this->messages()));

        return $this->ok($purpose->fresh(), 'Purpose updated. Requests already made keep their original purpose.');
    }

    public function destroy(DocumentRequestPurpose $purpose): JsonResponse
    {
        $purpose->delete();

        return $this->ok($this->list(), 'Purpose deleted. Requests already made keep their original purpose.');
    }

    private function messages(): array
    {
        return [
            'name.not_regex' => '"Others" is always offered to students, so it cannot be added again.',
            'name.unique' => 'This purpose already exists.',
        ];
    }

    private function rules(?DocumentRequestPurpose $purpose = null): array
    {
        return [
            'name' => ['required', 'string', 'max:120', 'not_regex:/^\s*others\s*$/i', Rule::unique('document_request_purposes', 'name')->ignore($purpose?->id),
                // Same name in other capitals counts as a duplicate on every database.
                function (string $attribute, mixed $value, \Closure $fail) use ($purpose): void {
                    $taken = DocumentRequestPurpose::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $value))])
                        ->when($purpose, fn ($query) => $query->whereKeyNot($purpose->id))->exists();
                    if ($taken) {
                        $fail('This purpose already exists.');
                    }
                }],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ];
    }

    private function list()
    {
        return DocumentRequestPurpose::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'sort_order', 'updated_at']);
    }

    private function ok(mixed $data, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
