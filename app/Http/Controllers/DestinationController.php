<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Source;
use App\Support\SsrfGuard;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class DestinationController extends Controller
{
    use ResolvesWorkspace;

    /** Headers the HTTP layer or the gateway itself controls. */
    private const RESERVED_HEADERS = [
        'host', 'content-length', 'content-encoding', 'transfer-encoding', 'connection', 'te', 'upgrade',
    ];

    public function store(Request $request, int $workspace, string $source): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $this->authorizeManage($current);
        $record = $this->findSource($current['id'], $source);

        $data = $this->validated($request, creating: true);

        $record->destinations()->create([
            'name'                  => $data['name'],
            'target_url'            => $data['target_url'],
            'rate_limit_per_minute' => $data['rate_limit_per_minute'] ?? null,
            'max_retries'           => $data['max_retries'],
            'custom_headers'        => $this->headerMap($data['headers'] ?? [], []),
        ]);

        return $this->backToSource($current['id'], $record);
    }

    public function update(Request $request, int $workspace, string $source, string $destination): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $this->authorizeManage($current);
        $record = $this->findSource($current['id'], $source);
        $target = $record->destinations()->findOrFail($destination);

        $data = $this->validated($request, creating: false);

        $target->update([
            'name'                  => $data['name'],
            'target_url'            => $data['target_url'],
            'rate_limit_per_minute' => $data['rate_limit_per_minute'] ?? null,
            'max_retries'           => $data['max_retries'],
            // header values are write-only: a blank value keeps the stored one
            'custom_headers'        => $this->headerMap($data['headers'] ?? [], $target->custom_headers ?? []),
        ]);

        return $this->backToSource($current['id'], $record);
    }

    public function destroy(Request $request, int $workspace, string $source, string $destination): RedirectResponse
    {
        [$current] = $this->resolveWorkspace($request, $workspace);
        $this->authorizeManage($current);
        $record = $this->findSource($current['id'], $source);

        // Soft delete: the delivery history that points at it is kept
        $record->destinations()->findOrFail($destination)->delete();

        return $this->backToSource($current['id'], $record);
    }

    private function validated(Request $request, bool $creating): array
    {
        $valueRules = ['string', 'max:1024', 'regex:/^[^\r\n]*$/'];

        $data = $request->validate([
            'name'                  => ['required', 'string', 'max:100'],
            'target_url'            => [
                'bail', 'required', 'string', 'max:2048', 'url:http,https',
                function (string $attribute, mixed $value, Closure $fail) {
                    try {
                        SsrfGuard::assertSafe($value);
                    } catch (InvalidArgumentException $e) {
                        $fail($e->getMessage());
                    }
                },
            ],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_retries'           => ['required', 'integer', 'min:0', 'max:10'],
            'headers'               => ['nullable', 'array', 'max:20'],
            'headers.*.name'        => [
                'required', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/',
                function (string $attribute, mixed $value, Closure $fail) {
                    $name = strtolower($value);

                    if (in_array($name, self::RESERVED_HEADERS, true) || str_starts_with($name, 'x-gateway-')) {
                        $fail('That header is set by the gateway or the HTTP layer.');
                    }
                },
            ],
            'headers.*.value'       => array_merge($creating ? ['required'] : ['nullable'], $valueRules),
        ]);

        $names = collect($data['headers'] ?? [])->pluck('name')->map(fn (string $name) => strtolower($name));

        if ($names->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['headers' => 'Header names must be unique.']);
        }

        return $data;
    }

    /**
     * @param  array<int, array{name: string, value: ?string}>  $rows
     * @param  array<string, string>  $existing
     * @return array<string, string>
     */
    private function headerMap(array $rows, array $existing): array
    {
        $existingByLowerName = array_change_key_case($existing, CASE_LOWER);
        $map = [];

        foreach (array_values($rows) as $index => $row) {
            $value = $row['value'] ?? null;

            if ($value === null || $value === '') {
                $key = strtolower($row['name']);

                if (! array_key_exists($key, $existingByLowerName)) {
                    throw ValidationException::withMessages([
                        "headers.{$index}.value" => 'A value is required for new headers.',
                    ]);
                }

                $value = $existingByLowerName[$key];
            }

            $map[$row['name']] = $value;
        }

        return $map;
    }

    private function backToSource(int $workspaceId, Source $source): RedirectResponse
    {
        return redirect()->route('workspaces.sources.show', [$workspaceId, $source->id]);
    }
}
