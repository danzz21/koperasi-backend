<x-filament-panels::page>
    @php($rp = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.'))
    <div class="space-y-6">
        <div class="rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
            Masukkan saldo awal dan koreksi melalui pasangan debit-kredit. Saldo lama tidak dibuat otomatis; input saldo awal dibutuhkan agar neraca mencakup posisi sebelum jurnal otomatis ini aktif.
        </div>

        <form wire:submit="save" class="space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
            <h2 class="font-bold text-gray-900">Catat jurnal / saldo awal</h2>
            <div class="grid gap-4 md:grid-cols-2">
                <label class="text-sm font-semibold">Tanggal
                    <input type="date" wire:model="tanggal" class="mt-1 w-full rounded-lg border-gray-300" required>
                    @error('tanggal') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
                </label>
                <label class="text-sm font-semibold">Jumlah
                    <input type="number" min="0.01" step="0.01" wire:model="jumlah" class="mt-1 w-full rounded-lg border-gray-300" required>
                    @error('jumlah') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
                </label>
                <label class="text-sm font-semibold">Akun Debit
                    <select wire:model="akun_debit" class="mt-1 w-full rounded-lg border-gray-300">
                        @foreach ($accounts as $code => $account)
                            <option value="{{ $code }}">{{ $code }} — {{ $account['name'] }} ({{ ucfirst($account['group']) }})</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-sm font-semibold">Akun Kredit
                    <select wire:model="akun_kredit" class="mt-1 w-full rounded-lg border-gray-300">
                        @foreach ($accounts as $code => $account)
                            <option value="{{ $code }}">{{ $code }} — {{ $account['name'] }} ({{ ucfirst($account['group']) }})</option>
                        @endforeach
                    </select>
                    @error('akun_kredit') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
                </label>
                <label class="text-sm font-semibold md:col-span-2">Keterangan
                    <input type="text" wire:model="keterangan" maxlength="500" class="mt-1 w-full rounded-lg border-gray-300" required>
                </label>
            </div>
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" wire:model="saldo_awal" class="rounded border-gray-300">
                Tandai sebagai saldo awal
            </label>
            @error('jurnal') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
            <div class="flex justify-end"><x-filament::button type="submit">Simpan Jurnal Seimbang</x-filament::button></div>
        </form>

        <section class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
            <div class="border-b border-gray-200 p-4 font-bold">Jurnal Terbaru</div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                        <tr><th class="p-3">Tanggal</th><th class="p-3">Keterangan</th><th class="p-3">Referensi</th><th class="p-3 text-right">Debit</th><th class="p-3 text-right">Kredit</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($recentJournals as $journal)
                            <tr class="border-t border-gray-100">
                                <td class="whitespace-nowrap p-3">{{ $journal->tanggal }}</td>
                                <td class="min-w-56 p-3">{{ $journal->keterangan }} @if($journal->saldo_awal)<span class="ml-1 rounded bg-blue-100 px-2 py-0.5 text-xs text-blue-700">Saldo awal</span>@endif</td>
                                <td class="p-3 text-gray-500">{{ $journal->referensi_tipe }} · {{ $journal->referensi_id }}</td>
                                <td class="p-3 text-right">{{ $rp($journal->total_debit) }}</td>
                                <td class="p-3 text-right">{{ $rp($journal->total_kredit) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-6 text-center text-gray-500">Belum ada jurnal.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
