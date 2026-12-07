# Koordinator MK per Penawaran Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tim Kurikulum prodi dapat menunjuk koordinator MK per penawaran lewat menu baru "Set Koordinator MK", dengan salinan `mk` milik prodi bila memilih jalan sendiri.

**Architecture:** Koordinator tetap di `mk.koordinator_mk_id`, sehingga seluruh scope dan perhitungan CPMK/CPL yang ada tidak berubah. Pilihan "jalan sendiri" membuat baris `mk` salinan (kolom baru `mk.mk_induk_id`) dan mengalihkan `mk_units.mk_id` ke salinan itu; reset mengalihkannya kembali lalu menghapus salinan. Logika ada di satu service, dipanggil oleh resource Filament baru.

**Tech Stack:** Laravel, Filament v4, Pest, Spatie Permission, PHPStan, Pint.

**Spec:** `docs/superpowers/specs/2026-12-07-koordinator-mk-per-penawaran-design.md`

## Global Constraints

- Satu `mk_id` tetap berarti satu set CPMK/Sub-CPMK/asesmen; tidak ada kolom `mk_unit_id` pada tabel `cpmk`, `subcpmk`, atau `komponen_penilaian`.
- `mk.mk_induk_id`: satu kolom nullable, FK ke `mk`, `restrictOnDelete`. Tidak ada kolom baru pada `mk_units`.
- Salinan membawa `academic_unit_id` dan `kurikulum_id` dari penawaran; `nama`, `sks`, `sks_teori`, `sks_praktik`, `sks_lapangan`, `jenis` dari induk; `state` = `draft`; `is_active` = true. CPMK, pemetaan, dan asesmen kosong.
- Tindakan yang mengalihkan `mk_units.mk_id` (buat salinan, reset ke bawaan) menolak bila penawaran punya `kelas_mk`. Mengganti koordinator pada penawaran yang sudah memakai salinan tidak dibatasi.
- `mk` milik prodi penawaran sendiri (`mk.academic_unit_id` = `mk_units.academic_unit_id`): "tunjuk sendiri" hanya mengisi `mk.koordinator_mk_id`, tanpa salinan.
- Cakupan menu mengikuti `MkUnitPolicy::manage` (`AcademicUnitScope::scopedMkUnitProdiIdsFor`); pilihan dosen memakai `MkResource::koordinatorMkOptions()`.
- Setiap tindakan penunjukan dicatat dengan `activity()` dan berjalan dalam `DB::transaction`.
- Urutan reset: alihkan `mk_units.mk_id` ke induk **dulu**, baru hapus salinan (menghapus salinan lebih dulu akan menghapus penawaran lewat cascade).
- Perintah tes: `docker exec silogy-php php -d memory_limit=2G vendor/bin/pest --no-coverage <path>`. Sebelum commit terakhir tiap task: `docker exec silogy-php vendor/bin/pint --dirty` dan `docker exec silogy-php composer stan`.
- Pesan commit berbahasa Indonesia gaya repo (`feat(mk): ...`), diakhiri `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Reset salinan saat prodi yang sama sudah punya penawaran lain ke `mk` induk yang sama: bentrok unik `uq_mu_unit_mk`; harapannya ditolak dengan pesan jelas, bukan error SQL (tes di Task 2).
2. Reset/buat salinan saat penawaran punya kelas dan nilai: harapannya ditolak, tidak ada data berubah (Task 2).
3. Tim kurikulum prodi mencoba mengubah CPMK/Sub-CPMK/asesmen `mk` milik fakultas/universitas: harapannya ditolak (Task 3).
4. Menghapus `mk` induk yang masih punya salinan: harapannya ditolak oleh DB (Task 1).
5. Pengguna yang kehilangan penugasan koordinator setelah salinan dihapus: role "Koordinator Mata Kuliah" dicabut bila tak ada penugasan lain (Task 2).

---

### Task 1: Kolom `mk_induk_id` dan relasi pada model `Mk`

**Files:**
- Create: `database/migrations/2026_12_07_000001_add_mk_induk_id_to_mk_table.php`
- Modify: `app/Modules/MK/Models/Mk.php` (setelah `koordinatorMk()`, ~baris 102)
- Modify: `database/factories/MkFactory.php`
- Test: `tests/Feature/MK/MkSalinanModelTest.php`

**Interfaces:**
- Produces: `Mk::mkInduk(): BelongsTo<Mk>`, `Mk::salinans(): HasMany<Mk>`, `Mk::adalahSalinan(): bool` (true bila `mk_induk_id` terisi), `MkFactory::salinanDari(Mk $induk): static`.

- [ ] **Step 1: Tulis tes gagal** di `MkSalinanModelTest.php` (pola `beforeEach` seperti `ResetDataMkUnitTest.php`: seed unit, role, buat kurikulum prodi). Tes: `it('salinan menunjuk induknya dan adalahSalinan true')` (assert `$salinan->mkInduk->is($induk)`, `$induk->salinans` berisi salinan, `$induk->adalahSalinan()` false); `it('mk induk yang masih punya salinan tidak bisa dihapus')` (expect `fn () => DB::table('mk')->where('id', $induk->id)->delete()` toThrow `QueryException`).
- [ ] **Step 2: Jalankan, pastikan gagal** (`MkSalinanModelTest.php`): FAIL, kolom/method belum ada.
- [ ] **Step 3: Migrasi**: `Schema::table('mk')` tambah `foreignUuid('mk_induk_id')->nullable()->after('koordinator_mk_id')->constrained('mk')->restrictOnDelete()`; `down()` pakai `dropConstrainedForeignId`. Tambahkan relasi dan `adalahSalinan()` di `Mk`, serta state `salinanDari(Mk $induk)` di `MkFactory` yang mengisi `mk_induk_id` dan menyalin nama/sks/jenis dari induk.
- [ ] **Step 4: Jalankan tes**: PASS.
- [ ] **Step 5: Commit** `feat(mk): kolom mk_induk_id untuk salinan MK per penawaran`.

---

### Task 2: `PenunjukanKoordinatorMkService`

**Files:**
- Create: `app/Modules/MK/Services/PenunjukanKoordinatorMkService.php`
- Create: `app/Modules/MK/Exceptions/PenunjukanKoordinatorDitolak.php`
- Test: `tests/Feature/MK/PenunjukanKoordinatorMkServiceTest.php`

**Interfaces:**
- Consumes: `Mk::adalahSalinan()`, `Mk::salinans()` (Task 1); `MkUnitResetService::adaData(MkUnit): bool` dan `ringkasan(MkUnit): array`.
- Produces:
  - `tunjukSendiri(MkUnit $mkUnit, string $koordinatorId): Mk` — mengembalikan `mk` yang kini dipakai penawaran.
  - `pakaiBawaan(MkUnit $mkUnit): void` — bila penawaran memakai salinan, mengalihkan kembali ke induk dan menghapus salinan; bila sudah bawaan, tidak melakukan apa-apa. Ini juga yang dipanggil UI "Reset ke bawaan" (efeknya identik).
  - `PenunjukanKoordinatorDitolak extends \DomainException`, dengan factory statis `adaKelas(MkUnit)` dan `bentrokPenawaranInduk(MkUnit)`.

- [ ] **Step 1: Tulis tes gagal** (fixture: prodi, kurikulum prodi, `mk` induk milik unit fakultas atau universitas dengan `koordinator_mk_id` = dosen A, `mkUnit` prodi menunjuk induk, dosen B). Tes, dengan assertion eksplisit:
  - `tunjuk sendiri membuat salinan dan mengalihkan penawaran`: setelah `tunjukSendiri($mkUnit, $dosenB->id)`, `$mkUnit->fresh()->mk_id` ≠ induk; salinan punya `mk_induk_id` = induk, `koordinator_mk_id` = B, `academic_unit_id` = prodi, `kurikulum_id` = kurikulum penawaran, `state` = `draft`, nama/sks/jenis sama dengan induk, tanpa CPMK; induk tidak berubah (koordinator tetap A, CPMK induk utuh).
  - `tunjuk sendiri pada penawaran yang sudah memakai salinan hanya mengganti koordinator`: jumlah `mk` tidak bertambah, `mk_id` penawaran tetap, koordinator salinan = C; berhasil walau penawaran punya kelas.
  - `tunjuk sendiri pada mk milik prodi sendiri tidak membuat salinan`: `mk.academic_unit_id` = prodi; hanya `koordinator_mk_id` berubah, `mk_id` penawaran sama.
  - `pakaiBawaan mengembalikan penawaran ke induk dan menghapus salinan beserta CPMK-nya`: setelah memberi salinan satu `Cpmk`, `Mk::find($salinan->id)` null, `Cpmk` itu hilang, `mk_id` penawaran = induk, penawaran masih ada.
  - `pakaiBawaan pada penawaran bawaan tidak mengubah apa pun`.
  - `membuat salinan dan reset ditolak bila penawaran punya kelas`: `expect(...)->toThrow(PenunjukanKoordinatorDitolak::class)` dan `mk_id` tidak berubah.
  - `reset ditolak bila prodi sudah punya penawaran lain ke mk induk yang sama` (Review Focus 1): `toThrow(PenunjukanKoordinatorDitolak::class)`, salinan masih ada.
  - `role Koordinator Mata Kuliah dicabut dari koordinator salinan setelah reset bila tak ada penugasan lain` dan tetap ada bila ia masih koordinator `mk` lain (Review Focus 5).
  - `setiap tindakan tercatat di activity_log` (cek `Activity::latest()` untuk deskripsi `tunjuk koordinator MK sendiri` dan `kembali ke koordinator MK bawaan`).
- [ ] **Step 2: Jalankan**: FAIL, class tidak ada.
- [ ] **Step 3: Implementasi** service dengan `DB::transaction`. Guard kelas memakai `MkUnitResetService::adaData`, hanya pada cabang yang mengalihkan `mk_id`. Guard bentrok sebelum mengalihkan ke induk: `MkUnit::where('academic_unit_id', $mkUnit->academic_unit_id)->where('mk_id', $induk->id)->where('id', '!=', $mkUnit->id)->exists()`. Urutan reset: update `mk_units.mk_id`, baru `$salinan->delete()` (observer `MkObserver::deleted` mencabut role lewat `KoordinatorMkRoleSync`). Log dengan `activity()->performedOn($mkUnit)->causedBy(auth()->user())->withProperties([...])`.
- [ ] **Step 4: Jalankan tes**: semua PASS.
- [ ] **Step 5: Commit** `feat(mk): layanan penunjukan koordinator MK per penawaran dengan salinan MK`.

---

### Task 3: Set CPMK bersama hanya bisa diubah pemilik dan koordinatornya

**Files:**
- Test: `tests/Feature/MK/SetBersamaAksesTest.php`
- Modify (hanya bila tes gagal): `app/Modules/MK/Filament/Support/Concerns/HasKoordinatorMkScope.php`, `app/Modules/MK/Policies/CpmkPolicy.php`, `SubcpmkPolicy.php`, `app/Modules/Penilaian/Policies/KomponenPenilaianPolicy.php`

**Interfaces:**
- Consumes: salinan dan penawaran dari Task 2 (`tunjukSendiri`).

- [ ] **Step 1: Tulis tes** (Review Focus 3), memakai `app(CpmkPolicy::class)->update($user, $cpmk)`, `SubcpmkPolicy::update`, `KomponenPenilaianPolicy::update` dengan fixture: `mk` induk milik unit fakultas atau universitas dengan satu Cpmk, Subcpmk, KomponenPenilaian; dua penawaran prodi (P1 bawaan, P2 setelah `tunjukSendiri` ke dosen B).
  - `tim kurikulum prodi tidak boleh mengubah CPMK/Sub-CPMK/asesmen mk milik fakultas` → ketiga policy `false` untuk `timkur`.
  - `koordinator induk boleh mengubah set bersama` → `true`.
  - `koordinator salinan boleh mengubah set salinan dan tidak boleh mengubah set induk`.
  - `tim kurikulum fakultas pemilik mk boleh` → sesuai perilaku sekarang (tes ini mengunci perilaku, jangan ubah kode demi tes ini).
- [ ] **Step 2: Jalankan**. Bila semua PASS, tidak ada kode produk diubah; commit tes saja. Bila ada yang gagal, perbaiki hanya jalur yang gagal (scope Admin pada `scopedKoordinatorMkIds` memakai `managedUnitIdsFor`) dengan aturan: yang boleh mengubah sebuah `mk` adalah koordinatornya, Super Admin, dan admin atau tim kurikulum unit pemilik `mk` (atau induk unitnya).
- [ ] **Step 3: Jalankan** `tests/Feature/MK` dan `tests/Unit/Modules/MK` untuk memastikan tidak ada regresi.
- [ ] **Step 4: Commit** `test(mk): kunci akses set CPMK bersama dan salinan`.

---

### Task 4: Menu "Set Koordinator MK"

**Files:**
- Create: `app/Modules/MK/Filament/Resources/SetKoordinatorMkResource.php`
- Create: `app/Modules/MK/Filament/Resources/SetKoordinatorMkResource/Pages/ListSetKoordinatorMks.php`
- Create: `app/Modules/MK/Policies/SetKoordinatorMkPolicy.php`
- Modify: `app/Providers/AppServiceProvider.php` (daftarkan `Gate::policy`; lihat baris 140 sebagai pola)
- Modify: `tests/Feature/Auth/SuperAdminMenuScopeTest.php` (tambahkan resource ke daftar yang ditolak untuk Super Admin)
- Modify: `docs/user-manual/` (satu bagian singkat; cari berkas tentang Penawaran MK)
- Test: `tests/Feature/MK/SetKoordinatorMkResourceTest.php`

**Interfaces:**
- Consumes: `PenunjukanKoordinatorMkService::tunjukSendiri`, `::pakaiBawaan`, `PenunjukanKoordinatorDitolak`, `MkUnitResetService::ringkasan/reset`, `MkResource::koordinatorMkOptions(): array`, `MkUnitPolicy::manage`.
- Produces: `SetKoordinatorMkResource` (model `MkUnit`, slug `set-koordinator-mk`, `canAccess()` mengikuti `MkUnitPolicy::viewAny` dan menolak Koordinator-MK-only, `shouldRegisterNavigation()` menolak Super Admin lewat `DelegasiMenu::sembunyikanDariSuperAdmin()`; grup navigasi sama dengan `MkUnitResource`, urutan `NavigationSortPeran::resolve('set-koordinator-mk', 7)` tepat setelah Penawaran MK).

- [ ] **Step 1: Tulis tes gagal** (Livewire memakai pola `ListMkUnits` di `ResetDataMkUnitTest.php`; login sebagai `timkur`):
  - `menu hanya memuat penawaran prodi dalam jangkauan timkur` (penawaran prodi lain tidak muncul).
  - `tabel menampilkan MK, kode, koordinator, dan status bawaan atau disalin` (assertTableColumnStateSet untuk dua baris).
  - `aksi tunjuk koordinator sendiri membuat salinan` (`callTableAction('tunjukSendiri', $mkUnit, ['koordinator_mk_id' => $dosenB->id])`, assert `mk_id` berubah dan notifikasi sukses).
  - `aksi tunjuk sendiri ditolak dengan notifikasi bila ada kelas` (assertNotified, `mk_id` tetap).
  - `aksi pakai bawaan hanya terlihat pada penawaran yang memakai salinan` (`assertTableActionVisible`/`Hidden`).
  - `modal konfirmasi menyebut pemetaan CPL-MK dan capaian CPL akan kosong` (assert deskripsi modal berisi frasa `pemetaan CPL-MK`).
  - `Super Admin dan Koordinator-MK-only tidak bisa mengakses` (`canAccess()` false).
- [ ] **Step 2: Jalankan**: FAIL.
- [ ] **Step 3: Implementasi** resource read-only (tanpa create/edit/delete; `SetKoordinatorMkPolicy` hanya `viewAny` dan `view` yang mendelegasikan ke `MkUnitPolicy::manage`, sisanya `false`). Query: `MkUnitResource::getEloquentQuery()` logic yang sama (`scopeEloquentByTimKurikulumUnitIds` via `HasTimKurikulumUnitScope`) dengan `with(['mk.koordinatorMk','mk.mkInduk','academicUnit'])`. Aksi tabel: `tunjukSendiri` (form `Select koordinator_mk_id` dari `koordinatorMkOptions()`, modal berdeskripsi peringatan; bila `ringkasan` menunjukkan ada kelas, deskripsi menyebut jumlahnya dan tombol "Reset data kelas dulu" memanggil `MkUnitResetService::reset` sebelum menjalankan layanan), dan `pakaiBawaan` (hanya terlihat bila `$record->mk->adalahSalinan()`, dengan konfirmasi serupa). Tangkap `PenunjukanKoordinatorDitolak` menjadi `Notification::make()->danger()`.
- [ ] **Step 4: Jalankan** tes baru, `SuperAdminMenuScopeTest`, dan `MkPipelineNavTest`: PASS.
- [ ] **Step 5: Commit** `feat(mk): menu Set Koordinator MK setelah Penawaran MK`.

---

### Task 5: `MkResource` menandai salinan dan mengunci kolom koordinator salinan

**Files:**
- Modify: `app/Modules/MK/Filament/Resources/MkResource.php` (form `Select::make('koordinator_mk_id')` ~baris 168, `SelectColumn::make('koordinator_mk_id')` ~baris 286, dan kolom daftar)
- Test: `tests/Feature/MK/MkResourceSalinanTest.php`

**Interfaces:**
- Consumes: `Mk::adalahSalinan()`, `Mk::mkInduk`.

- [ ] **Step 1: Tulis tes gagal**: `kolom koordinator inline tidak bisa diubah untuk salinan` (`ListMks` dengan `assertTableColumnStateSet`/`->disabled`; ubah lewat `Select` form edit juga `disabled`); `salinan menampilkan keterangan "Disalin dari <nama induk>"` (assertSee); `koordinator mk biasa tetap bisa diubah` (regresi, sudah ada di `ListMksKoordinatorInlineTest.php`, jalankan ulang).
- [ ] **Step 2: Jalankan**: FAIL.
- [ ] **Step 3: Implementasi**: `->disabled(fn (?Mk $record): bool => $record?->adalahSalinan() ?? false)` pada kedua field koordinator, helper text mengarahkan ke menu "Set Koordinator MK"; tambahkan `TextColumn` toggleable `mkInduk.nama` berlabel "Disalin dari" yang hanya berisi bila salinan.
- [ ] **Step 4: Jalankan** tes baru dan `tests/Feature/MK/ListMksKoordinatorInlineTest.php`: PASS.
- [ ] **Step 5: Commit** `feat(mk): tandai salinan MK dan kunci koordinatornya di daftar MK`.

---

### Task 6: Panduan simulasi menghitung koordinator dari penawaran

**Files:**
- Modify: `app/Modules/Simulasi/Support/SyaratHulu.php` (`mkTanpaKoordinator`, ~baris 257)
- Test: `tests/Feature/Simulasi/SyaratHuluTest.php`

**Interfaces:**
- Consumes: `MkUnit::mk()`.

- [ ] **Step 1: Tulis tes gagal**: `penawaran yang mk-nya tanpa koordinator dihitung, penawaran bermk salinan berkoordinator tidak dihitung` (dua penawaran: satu ke `mk` tanpa koordinator, satu ke salinan berkoordinator; assert butir berjudul `1 mata kuliah belum punya Koordinator MK` dan teks langkah menyebut `Set Koordinator MK`). Jumlah dihitung dari penawaran aktif yang `mk`-nya (induk atau salinan) tanpa koordinator, bukan dari seluruh `mk`.
- [ ] **Step 2: Jalankan**: FAIL.
- [ ] **Step 3: Implementasi** `mkTanpaKoordinator()` dengan `MkUnit::query()->where('is_active', true)->whereHas('mk', fn ($q) => $q->whereNull('koordinator_mk_id'))->count()`, dan ubah langkah "Edit mata kuliah → isi Koordinator MK." menjadi merujuk menu Set Koordinator MK. Periksa tes lain yang membaca teks ini (`grep -rn "belum punya Koordinator" tests`).
- [ ] **Step 4: Jalankan** `tests/Feature/Simulasi` penuh: PASS.
- [ ] **Step 5: Commit** `feat(simulasi): hitung MK tanpa koordinator dari penawaran`.

---

### Task 7: Verifikasi akhir

- [ ] **Step 1:** `docker exec silogy-php php -d memory_limit=2G vendor/bin/pest --no-coverage` untuk suite penuh. Expected: seluruh tes PASS.
- [ ] **Step 2:** `docker exec silogy-php composer stan` dan `docker exec silogy-php vendor/bin/pint --test`. Expected: tanpa galat baru.
- [ ] **Step 3:** Jalankan migrasi pada salinan data dev (`docker exec -e HOME=/tmp -e XDG_CONFIG_HOME=/tmp silogy-php php artisan migrate`) dan buka `http://localhost:8017` sebagai `timkur`: menu "Set Koordinator MK" muncul tepat di bawah "Penawaran MK"; tunjuk koordinator sendiri pada satu penawaran MK fakultas/universitas, lalu reset. Catat hasilnya; jangan klaim selesai tanpa ini.
- [ ] **Step 4: Commit** perbaikan yang muncul, bila ada.
