<?php

use App\Models\User;
use Database\Seeders\AcademicUnitSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(AcademicUnitSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

it('menu di luar hak peran dialihkan ke dasbor dengan notifikasi', function () {
    $this->actingAs(User::where('username', 'dosen')->firstOrFail())
        ->get('/cpls')
        ->assertRedirect('/dashboard');

    expect(session('filament.notifications'))->not->toBeEmpty();
});

it('dasbor tidak ikut dialihkan agar tidak berulang', function () {
    $this->actingAs(User::where('username', 'dosen')->firstOrFail())
        ->get('/dashboard')
        ->assertSuccessful();
});
