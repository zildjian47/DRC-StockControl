<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            [
                'name'              => 'Budi Santoso (PPIC)',
                'username'          => 'ppic',
                'email'             => 'ppic@drc.co.id',
                'role'              => User::ROLE_PPIC,
                'status'            => User::STATUS_ACTIVE,
                'password'          => Hash::make('password'),
                'email_verified_at' => now(),
            ],
            [
                'name'              => 'Andi Pratama (Material)',
                'username'          => 'material',
                'email'             => 'material@drc.co.id',
                'role'              => User::ROLE_STAFF_MATERIAL,
                'status'            => User::STATUS_ACTIVE,
                'password'          => Hash::make('password'),
                'email_verified_at' => now(),
            ],
            [
                'name'              => 'Riko Saputra (FG)',
                'username'          => 'fg',
                'email'             => 'fg@drc.co.id',
                'role'              => User::ROLE_STAFF_FG,
                'status'            => User::STATUS_ACTIVE,
                'password'          => Hash::make('password'),
                'email_verified_at' => now(),
            ],
            [
                'name'              => 'Dewi Lestari (QC)',
                'username'          => 'qc',
                'email'             => 'qc@drc.co.id',
                'role'              => User::ROLE_STAFF_QC,
                'status'            => User::STATUS_ACTIVE,
                'password'          => Hash::make('password'),
                'email_verified_at' => now(),
            ],
        ];

        // Gunakan firstOrCreate agar db:seed ulang tidak pernah menimpa password/role akun produksi
        foreach ($accounts as $acc) {
            User::firstOrCreate(
                ['email' => $acc['email']],
                $acc
            );
        }
    }
}