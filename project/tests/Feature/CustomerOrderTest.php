<?php

namespace Tests\Feature;

use App\Models\Kasir;
use App\Models\Menu;
use App\Models\Pelanggan;
use App\Models\Transaksi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerOrderTest extends TestCase
{
    use RefreshDatabase;

    private function menu(string $name, float $price): Menu
    {
        return Menu::create([
            'nama_menu' => $name,
            'harga' => $price,
        ]);
    }

    private function kasirAccount(string $name = 'Kasir Test'): User
    {
        $kasir = Kasir::create(['nama_kasir' => $name]);

        $user = User::create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@titiktemu.test',
            'password' => 'Kasir#Temu2026',
            'is_active' => true,
            'id_kasir' => $kasir->id_kasir,
        ]);

        $user->role = User::ROLE_KASIR;
        $user->save();

        return $user;
    }

    public function test_menu_is_public_for_customer_portal(): void
    {
        $this->menu('Kopi Susu', 18000);

        $this->getJson('/api/v1/menu')
            ->assertOk()
            ->assertJsonPath('data.0.nama_menu', 'Kopi Susu');
    }

    public function test_guest_can_create_order_and_initiate_online_payment(): void
    {
        $kopi = $this->menu('Kopi Susu', 18000);
        $roti = $this->menu('Roti Bakar', 18000);

        $response = $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Siti',
            'no_hp' => '081234567890',
            'items' => [
                ['id_menu' => $kopi->id_menu, 'jumlah' => 2],
                ['id_menu' => $roti->id_menu, 'jumlah' => 1],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.id_kasir', null)
            ->assertJsonPath('data.status', Transaksi::STATUS_PENDING)
            ->assertJsonPath('data.total', '54000.00')
            ->assertJsonStructure([
                'data' => [
                    'id_transaksi',
                    'kode_pesanan',
                    'pelanggan' => ['nama_pelanggan', 'no_hp'],
                    'details',
                ],
            ]);

        $kode = $response->json('data.kode_pesanan');
        $idTransaksi = $response->json('data.id_transaksi');

        $this->assertNotEmpty($kode);

        $this->assertDatabaseHas('transaksi', [
            'id_transaksi' => $idTransaksi,
            'kode_pesanan' => $kode,
            'id_kasir' => null,
            'total' => 54000,
        ]);

        $this->assertDatabaseHas('pelanggan', [
            'nama_pelanggan' => 'Siti',
            'no_hp' => '081234567890',
        ]);

        $this->getJson("/api/v1/pelanggan/pesanan/{$kode}")
            ->assertOk()
            ->assertJsonPath('data.total', '54000.00')
            ->assertJsonCount(2, 'data.details')
            ->assertJsonMissingPath('data.pelanggan')
            ->assertJsonMissingPath('data.pembayaran')
            ->assertJsonMissingPath('data.id_pelanggan')
            ->assertJsonMissingPath('data.id_kasir')
            ->assertJsonMissingPath('data.kasir');

        $this->postJson("/api/v1/pelanggan/pesanan/{$kode}/pembayaran", [
            'metode_pembayaran' => 'qris',
            'jumlah_bayar' => 54000,
        ])->assertCreated()
            ->assertJsonPath('data.pembayaran.status_pembayaran', 'pending')
            ->assertJsonPath('data.transaksi.status', Transaksi::STATUS_PENDING);

        $this->getJson("/api/v1/pelanggan/pesanan/{$kode}")
            ->assertOk()
            ->assertJsonPath('data.status', Transaksi::STATUS_PENDING)
            ->assertJsonPath('data.pembayaran', null)
            ->assertJsonMissingPath('data.pembayaran')
            ->assertJsonMissingPath('data.pelanggan');
    }

    public function test_guest_can_request_cash_payment_and_kasir_confirms_it(): void
    {
        $menu = $this->menu('Kopi', 15000);
        $kasir = $this->kasirAccount();

        $order = $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Budi',
            'no_hp' => '081211112222',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 1]],
        ])->assertCreated();

        $kode = $order->json('data.kode_pesanan');
        $idTransaksi = $order->json('data.id_transaksi');

        $cashRequest = $this->postJson("/api/v1/pelanggan/pesanan/{$kode}/pembayaran", [
            'metode_pembayaran' => 'tunai',
            'jumlah_bayar' => 15000,
        ])->assertCreated()
            ->assertJsonPath('data.pembayaran.metode_pembayaran', 'tunai')
            ->assertJsonPath('data.pembayaran.status_pembayaran', 'pending')
            ->assertJsonPath('data.transaksi.status', Transaksi::STATUS_PENDING);

        $pendingId = $cashRequest->json('data.pembayaran.id_pembayaran');

        // Cash cannot be confirmed via online payment webhook.
        $this->postJson('/api/v1/pembayaran/webhook', [
            'id_pembayaran' => $pendingId,
            'status' => 'lunas',
        ])->assertStatus(409);

        // Guest can still switch to QRIS before kasir confirms cash.
        $qrisSwitch = $this->postJson("/api/v1/pelanggan/pesanan/{$kode}/pembayaran", [
            'metode_pembayaran' => 'qris',
            'jumlah_bayar' => 15000,
        ])->assertCreated()
            ->assertJsonPath('data.pembayaran.metode_pembayaran', 'qris')
            ->assertJsonPath('data.pembayaran.status_pembayaran', 'pending');

        $this->assertDatabaseHas('pembayaran', [
            'id_pembayaran' => $pendingId,
            'status_pembayaran' => 'gagal',
        ]);

        // Transfer remains restricted to cashier confirmation.
        $this->postJson("/api/v1/pelanggan/pesanan/{$kode}/pembayaran", [
            'metode_pembayaran' => 'transfer',
            'jumlah_bayar' => 15000,
        ])->assertForbidden();

        // Kasir confirms cash payment and supersedes pending attempts.
        Sanctum::actingAs($kasir);
        $this->postJson("/api/v1/transaksi/{$idTransaksi}/pembayaran", [
            'metode_pembayaran' => 'tunai',
            'jumlah_bayar' => 15000,
        ])->assertCreated()
            ->assertJsonPath('data.status_pembayaran', 'lunas')
            ->assertJsonPath('data.transaksi.status', Transaksi::STATUS_DIBAYAR);

        $this->assertDatabaseHas('pembayaran', [
            'id_pembayaran' => $qrisSwitch->json('data.pembayaran.id_pembayaran'),
            'status_pembayaran' => 'gagal',
        ]);
    }

    public function test_guest_online_payment_requires_webhook_verification(): void
    {
        $menu = $this->menu('Latte', 25000);

        $order = $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Andi',
            'no_hp' => '081298765432',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 2]],
        ])->assertCreated();

        $kode = $order->json('data.kode_pesanan');
        $idTransaksi = $order->json('data.id_transaksi');

        $payResponse = $this->postJson("/api/v1/pelanggan/pesanan/{$kode}/pembayaran", [
            'metode_pembayaran' => 'qris',
            'jumlah_bayar' => 50000,
        ])->assertCreated()
            ->assertJsonPath('data.pembayaran.status_pembayaran', 'pending');

        $idPembayaran = $payResponse->json('data.pembayaran.id_pembayaran');

        $this->assertDatabaseHas('transaksi', [
            'id_transaksi' => $idTransaksi,
            'status' => Transaksi::STATUS_PENDING,
        ]);

        $this->postJson('/api/v1/pembayaran/webhook', [
            'id_pembayaran' => $idPembayaran,
            'status' => 'lunas',
        ])->assertOk()
            ->assertJsonPath('data.status_pembayaran', 'lunas');

        $this->assertDatabaseHas('transaksi', [
            'id_transaksi' => $idTransaksi,
            'status' => Transaksi::STATUS_DIBAYAR,
        ]);
    }

    public function test_guest_cannot_pay_in_partial_amounts_on_public_endpoint(): void
    {
        $menu = $this->menu('Latte', 25000);

        $first = $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Andi',
            'no_hp' => '081298765432',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 2]],
        ])->assertCreated();

        $kode = $first->json('data.kode_pesanan');

        $this->postJson("/api/v1/pelanggan/pesanan/{$kode}/pembayaran", [
            'metode_pembayaran' => 'transfer',
            'jumlah_bayar' => 20000,
        ])->assertForbidden();

        $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Andi Wijaya',
            'no_hp' => '081298765432',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 1]],
        ])->assertCreated();

        $this->assertSame(1, Pelanggan::query()->where('no_hp', '081298765432')->count());
        $this->assertDatabaseHas('pelanggan', [
            'no_hp' => '081298765432',
            'nama_pelanggan' => 'Andi Wijaya',
        ]);
    }

    public function test_customer_order_validation_and_unknown_code(): void
    {
        $menu = $this->menu('Espresso', 15000);

        $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Tanpa HP',
            'no_hp' => '12345',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('no_hp');

        $withoutPhone = $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Tamu Tanpa HP',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 1]],
        ])->assertCreated()
            ->assertJsonPath('data.pelanggan.nama_pelanggan', 'Tamu Tanpa HP')
            ->assertJsonPath('data.pelanggan.no_hp', null);

        $this->assertNotNull($withoutPhone->json('data.kode_pesanan'));

        $kasir = $this->kasirAccount('Kasir Pelanggan');
        Sanctum::actingAs($kasir);
        $this->postJson('/api/v1/pelanggan', [
            'nama_pelanggan' => 'Pelanggan Tanpa HP',
        ])->assertCreated()
            ->assertJsonPath('data.nama_pelanggan', 'Pelanggan Tanpa HP')
            ->assertJsonPath('data.no_hp', null);

        $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Tanpa Item',
            'items' => [],
        ])->assertStatus(422)->assertJsonValidationErrors('items');

        $this->getJson('/api/v1/pelanggan/pesanan/kode-tidak-ada')->assertNotFound();
    }

    public function test_kasir_can_see_and_pay_online_orders(): void
    {
        $menu = $this->menu('Mocha', 30000);
        $kasir = $this->kasirAccount();

        $order = $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Rina',
            'no_hp' => '081277778888',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 1]],
        ])->assertCreated();

        $kode = $order->json('data.kode_pesanan');
        $idTransaksi = $order->json('data.id_transaksi');

        Sanctum::actingAs($kasir);

        $list = $this->getJson('/api/v1/transaksi')->assertOk();
        $this->assertContains($kode, collect($list->json('data'))->pluck('kode_pesanan')->all());

        $this->getJson("/api/v1/transaksi/{$idTransaksi}")
            ->assertOk()
            ->assertJsonPath('data.kode_pesanan', $kode);

        $this->postJson("/api/v1/transaksi/{$idTransaksi}/pembayaran", [
            'metode_pembayaran' => 'transfer',
            'jumlah_bayar' => 30000,
        ])->assertCreated()
            ->assertJsonPath('data.transaksi.status', Transaksi::STATUS_DIBAYAR);

        $payments = $this->getJson('/api/v1/pembayaran')->assertOk();
        $this->assertContains($idTransaksi, collect($payments->json('data'))->pluck('id_transaksi')->all());
    }

    public function test_customer_can_cancel_pending_order(): void
    {
        $menu = $this->menu('Kopi', 20000);

        $order = $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Sari',
            'no_hp' => '081233334444',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 1]],
        ])->assertCreated();

        $kode = $order->json('data.kode_pesanan');
        $idTransaksi = $order->json('data.id_transaksi');

        $this->patchJson("/api/v1/pelanggan/pesanan/{$kode}/batal")
            ->assertOk()
            ->assertJsonPath('data.status', Transaksi::STATUS_DIBATALKAN);

        $this->assertDatabaseHas('transaksi', [
            'id_transaksi' => $idTransaksi,
            'status' => Transaksi::STATUS_DIBATALKAN,
        ]);

        $this->patchJson("/api/v1/pelanggan/pesanan/{$kode}/batal")->assertStatus(409);
        $this->patchJson('/api/v1/pelanggan/pesanan/kode-tidak-ada/batal')->assertNotFound();

        $this->postJson("/api/v1/pelanggan/pesanan/{$kode}/pembayaran", [
            'metode_pembayaran' => 'qris',
            'jumlah_bayar' => 20000,
        ])->assertStatus(409);

        $kasir = $this->kasirAccount();
        Sanctum::actingAs($kasir);

        $list = $this->getJson('/api/v1/transaksi')->assertOk();
        $cancelled = collect($list->json('data'))->firstWhere('kode_pesanan', $kode);
        $this->assertNotNull($cancelled);
        $this->assertSame(Transaksi::STATUS_DIBATALKAN, $cancelled['status']);
    }

    public function test_cancelling_order_fails_pending_online_payment(): void
    {
        $menu = $this->menu('Latte', 25000);

        $order = $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Dewi',
            'no_hp' => '081255556666',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 1]],
        ])->assertCreated();

        $kode = $order->json('data.kode_pesanan');
        $idTransaksi = $order->json('data.id_transaksi');

        $payResponse = $this->postJson("/api/v1/pelanggan/pesanan/{$kode}/pembayaran", [
            'metode_pembayaran' => 'qris',
            'jumlah_bayar' => 25000,
        ])->assertCreated();

        $idPembayaran = $payResponse->json('data.pembayaran.id_pembayaran');

        $this->patchJson("/api/v1/pelanggan/pesanan/{$kode}/batal")->assertOk();

        $this->assertDatabaseHas('pembayaran', [
            'id_pembayaran' => $idPembayaran,
            'status_pembayaran' => 'gagal',
        ]);

        $this->postJson('/api/v1/pembayaran/webhook', [
            'id_pembayaran' => $idPembayaran,
            'status' => 'lunas',
        ])->assertStatus(409);

        $this->assertDatabaseHas('transaksi', [
            'id_transaksi' => $idTransaksi,
            'status' => Transaksi::STATUS_DIBATALKAN,
        ]);
    }

    public function test_customer_cannot_cancel_paid_order(): void
    {
        $menu = $this->menu('Mocha', 30000);

        $order = $this->postJson('/api/v1/pelanggan/pesanan', [
            'nama_pelanggan' => 'Rina',
            'no_hp' => '081277778888',
            'items' => [['id_menu' => $menu->id_menu, 'jumlah' => 1]],
        ])->assertCreated();

        $kode = $order->json('data.kode_pesanan');
        $idTransaksi = $order->json('data.id_transaksi');

        $payResponse = $this->postJson("/api/v1/pelanggan/pesanan/{$kode}/pembayaran", [
            'metode_pembayaran' => 'qris',
            'jumlah_bayar' => 30000,
        ])->assertCreated();

        $this->postJson('/api/v1/pembayaran/webhook', [
            'id_pembayaran' => $payResponse->json('data.pembayaran.id_pembayaran'),
            'status' => 'lunas',
        ])->assertOk();

        $this->patchJson("/api/v1/pelanggan/pesanan/{$kode}/batal")->assertStatus(409);

        $this->assertDatabaseHas('transaksi', [
            'id_transaksi' => $idTransaksi,
            'status' => Transaksi::STATUS_DIBAYAR,
        ]);
    }
}
