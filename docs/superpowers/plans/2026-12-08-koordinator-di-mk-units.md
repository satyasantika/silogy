# Koordinator MK di /mk-units Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:executing-plans (dipilih pemilik: native). Checkbox untuk pelacakan.

**Goal:** Penunjukan koordinator MK pindah dari menu terpisah ke kolom "Mata kuliah" di `/mk-units`, berupa baris status + akordeon pilihan.

**Architecture:** `ListMkUnits` menyimpan id penawaran yang terbuka dan memanggil `PenunjukanKoordinatorMkService` (tak berubah). Sel kolom dirender partial blade. Konfirmasi pembuatan salinan lewat aksi halaman Filament.

**Tech Stack:** Laravel, Filament v4, Livewire, Pest.

**Spec:** `docs/superpowers/specs/2026-12-08-koordinator-di-mk-units-design.md`

## Global Constraints
- Layanan `PenunjukanKoordinatorMkService`, `PenunjukanKoordinatorDitolak`, dan model tidak diubah.
- Tanpa warna inline di blade; pakai `silogy-teks-redup`, `silogy-aksen-biru`, `silogy-teks-galat`, `silogy-isian`.
- Otorisasi: setiap tindakan memeriksa `MkUnitPolicy::manage` di sisi server.
- Tes: `docker exec silogy-php php -d memory_limit=2G vendor/bin/pest --no-coverage <path>`; sebelum commit: `vendor/bin/pint --dirty` dan `composer stan`.
- Commit berbahasa Indonesia, akhiri `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.

## Review Focus
1. Pilihan pertama pada MK induk tanpa konfirmasi tidak boleh menyimpan (tes: belum ada salinan sebelum konfirmasi).
2. Pengguna tanpa hak `manage` memanggil method halaman langsung: 403, tanpa perubahan.
3. Penawaran bernilai/berkelas: pilihan yang butuh pengalihan ditolak dengan notifikasi, data utuh.

### Task 1: Baris koordinator + akordeon di ListMkUnits
**Files:**
- Create: `resources/views/filament/modules/mk/partials/mk-unit-koordinator.blade.php`
- Modify: `app/Modules/MK/Filament/Resources/MkUnitResource.php` (kolom `mk.nama` → `ViewColumn`; eager load `mk.koordinatorMk`, `mk.mkInduk`; `mk_id` pada form di-`disabled` bila `$record` ada)
- Modify: `app/Modules/MK/Filament/Resources/MkUnitResource/Pages/ListMkUnits.php`
- Test: `tests/Feature/MK/ListMkUnitsKoordinatorTest.php`

**Interfaces:**
- Consumes: `PenunjukanKoordinatorMkService::{tunjukSendiri(MkUnit,string):Mk, pakaiBawaan(MkUnit):void, akanMembuatSalinan(MkUnit):bool}`, `MkUnitResetService::{adaData,ringkasan,reset}`, `MkResource::koordinatorMkOptions()`.
- Produces di `ListMkUnits`: `public ?string $koordinatorTerbukaId`; `toggleKoordinator(string $mkUnitId): void`; `pilihKoordinator(string $mkUnitId, string $nilai): void` (`$nilai` = id dosen atau `'bawaan'`); `konfirmasiSalinanAction(): Action` (argumen `mkUnitId`, `koordinatorId`); `resetDataKelasAction(): Action` (argumen `mkUnitId`).

- [ ] **Step 1: Tes gagal** di `ListMkUnitsKoordinatorTest.php` (fixture dari `SetKoordinatorMkResourceTest`: timkur, prodi, induk fakultas, penawaran): 
  - `baris koordinator menulis nama berteks biru dan belum ada berteks merah` (`assertSeeHtml('silogy-aksen-biru')` dan `'Koordinator: belum ada'` + `'silogy-teks-galat'`).
  - `segitiga membuka akordeon berisi pilihan dosen` (`call('toggleKoordinator', id)` → `assertSet('koordinatorTerbukaId', id)`, `assertSee('Koordinator bawaan')`; panggil lagi → null).
  - `pilihan pertama pada MK induk meminta konfirmasi dan belum menyimpan` (`call('pilihKoordinator', id, dosenB)` → `assertActionMounted('konfirmasiSalinan')`; `mk_id` penawaran tetap induk). Lalu `callAction('konfirmasiSalinan', arguments)` → salinan dibuat.
  - `mengganti koordinator pada salinan langsung tersimpan tanpa konfirmasi`, dan pada MK milik prodi sendiri juga.
  - `pilihan bawaan mengembalikan penawaran ke induk` (nilai `'bawaan'`).
  - `penawaran berkelas menolak pengalihan dengan notifikasi` (`assertNotified`, `mk_id` tetap).
  - `tanpa hak manage ditolak`: login sebagai `korma`, `call('pilihKoordinator', …)` → `assertForbidden`/tak ada perubahan.
  - `resetDataKelas` menghapus kelas setelah konfirmasi; terlihat hanya bila ada kelas.
  - `field mk_id pada edit penawaran terkunci` (`EditMkUnit` → `assertFormFieldIsDisabled('mk_id')`).
- [ ] **Step 2: Jalankan, pastikan gagal** (method/kolom belum ada).
- [ ] **Step 3: Implementasi.** Blade: teks redup `Koordinator: …`, tombol ▸/▾ `wire:click="toggleKoordinator('{{ $id }}')"`, akordeon (hanya saat terbuka) memuat `<select class="silogy-isian" wire:change="pilihKoordinator('{{ $id }}', $event.target.value)">` dengan opsi pertama `bawaan` bila `mk` milik unit lain atau salinan; tombol "Reset data kelas" bila `adaData`. `pilihKoordinator`: cek `MkUnitPolicy::manage` (403), nilai `bawaan` → `pakaiBawaan`, dosen + `akanMembuatSalinan` → `mountAction('konfirmasiSalinan', [...])`, selain itu `tunjukSendiri`; tangkap `PenunjukanKoordinatorDitolak` → notifikasi danger.
- [ ] **Step 4: Jalankan tes** → PASS; `pint`, `stan`.
- [ ] **Step 5: Commit** `feat(mk): koordinator MK diatur lewat akordeon di kolom mata kuliah /mk-units`.

### Task 2: Hapus menu terpisah dan rapikan rujukan
**Files:**
- Delete: `app/Modules/MK/Filament/Resources/SetKoordinatorMkResource.php`, `.../SetKoordinatorMkResource/Pages/ListSetKoordinatorMks.php`, `tests/Feature/MK/SetKoordinatorMkResourceTest.php`
- Modify: `tests/Feature/Auth/SuperAdminMenuScopeTest.php` (hapus entri), `app/Modules/Simulasi/Support/SyaratHulu.php` (langkah → "Buka Penawaran MK → ▸ pada kolom Mata kuliah"), `tests/Feature/Simulasi/SyaratHuluTest.php` (assert teks baru), `app/Modules/MK/Filament/Resources/MkResource.php` (helper text), `docs/user-manual/03-tim-kurikulum.md`

- [ ] **Step 1: Ubah tes SyaratHulu** agar mengharapkan `Penawaran MK` pada langkah → jalankan, gagal.
- [ ] **Step 2: Hapus berkas, perbaiki teks/dokumen/entri tes.**
- [ ] **Step 3: Jalankan** `tests/Feature/Simulasi`, `tests/Feature/Auth/SuperAdminMenuScopeTest.php`, `tests/Feature/MK` → semua PASS; `grep -rn SetKoordinatorMkResource app tests` kosong.
- [ ] **Step 4: Commit** `refactor(mk): hapus menu Set Koordinator MK, penunjukan pindah ke Penawaran MK`.

### Task 3: Verifikasi akhir
- [ ] Suite penuh `vendor/bin/pest --no-coverage` (± 13 menit, latar belakang); `composer stan`; `pint --test`.
- [ ] Laporkan jujur bila uji browser tidak dilakukan.
