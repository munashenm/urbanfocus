<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class SyncStatusPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_page_reads_supplier_reports_and_queues_a_dry_run(): void
    {
        $dir = storage_path('app/syntech-status-'.uniqid());
        mkdir($dir, 0775, true);
        file_put_contents($dir.'/feed.xml', '<products></products>');
        file_put_contents($dir.'/last_sync_report.txt', "2026-12-10T22:10:00+00:00\nSyntech sync: {\"updated\":4,\"checked\":10}\n");
        config(['syntech.storage_dir' => $dir]);

        Product::factory()->create([
            'supplier_name' => '',
            'last_synced_at' => now()->subDays(10),
        ]);

        $admin = $this->admin();
        $this->actingAs($admin)
            ->get(route('admin.sync-status.index'))
            ->assertOk()
            ->assertSee('Syntech')
            ->assertSee('2026-12-10T22:10:00+00:00')
            ->assertSee('Blank supplier name');

        $this->actingAs($admin)
            ->post(route('admin.sync-status.loss-check'))
            ->assertRedirect();

        $flag = storage_path('app/pricing/pending_loss_check');
        $this->assertFileExists($flag);

        Artisan::call('pricing:run-pending');
        $this->assertFileDoesNotExist($flag);

        @unlink($dir.'/feed.xml');
        @unlink($dir.'/last_sync_report.txt');
        @rmdir($dir);
    }

    private function admin(): User
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $admin->syncRoles(['super-admin']);

        return $admin;
    }
}
