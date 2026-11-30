<?php

namespace Tests;

use App\Enums\UserStatus;
use App\Models\ToolsInventory;
use App\Models\User;
use App\Services\ToolLifeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // Semua halaman wajib login; test feature default login sebagai admin.
        if (in_array(RefreshDatabase::class, class_uses_recursive($this), true)) {
            $this->actingAs($this->createAdmin());
        }
    }

    protected function createAdmin(): User
    {
        return User::query()->create([
            'name' => 'Admin Test',
            'email' => 'admin@test.local',
            'role' => 'admin',
            'status' => UserStatus::Active,
            'password' => 'password',
        ]);
    }

    /**
     * Aktifkan pelacakan life tool (seolah sudah pernah diganti lewat form pada waktu ini).
     * Tool baru dari factory "belum dilacak" → life tidak dihitung sebelum diaktifkan.
     */
    protected function activateLife(ToolsInventory $tool, string $at = '2026-01-01 00:00:00'): ToolsInventory
    {
        app(ToolLifeService::class)->reset($tool->id, substr($at, 0, 10), 'Setup test', 'Aktivasi test', usageAt: $at);

        return $tool->refresh();
    }

    /** Akun PIC aktif (login username + PIN 6 digit). */
    protected function createPic(array $attributes = []): User
    {
        return User::query()->create([
            'name' => 'Budi Operator',
            'username' => 'budi',
            'role' => 'pic',
            'status' => UserStatus::Active,
            'machine_name' => 'Heading #01',
            'password' => '123456',
            ...$attributes,
        ]);
    }
}
