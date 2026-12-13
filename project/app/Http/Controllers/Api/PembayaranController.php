<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Pembayaran\StorePembayaranRequest;
use App\Http\Resources\PembayaranResource;
use App\Models\Pembayaran;
use App\Models\Transaksi;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PembayaranController extends ApiController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'id_transaksi' => ['nullable', 'integer', 'exists:transaksi,id_transaksi'],
            'status_pembayaran' => ['nullable', 'string', Rule::in([
                Pembayaran::STATUS_PENDING,
                Pembayaran::STATUS_SEBAGIAN,
                Pembayaran::STATUS_LUNAS,
                Pembayaran::STATUS_GAGAL,
                Pembayaran::STATUS_DIKEMBALIKAN,
            ])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();

        $query = Pembayaran::query()
            ->with('transaksi')
            ->when($validated['id_transaksi'] ?? null, fn ($query, $id) => $query->where('id_transaksi', $id))
            ->when($validated['status_pembayaran'] ?? null, fn ($query, $status) => $query->where('status_pembayaran', $status));

        if (! $user->isAdmin()) {
            if (! $user->id_kasir) {
                abort(403, 'Akun kasir belum terhubung ke data kasir.');
            }

            $query->whereHas('transaksi', function ($query) use ($user) {
                $query->where('id_kasir', $user->id_kasir)
                    ->orWhereNull('id_kasir');
            });
        }

        return PembayaranResource::collection(
            $query->orderByDesc('tanggal_pembayaran')->paginate($validated['per_page'] ?? 15)->withQueryString()
        );
    }

    public function store(StorePembayaranRequest $request, Transaksi $transaksi): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();

        if (Pembayaran::isOnline($data['metode_pembayaran'])) {
            return response()->json([
                'message' => 'Pembayaran online harus diverifikasi melalui penyedia pembayaran.',
            ], 403);
        }

        if ($user->isAdmin()) {
            // Admin can confirm any manual payment
        } elseif (! $user->id_kasir) {
            abort(403, 'Akun kasir belum terhubung ke data kasir.');
        } elseif (($transaksi->id_kasir ?? null) !== null && (int) $transaksi->id_kasir !== (int) $user->id_kasir) {
            abort(403, 'Anda tidak memiliki akses ke transaksi ini.');
        }

        $pembayaran = DB::transaction(function () use ($transaksi, $data) {
            $locked = Transaksi::whereKey($transaksi->id_transaksi)->lockForUpdate()->firstOrFail();

            if ($locked->status === Transaksi::STATUS_DIBATALKAN) {
                abort(409, 'Transaksi yang dibatalkan tidak dapat menerima pembayaran.');
            }

            $paid = (float) $locked->pembayaran()
                ->whereIn('status_pembayaran', [Pembayaran::STATUS_SEBAGIAN, Pembayaran::STATUS_LUNAS])
                ->sum('jumlah_bayar');

            $remaining = round((float) $locked->total - $paid, 2);

            if ($remaining <= 0) {
                abort(409, 'Transaksi sudah lunas.');
            }

            $amount = round((float) $data['jumlah_bayar'], 2);

            if ($amount > $remaining + 0.001) {
                throw ValidationException::withMessages([
                    'jumlah_bayar' => [
                        'Jumlah pembayaran melebihi sisa tagihan Rp '.number_format($remaining, 2, ',', '.').'.',
                    ],
                ]);
            }

            $isFull = abs($amount - $remaining) <= 0.001;

            // Close prior unconfirmed manual payment requests (or all pending when settled in full).
            $locked->pembayaran()
                ->where('status_pembayaran', Pembayaran::STATUS_PENDING)
                ->when(! $isFull, fn ($query) => $query->whereIn('metode_pembayaran', Pembayaran::MANUAL_METHODS))
                ->update(['status_pembayaran' => Pembayaran::STATUS_GAGAL]);

            $pembayaran = $locked->pembayaran()->create([
                'metode_pembayaran' => $data['metode_pembayaran'],
                'jumlah_bayar' => $amount,
                'status_pembayaran' => $isFull ? Pembayaran::STATUS_LUNAS : Pembayaran::STATUS_SEBAGIAN,
                'tanggal_pembayaran' => now(),
            ]);

            if ($isFull) {
                $locked->update(['status' => Transaksi::STATUS_DIBAYAR]);
            }

            return $pembayaran;
        });

        $pembayaran->load('transaksi');

        AuditLogger::log('pembayaran.created', 'pembayaran', $pembayaran->id_pembayaran, [
            'id_transaksi' => $pembayaran->id_transaksi,
            'metode' => $pembayaran->metode_pembayaran,
            'jumlah' => $pembayaran->jumlah_bayar,
            'status' => $pembayaran->status_pembayaran,
        ]);

        return (new PembayaranResource($pembayaran))
            ->additional(['message' => 'Pembayaran berhasil dicatat.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Pembayaran $pembayaran): PembayaranResource
    {
        $this->ensureCanAccessTransaksi($request, $pembayaran->transaksi);

        $pembayaran->load('transaksi');

        return new PembayaranResource($pembayaran);
    }

    public function webhook(Request $request): JsonResponse
    {
        $secret = config('services.payment.webhook_secret');

        if ($secret !== null && ! hash_equals($secret, (string) $request->header('X-Payment-Secret', ''))) {
            abort(403, 'Webhook secret tidak valid.');
        }

        $validated = $request->validate([
            'id_pembayaran' => ['required', 'integer', 'exists:pembayaran,id_pembayaran'],
            'status' => ['required', 'string', Rule::in([
                Pembayaran::STATUS_LUNAS,
                Pembayaran::STATUS_SEBAGIAN,
                Pembayaran::STATUS_GAGAL,
            ])],
        ]);

        $result = DB::transaction(function () use ($validated) {
            $pembayaran = Pembayaran::whereKey($validated['id_pembayaran'])->lockForUpdate()->firstOrFail();

            if (! Pembayaran::isOnline($pembayaran->metode_pembayaran)) {
                abort(409, 'Webhook hanya untuk pembayaran online.');
            }

            if ($pembayaran->status_pembayaran !== Pembayaran::STATUS_PENDING) {
                abort(409, 'Pembayaran sudah diproses.');
            }

            $transaksi = Transaksi::whereKey($pembayaran->id_transaksi)->lockForUpdate()->firstOrFail();

            if ($transaksi->status === Transaksi::STATUS_DIBATALKAN) {
                $pembayaran->update(['status_pembayaran' => Pembayaran::STATUS_GAGAL]);

                return $pembayaran;
            }

            $pembayaran->update(['status_pembayaran' => $validated['status']]);

            if ($validated['status'] === Pembayaran::STATUS_LUNAS) {
                $paid = (float) $transaksi->pembayaran()
                    ->whereIn('status_pembayaran', [Pembayaran::STATUS_SEBAGIAN, Pembayaran::STATUS_LUNAS])
                    ->sum('jumlah_bayar');

                if (abs($paid - (float) $transaksi->total) <= 0.001) {
                    $transaksi->update(['status' => Transaksi::STATUS_DIBAYAR]);
                }
            }

            return $pembayaran;
        });

        $result->load('transaksi');

        AuditLogger::log('pembayaran.webhook', 'pembayaran', $result->id_pembayaran, [
            'status' => $result->status_pembayaran,
            'id_transaksi' => $result->id_transaksi,
        ]);

        return response()->json([
            'message' => 'Webhook diproses.',
            'data' => new PembayaranResource($result),
        ]);
    }
}
