<?php

namespace App\Http\Requests\Master;

use App\Models\RoomArea;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class RoomAreaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if ($this->has('name') && !$this->has('nama_area')) {
            $merged['nama_area'] = $this->input('name');
        }

        if ($this->has('nomor') && is_string($this->input('nomor'))) {
            $merged['nomor'] = trim($this->input('nomor'));
        }

        $nama = $merged['nama_area'] ?? $this->input('nama_area');
        if (is_string($nama)) {
            $merged['nama_area'] = trim($nama);
        }

        if ($this->has('urutan')) {
            $urutan = $this->input('urutan');
            $merged['urutan'] = ($urutan === null || $urutan === '') ? null : (int) $urutan;
        }

        if (!empty($merged)) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        $areaParam = $this->route('room_area') ?? $this->route('id');
        $id = $areaParam instanceof RoomArea ? $areaParam->id : $areaParam;

        return [
            'nomor' => ['required', 'string', 'max:10'],
            'nama_area' => [
                'required',
                'string',
                'max:100',
                Rule::unique('room_areas', 'nama_area')->ignore($id),
            ],
            'urutan' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'nomor.required' => 'Nomor area wajib diisi.',
            'nomor.max' => 'Nomor area maksimal 10 karakter.',
            'nama_area.required' => 'Nama area wajib diisi.',
            'nama_area.max' => 'Nama area maksimal 100 karakter.',
            'nama_area.unique' => 'Nama area sudah terdaftar.',
            'urutan.integer' => 'Urutan harus berupa angka.',
            'urutan.min' => 'Urutan minimal 1.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => 'Validasi gagal.',
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }
}
