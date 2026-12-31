<?php

namespace Database\Seeders;

use App\Models\Department;
use Illuminate\Database\Seeder;

class DepartmentSeeder extends Seeder
{
    private const DEPARTMENTS = [
        'Finance and Accounting',
        'HRD & GA',
        'Information and Technology',
        'Legal & Compliance',
        'Outsource / Tamu',
        'Plant Management',
        'Production',
        'Quality Assurance',
        'Quality Control',
        'Regulatory Affairs & PV',
        'Supply Chain',
        'Technical and Development',
        'Tamu/Outsourcing',
    ];

    public function run(): void
    {
        foreach (self::DEPARTMENTS as $idx => $name) {
            Department::firstOrCreate(
                ['nama_departemen' => $name],
                ['urutan' => $idx + 1, 'is_active' => true]
            );
        }

        $this->command?->info('DepartmentSeeder selesai: ' . count(self::DEPARTMENTS) . ' departemen tersedia.');
    }
}
