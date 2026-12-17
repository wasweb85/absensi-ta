<?php

namespace App\Http\Requests;

use App\Models\Siswa;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateSiswaRequest extends FormRequest
{
    protected ?string $rawPhoneInput = null;

    protected function prepareForValidation(): void
    {
        if ($this->has('no_hp_ortu')) {
            $raw = $this->input('no_hp_ortu');
            $trimmed = $raw !== null ? trim((string) $raw) : null;
            $this->rawPhoneInput = $trimmed;

            if ($trimmed === null || $trimmed === '') {
                $this->merge(['no_hp_ortu' => null]);
            } else {
                $format = WhatsAppService::inspectPhoneFormat($trimmed);
                $this->merge([
                    'no_hp_ortu' => ($format['valid'] && $format['normalized'] !== null)
                        ? $format['normalized']
                        : mb_substr($trimmed, 0, 20),
                ]);
            }
        }

        if ($this->has('tanggal_masuk')) {
            $rawTgl = trim((string) ($this->input('tanggal_masuk') ?? ''));
            if ($rawTgl === '') {
                $this->merge(['tanggal_masuk' => null]);
            } elseif (preg_match('/^\d{4}-\d{2}$/', $rawTgl)) {
                $this->merge(['tanggal_masuk' => $rawTgl.'-01']);
            }
        }
    }

    public function authorize(): bool
    {
        return in_array($this->user()?->role, ['admin', 'sekretaris', 'bendahara'], true);
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'nisn' => ['required', 'string', 'max:50', Rule::unique('siswa', 'nisn')->ignore($id)],
            'nama_lengkap' => ['required', 'string', 'max:150'],
            'jenis_kelamin' => ['required', 'in:L,P'],
            'id_kelas' => ['required', 'exists:kelas,id'],
            'no_hp_ortu' => ['nullable', 'string', 'max:20'],
            'nama_ortu' => ['nullable', 'string', 'max:150'],
            'alamat' => ['nullable', 'string'],
            'status' => ['required', 'in:aktif,nonaktif,lulus,pindah'],
            'tanggal_masuk' => ['nullable', 'date'],
        ];
    }

    /**
     * Validasi ulang nomor WhatsApp via Fonnte apabila nomor berubah saat mengedit data santri.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('no_hp_ortu')) {
                    return;
                }

                $candidate = $this->rawPhoneInput ?? trim((string) ($this->input('no_hp_ortu') ?? ''));
                if ($candidate === '') {
                    return;
                }

                $existingSiswa = Siswa::find($this->route('id'));
                if ($existingSiswa !== null) {
                    $existingRaw = trim((string) ($existingSiswa->no_hp_ortu ?? ''));
                    $existingFormat = WhatsAppService::inspectPhoneFormat($existingRaw);
                    $incomingFormat = WhatsAppService::inspectPhoneFormat($candidate);

                    if (
                        $existingRaw !== ''
                        && (
                            $existingRaw === $candidate
                            || ($existingFormat['normalized'] !== null && $existingFormat['normalized'] === $incomingFormat['normalized'])
                        )
                    ) {
                        return;
                    }
                }

                $format = WhatsAppService::inspectPhoneFormat($candidate);
                if (! $format['valid'] || $format['normalized'] === null) {
                    $validator->errors()->add('no_hp_ortu', $format['message']);

                    return;
                }

                $result = app(WhatsAppService::class)->validateWhatsAppNumber($format['normalized']);

                if ($result['status'] === 'registered') {
                    return;
                }

                if ($result['status'] === 'not_registered') {
                    $validator->errors()->add('no_hp_ortu', $result['message']);

                    return;
                }

                if ($result['status'] === 'unavailable' && $result['reason'] !== 'token_missing') {
                    $validator->errors()->add('no_hp_ortu', $result['message']);
                }
            },
        ];
    }
}
