# Koordinator MK per penawaran: menu "Set Koordinator MK" + salinan MK

Tanggal: 2026-12-07. Status: menunggu persetujuan.

## Maksud dan alasan

Koordinator MK sekarang ditetapkan pada tabel `mk` (kolom
`mk.koordinator_mk_id`, lewat form dan kolom inline `MkResource`). Role
"Koordinator Mata Kuliah" baru melihat sebuah MK setelah kolom itu terisi, dan
tanpa itu langkah CPMK, Sub-CPMK, dan asesmen tidak bisa dimulai.

Untuk MK milik universitas atau fakultas, `mk` dibuat sekali oleh tim kurikulum
tingkat itu, sedangkan tiap prodi mengambilnya lewat adaptasi yang hanya membuat
baris `mk_units` (penawaran, ber-kode, per prodi). Akibatnya prodi tidak bisa
mulai bekerja pada MK universitas atau fakultas selama tim di atasnya belum
menunjuk koordinator. Prodi harus bisa menunjuk koordinator sendiri segera
setelah MK ditawarkan.

## Perilaku yang diinginkan (keputusan pemilik)

1. **Delegasi dari universitas/fakultas tetap ada.** Tim kurikulum pemilik `mk`
   tetap bisa menunjuk koordinator di level `mk`. Itu koordinator bawaan.
2. **Menu baru "Set Koordinator MK"** (role Tim Kurikulum), diletakkan setelah
   Penawaran MK. Hanya MK yang sudah pernah ditawarkan (punya baris `mk_units`)
   yang muncul. Satu penawaran mendapat satu koordinator.
3. **Dua pilihan per penawaran:**
   - **Pakai koordinator bawaan.** Penawaran memakai `mk` induk dan koordinator
     induk. Prodi **tidak boleh** mengubah CPMK, Sub-CPMK, atau asesmen bersama
     itu; ia hanya membaca.
   - **Tunjuk koordinator sendiri.** Sistem membuat salinan `mk` milik prodi,
     dengan CPMK, Sub-CPMK, pemetaan, dan asesmen **kosong**, lalu mengalihkan
     penawaran ke salinan itu. Koordinator pilihan prodi menjadi koordinator
     salinan dan menyusun ulang CPMK hingga penilaian.
4. **Reset ke bawaan** dimungkinkan: penawaran dialihkan kembali ke `mk` induk
   dan salinan dihapus beserta seluruh isinya.

## Tujuan, bukan-tujuan, anti-tujuan

Tujuan: prodi bisa menunjuk koordinator untuk MK universitas/fakultas tanpa
menunggu tim di atasnya; set CPMK bersama tidak bisa dirusak prodi lain; satu
`mk_id` tetap berarti satu set CPMK.

Bukan-tujuan: salinan menyalin isi CPMK dari induk (salinan sengaja kosong);
sinkronisasi otomatis isi CPMK antara induk dan salinan; mengubah cara capaian
CPL dihitung; penunjukan koordinator per kelas (kolom `kelas_mk.koordinator_mk_id`
tidak berubah semantiknya).

Anti-tujuan (gagal walau tampak berfungsi): prodi pemakai koordinator bawaan
masih bisa mengubah set bersama; reset atau pengalihan menghapus nilai atau
kelas tanpa pemberitahuan; reset salinan menyentuh data prodi lain; MK induk
terhapus atau berubah akibat tindakan prodi.

## Kendala di sistem yang sebenarnya

- `cpmk`, `subcpmk` (lewat `mk_cpmk`), dan `komponen_penilaian` terikat ke
  `mk_id` dengan cascade. Kelas, nilai, dan hasil kalkulasi terikat ke
  `kelas_mk.mk_unit_id`. Tabel `mk` tidak punya kolom kode; kode ada di
  `mk_units` (unik per prodi).
- `mk_units` unik pada (`academic_unit_id`, `mk_id`) dan (`academic_unit_id`,
  `kode`), serta memuat `kurikulum_id`. `mk` juga memuat `kurikulum_id` dan
  `academic_unit_id`.
- `MkObserver` menyinkronkan role "Koordinator Mata Kuliah" mengikuti
  `mk.koordinator_mk_id`. Salinan `mk` baru otomatis ikut tersinkron.
- `HasKoordinatorMkScope`, `PenawaranMkScope`, dan `MkUnitPolicy` memakai
  `mk.koordinator_mk_id`; karena koordinator tetap di `mk`, scope ini tidak
  berubah. Penawaran yang dialihkan ke salinan otomatis tercakup.
- `MkUnitResetService` sudah menghapus kelas dan nilai satu penawaran serta
  menghitung ulang agregat CPL; dipakai ulang sebelum pengalihan.
- Pemetaan CPL-MK (`cpl_mk`) terikat ke `mk_id` dan kurikulum; salinan mulai
  tanpa pemetaan, sehingga perlu disusun ulang (fitur "pemetaan saat buat" yang
  sudah ada dapat dipakai).
- `SyaratHulu::mkTanpaKoordinator()` menghitung `mk` tanpa koordinator; aturan
  "belum punya koordinator" kini harus melihat penawaran, bukan hanya `mk`.
- Penawaran yang sudah punya kelas atau nilai tidak boleh dialihkan diam-diam:
  nilai bertaut ke Sub-CPMK milik `mk` lama.

## Pendekatan yang dipertimbangkan

- **A. Kolom `mk_unit_id` boleh kosong** pada CPMK, Sub-CPMK, dan asesmen
  (kosong = set bersama). Model paling bersih, tetapi semua scope, policy, dan
  perhitungan CPL harus memilih set yang benar, dan reset harus memisahkan baris
  bersama dari baris penawaran. Risiko salah hitung tinggi. Kira-kira 3 sampai
  5 minggu.
- **B. Salin `mk` saat prodi memilih jalan sendiri** (dipilih pemilik). Aturan
  "satu `mk_id` satu set CPMK" tetap, scope dan perhitungan tidak dibongkar, dan
  reset cukup mengalihkan penawaran kembali lalu menghapus salinan lewat cascade
  yang sudah ada. Kekurangan: metadata (nama, SKS, jenis) salinan tidak ikut
  berubah bila induk diedit, dan daftar MK bertambah satu baris per prodi yang
  memilih jalan sendiri. Kira-kira 1,5 sampai 2,5 minggu.

Dipilih B karena risikonya lebih rendah dan reset-nya paling sederhana.

## Rancangan

**Data.** Tambah satu kolom nullable pada `mk`: `mk_induk_id` (FK ke `mk`,
`restrictOnDelete`). Terisi berarti `mk` itu salinan dan menunjuk asalnya. Tidak
ada kolom baru pada `mk_units`. `mk` induk yang masih punya salinan tidak bisa
dihapus. Salinan membawa `academic_unit_id` = prodi penawaran,
`kurikulum_id` = kurikulum penawaran, dan nama, SKS, serta jenis disalin dari
induk saat dibuat. `state` salinan mengikuti `draft` seperti MK baru.

**Layanan `PenunjukanKoordinatorMkService`** (satu transaksi per tindakan):
- `pakaiBawaan(MkUnit)`: bila penawaran sedang memakai salinan, lakukan reset ke
  bawaan (di bawah); bila sudah bawaan, tidak melakukan apa-apa.
- `tunjukSendiri(MkUnit, User)`: bila penawaran masih memakai `mk` induk, buat
  salinan, alihkan `mk_units.mk_id`, isi `koordinator_mk_id` salinan. Bila sudah
  memakai salinan, hanya mengganti koordinator salinan.
- `resetKeBawaan(MkUnit)`: hanya untuk penawaran yang memakai salinan; alihkan
  `mk_units.mk_id` ke induk, hapus salinan.
- Bila penawaran punya kelas, tindakan yang **mengalihkan `mk_units.mk_id`**
  (membuat salinan, reset ke bawaan, pakai bawaan dari salinan) menolak sampai
  data kelas dan nilai direset lewat `MkUnitResetService::reset()`. Mengganti
  koordinator pada penawaran yang sudah memakai salinan tidak mengalihkan apa
  pun, jadi boleh kapan saja. Antarmuka menawarkan reset
  itu dengan ringkasan jumlah kelas, mahasiswa, dan nilai, dan menghitung ulang
  agregat CPL setelahnya.
- Semua tindakan dicatat ke log aktivitas.

**Antarmuka.** Resource baru "Set Koordinator MK" di bawah Penawaran MK, hanya
untuk role Tim Kurikulum. Daftarnya berisi penawaran prodi dengan kolom MK,
kode, koordinator saat ini, dan status ("bawaan" atau "disalin dari ...").
Tindakan per baris: "Pakai koordinator bawaan", "Tunjuk koordinator sendiri"
(pilih dosen), dan "Reset ke bawaan". Kolom koordinator di `MkResource` tetap
untuk koordinator bawaan dan hanya muncul untuk `mk` yang bukan salinan.

**Pembatasan set bersama.** Yang boleh mengubah CPMK, Sub-CPMK, dan asesmen
sebuah `mk` hanya koordinator `mk` itu, Super Admin, dan admin atau tim
kurikulum unit pemilik `mk` (`mk.academic_unit_id`). Prodi pemakai koordinator
bawaan tidak termasuk, kecuali bila akun koordinator induk kebetulan dosen
prodi itu; itu konsekuensi wajar dari penunjukan. Pembangun memeriksa
`CpmkPolicy`, `SubcpmkPolicy`, `KomponenPenilaianPolicy`, dan jalur Admin unit
di `HasKoordinatorMkScope` agar aturan ini berlaku, dan menambah tes bahwa
tim kurikulum prodi tidak bisa mengubah set bersama milik fakultas atau
universitas.

**Cakupan menu.** Tim Kurikulum hanya melihat dan bertindak pada penawaran
prodi dalam jangkauannya, sama dengan `MkUnitPolicy::manage`
(`AcademicUnitScope::scopedMkUnitProdiIdsFor`). Pilihan dosen memakai daftar
yang sama dengan `MkResource::koordinatorMkOptions()`. Bila `mk` penawaran
sudah milik prodi itu sendiri (`mk.academic_unit_id` = prodi penawaran),
"Tunjuk koordinator sendiri" hanya mengisi `mk.koordinator_mk_id` tanpa salinan.

**Peringatan sebelum menyalin.** Sebelum membuat salinan atau reset, modal
konfirmasi menyebut bahwa pemetaan CPL-MK dan capaian CPL penawaran itu kosong
sampai disusun ulang, dan agregat CPL prodi dihitung ulang setelahnya. Salinan
tidak punya gerbang status yang menghambat pembukaan kelas atau input nilai;
pembangun memastikannya dengan tes.

**Dashboard simulasi.** `mkTanpaKoordinator()` dihitung ulang dari penawaran:
penawaran yang `mk`-nya (induk atau salinan) tidak punya koordinator.

## Yang diserahkan ke pembangun

- Nama kolom, nama migrasi, dan letak menu di navigasi.
- Cara sinkronisasi metadata salinan (tombol manual atau tidak sama sekali),
  dengan catatan "disalin dari ..." wajib tampil.
- Perlakuan salinan di daftar MK, impor massal, dan ekspor penawaran.
- Bentuk tes (target: tes fitur untuk tiga tindakan layanan, penolakan saat ada
  kelas, tidak tersentuhnya set bersama, dan hak akses menu baru).

## Keputusan yang saya ambil sendiri (belum disetujui pemilik)

- Salinan membawa nama, SKS, dan jenis dari induk, bukan membuat isian baru.
- Hanya satu salinan per penawaran; berganti koordinator pada salinan tidak
  membuat salinan baru.
- Reset ke bawaan menghapus salinan beserta CPMK dan asesmennya tanpa opsi
  menyimpan.
- `mk_induk_id` memakai `restrictOnDelete`, jadi `mk` induk yang punya salinan
  tidak bisa dihapus.
- Mengganti koordinator pada salinan tidak dibatasi keberadaan kelas; hanya
  pengalihan `mk_id` yang dibatasi.
- Untuk `mk` milik prodi sendiri, menu hanya mengisi koordinator, tanpa salinan.
- Koordinator induk yang kebetulan dosen prodi pemakai tetap boleh mengubah set
  bersama, karena ia penyusunnya.
