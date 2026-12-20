<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\DatabaseBackupWarning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DatabaseBackupTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = storage_path('framework/testing/backup-'.\Illuminate\Support\Str::uuid());
        File::ensureDirectoryExists($this->directory);
        config([
            'database-backup.enabled' => true,
            'database-backup.status_file' => $this->directory.'/status.json',
            'database-backup.request_file' => $this->directory.'/pending',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_superadmin_can_view_status_and_queue_audited_backup(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin->assignRole('super_admin');
        file_put_contents(config('database-backup.status_file'), json_encode([
            'last_success' => ['at' => now()->toIso8601String(), 'size' => 1048576, 'secondary' => false],
        ]));
        $this->actingAs($admin)->get(route('admin.backup.index'))
            ->assertOk()->assertSee('1,00 MB')->assertSee('Belum dikonfigurasi');
        $this->post(route('admin.backup.store'))->assertRedirect()->assertSessionHas('success');
        $this->assertFileExists(config('database-backup.request_file'));
        $this->assertTrue(AuditLog::where('aksi', 'backup_database_request')->where('user_id', $admin->id)->exists());
    }

    public function test_ordinary_user_cannot_access_backup(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user)->get(route('admin.backup.index'))->assertForbidden();
        $this->post(route('admin.backup.store'))->assertForbidden();
        $this->assertFileDoesNotExist(config('database-backup.request_file'));
    }

    public function test_monitor_notifies_superadmin_once_when_backup_is_stale(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin->assignRole('super_admin');
        file_put_contents(config('database-backup.status_file'), json_encode([
            'last_success' => ['at' => now()->subHours(27)->toIso8601String()],
        ]));
        $this->artisan('database-backup:monitor')->assertSuccessful();
        $this->artisan('database-backup:monitor')->assertSuccessful();
        Notification::assertSentToTimes($admin, DatabaseBackupWarning::class, 1);
        Notification::assertNotSentTo($user, DatabaseBackupWarning::class);
    }
}
