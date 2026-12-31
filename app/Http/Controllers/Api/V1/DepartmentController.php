<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Services\AuditLogService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    use ApiResponse;

    private function formatDept(Department $dept): array
    {
        return [
            'id' => $dept->id,
            'nama_departemen' => $dept->nama_departemen,
            'name' => $dept->nama_departemen,
            'urutan' => (int) $dept->urutan,
            'is_active' => (bool) $dept->is_active,
        ];
    }

    public function index(Request $request)
    {
        $departments = Department::query()
            ->when($request->has('is_active') && $request->get('is_active') !== '', function ($q) use ($request) {
                $q->where('is_active', filter_var($request->get('is_active'), FILTER_VALIDATE_BOOLEAN));
            })
            ->orderBy('urutan')
            ->orderBy('nama_departemen')
            ->get()
            ->map(fn (Department $d) => $this->formatDept($d));

        return $this->success($departments, 'Daftar departemen berhasil diambil.');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'nama_departemen' => ['required', 'string', 'max:100', 'unique:departments,nama_departemen'],
            'urutan' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ], [
            'nama_departemen.required' => 'Nama departemen wajib diisi.',
            'nama_departemen.unique' => 'Nama departemen sudah terdaftar.',
        ]);

        $dept = Department::create([
            'nama_departemen' => trim($data['nama_departemen']),
            'urutan' => $data['urutan'] ?? (((int) Department::max('urutan')) + 1),
            'is_active' => array_key_exists('is_active', $data) && $data['is_active'] !== null
                ? (bool) $data['is_active']
                : true,
        ]);

        AuditLogService::log('CREATE_DEPARTMENT', 'departments', $dept->id, null, $dept->toArray());

        return $this->success($this->formatDept($dept), 'Departemen berhasil ditambahkan.', 201);
    }

    public function update(Request $request, string $id)
    {
        $dept = Department::findOrFail($id);
        $old = $dept->toArray();

        $data = $request->validate([
            'nama_departemen' => ['required', 'string', 'max:100', Rule::unique('departments', 'nama_departemen')->ignore($dept->id)],
            'urutan' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ], [
            'nama_departemen.required' => 'Nama departemen wajib diisi.',
            'nama_departemen.unique' => 'Nama departemen sudah terdaftar.',
        ]);

        $dept->update([
            'nama_departemen' => trim($data['nama_departemen']),
            'urutan' => $data['urutan'] ?? $dept->urutan,
            'is_active' => array_key_exists('is_active', $data) && $data['is_active'] !== null
                ? (bool) $data['is_active']
                : $dept->is_active,
        ]);

        AuditLogService::log('UPDATE_DEPARTMENT', 'departments', $dept->id, $old, $dept->toArray());

        return $this->success($this->formatDept($dept), 'Departemen berhasil diperbarui.');
    }

    public function destroy(string $id)
    {
        $dept = Department::findOrFail($id);
        $old = $dept->toArray();
        $dept->delete();

        AuditLogService::log('DELETE_DEPARTMENT', 'departments', $old['id'], $old, null);

        return $this->success(null, 'Departemen berhasil dihapus.');
    }
}
