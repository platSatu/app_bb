<?php

namespace App\Http\Controllers\Schedule;

use App\Models\ScheduleProgress;
use App\Models\ScheduleSubject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SubjectController extends ScheduleResourceController
{
    protected string $resource = 'subjects';

    protected array $columns = ['Ruangan'];

    protected array $with = ['room:id,name'];

    /** Pengaturan progres murid (opsional): aspek bebas 1–6, skala bertingkat 2–5 label atau angka 0–100. */
    protected function extraRules(Request $request, string $branchId, Model $item): array
    {
        return [
            'progress_enabled' => ['boolean'],
            'progress_parent' => ['boolean'],
            'progress_scale' => ['nullable', Rule::in(['level', 'number'])],
            'aspects' => ['nullable', 'array', 'max:6'],
            'aspects.*.key' => ['nullable', 'string', 'max:20'],
            'aspects.*.name' => ['nullable', 'string', 'max:60'],
            'aspects.*.hint' => ['nullable', 'string', 'max:150'],
            'levels' => ['nullable', 'array', 'max:5'],
            'levels.*' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * Nama aspek & label nilai selalu boleh diganti (kuncinya tetap, riwayat ikut nama baru). Setelah ada nilai terisi,
     * cara menilai & jumlah tingkat dikunci supaya nilai lama tidak berubah arti. Aspek yang dihapus hanya tidak tampil lagi.
     */
    protected function saved(Request $request, Model $item, array $data): void
    {
        $old = $item->progress ?? [];
        $seen = [];
        $aspects = collect($data['aspects'] ?? [])->filter(fn ($a) => filled($a['name'] ?? null))->values()->map(function ($a) use (&$seen) {
            $key = (string) ($a['key'] ?? '');
            $key = preg_match('/^[a-z0-9]{1,20}$/', $key) && ! isset($seen[$key]) ? $key : Str::lower(Str::random(8));
            $seen[$key] = true;

            return ['key' => $key, 'name' => trim($a['name']), 'hint' => trim((string) ($a['hint'] ?? '')) ?: null];
        })->all();
        $levels = collect($data['levels'] ?? [])->map(fn ($label) => trim((string) $label))->filter()->values()->all();
        $scale = $data['progress_scale'] ?? 'level';
        $enabled = (bool) ($data['progress_enabled'] ?? false);

        if (! $enabled && $aspects === [] && $old === []) {
            return;
        }

        if ($this->progressLocked($item)) {
            $scale = $old['scale'] ?? 'level';
            $oldCount = count($old['levels'] ?? ScheduleSubject::PROGRESS_LEVELS);

            if ($scale === 'level' && count($levels) !== $oldCount) {
                throw ValidationException::withMessages(['levels' => "Nilai sudah pernah diisi, jadi jumlah tingkat tetap {$oldCount}. Labelnya tetap boleh diganti."]);
            }
        }

        if ($enabled && $aspects === []) {
            throw ValidationException::withMessages(['aspects' => 'Isi minimal satu aspek yang dinilai.']);
        }

        if ($enabled && $scale === 'level' && count($levels) < 2) {
            throw ValidationException::withMessages(['levels' => 'Skala bertingkat butuh minimal 2 label, mis. Belum & Sudah.']);
        }

        $item->forceFill(['progress' => [
            'enabled' => $enabled,
            'aspects' => $aspects,
            'scale' => $scale,
            'levels' => $scale === 'level' ? $levels : ($old['levels'] ?? null),
            'parent' => (bool) ($data['progress_parent'] ?? false),
        ]])->save();
    }

    protected function formData(Request $request, Model $item): array
    {
        if (! $item->exists && $this->copySource) {
            $item->progress = $this->copySource->progress;
        }

        return ['progressLocked' => $this->progressLocked($item)];
    }

    private function progressLocked(Model $item): bool
    {
        return $item->exists && ScheduleProgress::where('subject_id', $item->getKey())->exists();
    }
}
