<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Workflow Verifikasi Checklist Harian Cleaning Service (4 Jenjang)
    |--------------------------------------------------------------------------
    | Alur:
    |   CS submit
    |     -> Supervisi 1 (Kusnan Suhudi) — wajib cek fisik lokasi
    |     -> Supervisi 2 (Winaryo)       — approve dari ruangan (+ backup S1)
    |     -> Supervisi 3 (Denny Herlambang) — approve dari ruangan
    |     -> Supervisi 4 (Melodi Bella Astria) — approver akhir dari ruangan
    */
    'verification' => [
        'sla_hours' => (int) env('CAMS_VERIFICATION_SLA_HOURS', 24),

        'supervisors' => [
            'supervisi_1' => [
                'full_name' => env('CAMS_SUPERVISI_1_NAME', 'Kusnan Suhudi'),
                'nip'       => env('CAMS_SUPERVISI_1_NIP', '192'),
                'username'  => env('CAMS_SUPERVISI_1_USERNAME', 'kusnan'),
                'email'     => env('CAMS_SUPERVISI_1_EMAIL', 'kusnan@cams.com'),
                'password'  => env('CAMS_SUPERVISI_1_PASSWORD', 'password'),
            ],
            'supervisi_2' => [
                'full_name' => env('CAMS_SUPERVISI_2_NAME', 'Winaryo'),
                'nip'       => env('CAMS_SUPERVISI_2_NIP', '394'),
                'username'  => env('CAMS_SUPERVISI_2_USERNAME', 'winaryo'),
                'email'     => env('CAMS_SUPERVISI_2_EMAIL', 'winaryo@cams.com'),
                'password'  => env('CAMS_SUPERVISI_2_PASSWORD', 'password'),
            ],
            'supervisi_3' => [
                'full_name' => env('CAMS_SUPERVISI_3_NAME', 'Denny Herlambang'),
                'nip'       => env('CAMS_SUPERVISI_3_NIP', '879'),
                'username'  => env('CAMS_SUPERVISI_3_USERNAME', 'denny'),
                'email'     => env('CAMS_SUPERVISI_3_EMAIL', 'denny@cams.com'),
                'password'  => env('CAMS_SUPERVISI_3_PASSWORD', 'password'),
            ],
            'supervisi_4' => [
                'full_name' => env('CAMS_SUPERVISI_4_NAME', 'Melodi Bella Astria'),
                'nip'       => env('CAMS_SUPERVISI_4_NIP', '1192'),
                'username'  => env('CAMS_SUPERVISI_4_USERNAME', 'melodi'),
                'email'     => env('CAMS_SUPERVISI_4_EMAIL', 'melodi@cams.com'),
                'password'  => env('CAMS_SUPERVISI_4_PASSWORD', 'password'),
            ],
        ],
    ],

];
