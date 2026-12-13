import { api } from './api.js';
import { formError, invoiceNumber, paidAmount, remainingAmount } from './components.js';
import { rupiah } from './format.js';
import { icon } from './icons.js';
import { showReceiptModal } from './receipt.js';
import { methodLabel, openModal, setButtonLoading, toast } from './ui.js';

export const STAFF_PAYMENT_METHODS = [
    { value: 'tunai', label: 'Tunai', icon: 'banknote' },
    { value: 'transfer', label: 'Transfer', icon: 'wallet' },
];

export const CUSTOMER_PAYMENT_METHODS = [
    { value: 'tunai', label: 'Tunai di Kasir', icon: 'banknote' },
    { value: 'qris', label: 'Scan QRIS', icon: 'qr' },
];

export const PAYMENT_METHODS = STAFF_PAYMENT_METHODS;

export function openPaymentModal(transaksi, { onSuccess = null } = {}) {
    const total = Number(transaksi.total || 0);
    const paid = paidAmount(transaksi);
    const remaining = remainingAmount(transaksi);

    if (remaining <= 0.001) {
        toast('Transaksi ini sudah lunas.', 'info');
        return null;
    }

    const methodCards = STAFF_PAYMENT_METHODS.map((method, index) => `
        <label class="cursor-pointer">
            <input type="radio" name="metode_pembayaran" value="${method.value}" class="peer sr-only" ${index === 0 ? 'checked' : ''}>
            <span class="flex flex-col items-center gap-1.5 rounded-xl border border-coffee-200 bg-white px-2 py-3 text-[11px] font-semibold text-coffee-500 transition hover:border-clay-300 peer-checked:border-clay-500 peer-checked:bg-clay-50 peer-checked:text-clay-700 peer-focus-visible:ring-2 peer-focus-visible:ring-clay-500/40">
                ${icon(method.icon, 'size-4.5')}
                ${method.label}
            </span>
        </label>
    `).join('');

    const { close } = openModal({
        title: 'Catat pembayaran',
        subtitle: `${invoiceNumber(transaksi.id_transaksi)} · ${transaksi.pelanggan?.nama_pelanggan || 'Pelanggan umum'}`,
        body: `
            <div class="space-y-5">
                <div class="overflow-hidden rounded-2xl bg-coffee-900 p-4 text-cream-50">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <p class="text-[10px] font-semibold tracking-[0.16em] text-coffee-300 uppercase">Sisa tagihan</p>
                            <p class="mt-1 font-display text-2xl font-semibold tracking-tight">${rupiah(remaining)}</p>
                        </div>
                        <span class="flex size-11 items-center justify-center rounded-xl bg-white/10 text-clay-200">
                            ${icon('wallet', 'size-5')}
                        </span>
                    </div>
                    <div class="mt-4 grid grid-cols-2 gap-3 border-t border-white/10 pt-3 text-[11px]">
                        <div>
                            <p class="text-coffee-300/70">Total tagihan</p>
                            <p class="mt-0.5 font-semibold">${rupiah(total)}</p>
                        </div>
                        <div class="text-right">
                            <p class="text-coffee-300/70">Sudah dibayar</p>
                            <p class="mt-0.5 font-semibold">${rupiah(paid)}</p>
                        </div>
                    </div>
                </div>

                <form id="payment-form" class="space-y-4" novalidate>
                    <div>
                        <span class="field-label">Metode pembayaran</span>
                        <div class="grid grid-cols-2 gap-2">
                            ${methodCards}
                        </div>
                    </div>

                    <div>
                        <label for="jumlah_bayar" class="field-label">Jumlah dibayar</label>
                        <div class="relative">
                            <span class="pointer-events-none absolute inset-y-0 left-0 flex w-11 items-center justify-center text-xs font-semibold text-coffee-400">Rp</span>
                            <input id="jumlah_bayar" name="jumlah_bayar" type="number" inputmode="numeric" min="1" step="1"
                                value="${remaining}" class="input h-12 pl-11 font-display text-lg font-semibold">
                        </div>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button type="button" data-amount="${remaining}" class="btn-secondary btn-sm">Lunasi sisa</button>
                            <button type="button" data-amount="${Math.max(1, Math.floor(remaining / 2))}" class="btn-secondary btn-sm">Bayar sebagian</button>
                        </div>
                    </div>

                    <div id="cash-helper" class="space-y-2.5 rounded-2xl border border-coffee-200/70 bg-cream-100/70 p-3.5">
                        <div>
                            <label for="uang_diterima" class="field-label">Uang tunai diterima</label>
                            <div class="relative">
                                <span class="pointer-events-none absolute inset-y-0 left-0 flex w-11 items-center justify-center text-xs font-semibold text-coffee-400">Rp</span>
                                <input id="uang_diterima" type="number" inputmode="numeric" min="0" step="1000"
                                    value="${remaining}" class="input h-11 bg-white pl-11 font-display text-base font-semibold">
                            </div>
                            <div class="mt-2 flex flex-wrap gap-1.5">
                                <button type="button" data-cash="${remaining}" class="btn-secondary btn-sm">Uang pas</button>
                                <button type="button" data-cash="20000" class="btn-secondary btn-sm">Rp 20.000</button>
                                <button type="button" data-cash="50000" class="btn-secondary btn-sm">Rp 50.000</button>
                                <button type="button" data-cash="100000" class="btn-secondary btn-sm">Rp 100.000</button>
                            </div>
                        </div>
                        <div class="flex items-center justify-between border-t border-coffee-200/70 pt-2 text-xs">
                            <span class="font-medium text-coffee-500">Kembalian</span>
                            <span id="cash-change" class="font-display text-base font-semibold text-sage-700">${rupiah(0)}</span>
                        </div>
                    </div>

                    <div id="payment-error"></div>

                    <div class="flex items-start gap-2.5 rounded-xl bg-cream-200/60 px-3.5 py-3 text-[11px] leading-relaxed text-coffee-500">
                        ${icon('info', 'size-4 shrink-0 text-clay-600')}
                        <p>Pembayaran sebagian diperbolehkan. Status transaksi otomatis berubah menjadi <span class="font-semibold text-coffee-700">Lunas</span> saat sisa tagihan terpenuhi.</p>
                    </div>
                </form>
            </div>
        `,
        footer: `
            <button type="button" data-modal-close class="btn-secondary">Batal</button>
            <button type="submit" form="payment-form" id="payment-submit" class="btn-primary">
                ${icon('checkCircle', 'size-4')}
                Simpan pembayaran
            </button>
        `,
        onOpen: (panel, modalClose) => {
            const form = panel.querySelector('#payment-form');
            const amount = panel.querySelector('#jumlah_bayar');
            const cashHelper = panel.querySelector('#cash-helper');
            const cashInput = panel.querySelector('#uang_diterima');
            const cashChange = panel.querySelector('#cash-change');
            const errorBox = panel.querySelector('#payment-error');
            const submit = panel.querySelector('#payment-submit');
            const radios = form.querySelectorAll('input[name="metode_pembayaran"]');

            const currentMethod = () => new FormData(form).get('metode_pembayaran');

            const syncChange = () => {
                const due = Number(amount.value) || 0;
                const received = Number(cashInput.value) || 0;
                const diff = received - due;

                if (diff < -0.001) {
                    cashChange.textContent = `Kurang ${rupiah(Math.abs(diff))}`;
                    cashChange.className = 'font-display text-base font-semibold text-rose-600';
                } else {
                    cashChange.textContent = rupiah(Math.max(0, diff));
                    cashChange.className = 'font-display text-base font-semibold text-sage-700';
                }
            };

            const syncMethodUi = () => {
                const isCash = currentMethod() === 'tunai';
                cashHelper.classList.toggle('hidden', !isCash);
                if (isCash) syncChange();
            };

            radios.forEach((radio) => {
                radio.addEventListener('change', syncMethodUi);
            });

            amount.addEventListener('input', syncChange);
            cashInput.addEventListener('input', syncChange);

            panel.querySelectorAll('[data-amount]').forEach((button) => {
                button.addEventListener('click', () => {
                    amount.value = button.dataset.amount;
                    if (Number(cashInput.value) < Number(amount.value)) {
                        cashInput.value = button.dataset.amount;
                    }
                    syncChange();
                    amount.focus();
                    amount.select();
                });
            });

            panel.querySelectorAll('[data-cash]').forEach((button) => {
                button.addEventListener('click', () => {
                    const received = Number(button.dataset.cash);
                    cashInput.value = received;
                    if (received >= remaining) {
                        amount.value = remaining;
                    }
                    syncChange();
                });
            });

            syncMethodUi();

            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                errorBox.innerHTML = '';

                const rawAmount = Number(amount.value);
                const method = currentMethod();

                if (!rawAmount || rawAmount <= 0) {
                    errorBox.innerHTML = formError('Jumlah pembayaran harus lebih dari nol.');
                    amount.focus();
                    return;
                }

                if (rawAmount > remaining + 0.001) {
                    errorBox.innerHTML = formError(`Jumlah melebihi sisa tagihan ${rupiah(remaining)}.`);
                    amount.focus();
                    return;
                }

                const cashReceived = Number(cashInput.value);
                if (method === 'tunai' && cashInput.value !== '' && cashReceived + 0.001 < rawAmount) {
                    errorBox.innerHTML = formError('Uang tunai diterima kurang dari jumlah yang dibayar.');
                    cashInput.focus();
                    return;
                }

                setButtonLoading(submit, true, 'Menyimpan...');

                try {
                    const response = await api.post(`transaksi/${transaksi.id_transaksi}/pembayaran`, {
                        metode_pembayaran: method,
                        jumlah_bayar: rawAmount,
                    });

                    const isFull = response?.data?.status_pembayaran === 'lunas';
                    const change = method === 'tunai' && cashReceived > rawAmount
                        ? ` Kembalian: ${rupiah(cashReceived - rawAmount)}.`
                        : '';

                    toast(
                        isFull
                            ? `Pembayaran ${methodLabel(method)} lunas.${change}`
                            : `Pembayaran ${methodLabel(method)} berhasil dicatat.${change}`,
                        'success',
                        isFull ? 'Transaksi lunas' : 'Pembayaran tersimpan',
                    );

                    modalClose();
                    onSuccess?.(response?.data || null);

                    try {
                        const updated = await api.get(`transaksi/${transaksi.id_transaksi}`);
                        showReceiptModal(updated.data, { autoPrint: true });
                    } catch {
                        // Struk tetap bisa dicetak ulang dari riwayat transaksi.
                    }
                } catch (error) {
                    errorBox.innerHTML = formError(error?.firstError || error?.message || 'Pembayaran gagal disimpan.');
                    setButtonLoading(submit, false);
                }
            });
        },
    });

    return close;
}
