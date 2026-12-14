<?php

namespace App\Modules\Kurikulum\Filament\Pages;

use App\Modules\Kalender\Support\SemesterTerpilih;
use App\Modules\Kurikulum\Filament\Pages\Concerns\InteraksiMatrixPage;
use App\Modules\MK\Models\Mk;
use App\Modules\MK\Services\PemantauanMkService;
use App\Modules\MK\Services\ResetIsianMkSemesterService;
use App\Support\Filament\NavigationGroupPeran;
use App\Support\Filament\NavigationSortPeran;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Daftar MK yang isian CPMK → asesmennya belum lengkap pada satu semester.
 *
 * Secara bawaan hanya MK yang punya kelas pada semester itu (yang memang
 * dijalankan), supaya MK pilihan yang tidak dibuka tidak tampil sebagai
 * kekurangan. Sakelar "Tampilkan semua MK" melonggarkannya ke seluruh MK
 * kurikulum.
 */
class KelengkapanIsianMk extends Page implements HasActions, HasTable
{
    use InteractsWithActions;
    use InteractsWithTable;
    use InteraksiMatrixPage;

    protected string $view = 'filament.modules.kurikulum.pages.kelengkapan-isian-mk';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return NavigationGroupPeran::resolve('Mata Kuliah');
    }

    public static function getNavigationSort(): ?int
    {
        return NavigationSortPeran::resolve('kelengkapan-isian-mk', 54);
    }

    protected static ?string $navigationLabel = 'Kelengkapan Isian MK';

    protected static ?string $title = 'Kelengkapan isian MK per semester';

    protected static ?string $slug = 'mata-kuliah/kelengkapan-isian';

    public function getSubheading(): ?string
    {
        return 'MK yang CPMK, Sub-CPMK, atau asesmennya belum lengkap pada semester terpilih, beserta status penarikan kelas dan penilaian dosen. '
            .'Bawaannya hanya MK yang kelasnya sudah ditarik; aktifkan "Sertakan MK yang kelasnya belum ditarik" untuk melihat sisanya.';
    }

    public function semesterId(): ?string
    {
        $dipilih = $this->tableFilters['semester']['value'] ?? null;

        return filled($dipilih) ? (string) $dipilih : SemesterTerpilih::defaultId();
    }

    /**
     * @return Builder<Mk>
     */
    protected function mkQuery(): Builder
    {
        $kurikulum = $this->getKurikulum();

        if ($kurikulum === null) {
            return Mk::query()->whereRaw('1 = 0');
        }

        return Mk::query()
            ->with(['koordinatorMk'])
            ->where(fn (Builder $cakupan): Builder => $cakupan
                ->where(fn (Builder $milik): Builder => $milik
                    ->where('kurikulum_id', $kurikulum->id)
                    ->whereNull('mk_induk_id'))
                ->orWhere(fn (Builder $salinan): Builder => $salinan
                    ->whereNotNull('mk_induk_id')
                    ->whereHas('mkUnits', fn (Builder $penawaran): Builder => $penawaran
                        ->where('kurikulum_id', $kurikulum->id))));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->mkQuery())
            ->defaultSort('nama')
            ->modifyQueryUsing(function (Builder $query): Builder {
                $semesterId = $this->semesterId();

                if ($semesterId === null) {
                    return $query->whereRaw('1 = 0');
                }

                $semua = (bool) ($this->tableFilters['semua_mk']['isActive'] ?? false);

                if (! $semua) {
                    $query->whereHas('mkUnits.kelasMks', fn (Builder $kelas): Builder => $kelas->where('semester_id', $semesterId));
                }

                if (! (bool) ($this->tableFilters['semua_status']['isActive'] ?? false)) {
                    /** @var Collection<int, Mk> $kandidat */
                    $kandidat = (clone $query)->get();

                    $query->whereKey(
                        $kandidat->filter(fn (Mk $mk): bool => $this->kendala($mk) !== null)->modelKeys(),
                    );
                }

                return $query;
            })
            ->columns([
                TextColumn::make('nama')
                    ->label('Mata kuliah')
                    ->searchable()
                    ->description(fn (Mk $record): ?string => $record->adalahSalinan() ? 'Salinan prodi dari MK unit lain' : null),
                TextColumn::make('koordinatorMk.full_name')->label('Koordinator')->placeholder('—'),
                TextColumn::make('cpmk')->label('CPMK')->state(fn (Mk $r): int => $this->ringkasan($r)['cpmk'])->alignCenter(),
                TextColumn::make('subcpmk')->label('Sub-CPMK')->state(fn (Mk $r): int => $this->ringkasan($r)['subcpmk'])->alignCenter(),
                TextColumn::make('asesmen')->label('Asesmen')->state(fn (Mk $r): int => $this->ringkasan($r)['asesmen'])->alignCenter(),
                TextColumn::make('pemetaan')->label('Pemetaan')->state(fn (Mk $r): int => $this->ringkasan($r)['pemetaan'])->alignCenter(),
                TextColumn::make('kelas_ditarik')
                    ->label('Kelas')
                    ->badge()
                    ->state(function (Mk $r): string {
                        $k = $this->kelasRingkas($r);

                        return match ($k['penarikan']) {
                            'sudah' => $k['kelas'].' kelas · '.$k['mahasiswa'].' mhs',
                            'tanpa_mahasiswa' => $k['kelas'].' kelas · belum ada mhs',
                            default => 'Belum ditarik',
                        };
                    })
                    ->color(fn (Mk $r): string => match ($this->kelasRingkas($r)['penarikan']) {
                        'sudah' => 'success',
                        'tanpa_mahasiswa' => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('penilaian')
                    ->label('Penilaian dosen')
                    ->badge()
                    ->state(function (Mk $r): string {
                        $k = $this->kelasRingkas($r);

                        return match ($k['penilaian']) {
                            'lengkap' => 'Lengkap ('.$k['terisi'].'/'.$k['total'].')',
                            'sebagian' => 'Sebagian '.$k['persen'].'% ('.$k['terisi'].'/'.$k['total'].')',
                            'belum' => 'Belum mulai',
                            'asesmen_belum_siap' => 'Menunggu asesmen',
                            default => '—',
                        };
                    })
                    ->color(fn (Mk $r): string => match ($this->kelasRingkas($r)['penilaian']) {
                        'lengkap' => 'success',
                        'sebagian' => 'warning',
                        'belum' => 'danger',
                        default => 'gray',
                    }),
                IconColumn::make('lengkap')
                    ->label('Siap')
                    ->boolean()
                    ->state(fn (Mk $r): bool => $this->kendala($r) === null),
                TextColumn::make('kendala')
                    ->label('Kurang apa')
                    ->state(fn (Mk $r): string => $this->kendala($r) ?? 'Lengkap')
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('semester')
                    ->label('Semester')
                    ->options(fn (): array => SemesterTerpilih::optionsSemua())
                    ->default(fn (): ?string => SemesterTerpilih::defaultId())
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query),
                Filter::make('semua_status')
                    ->label('Tampilkan juga MK yang sudah lengkap')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query),
                Filter::make('semua_mk')
                    ->label('Sertakan MK yang kelasnya belum ditarik')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query),
            ])
            ->recordActions([
                Action::make('ingatkan')
                    ->label('Ingatkan koordinator')
                    ->icon(Heroicon::OutlinedBell)
                    ->color('gray')
                    ->visible(fn (Mk $r): bool => $r->koordinator_mk_id !== null && $this->kendala($r) !== null)
                    ->action(fn (Mk $r) => $this->ingatkan($r)),
            ]);
    }

    protected function ingatkan(Mk $mk): void
    {
        $semesterId = $this->semesterId();
        $kendala = $semesterId !== null ? $this->kendala($mk) : null;
        $koordinator = $mk->koordinatorMk;

        if ($kendala === null || $koordinator === null || ! $this->mkQuery()->whereKey($mk->id)->exists()) {
            return;
        }

        $kunci = 'ingatkan-isian:'.$mk->id.'|'.$semesterId;

        if (Cache::has($kunci)) {
            Notification::make()->title('Koordinator sudah diingatkan dalam 24 jam terakhir')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Isian '.$mk->nama.' belum lengkap')
            ->body($kendala)
            ->warning()
            ->sendToDatabase($koordinator);

        Cache::put($kunci, true, now()->addDay());

        Notification::make()->title('Pengingat terkirim ke '.$koordinator->full_name)->success()->send();
    }

    /**
     * @var array<string, array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int, nilai: int}>
     */
    protected array $cacheRingkasan = [];

    /**
     * @var array<string, string|null>
     */
    protected array $cacheKendala = [];

    /**
     * @return array{cpmk: int, subcpmk: int, asesmen: int, pemetaan: int, nilai: int}
     */
    protected function ringkasan(Mk $mk): array
    {
        $semesterId = $this->semesterId();

        if ($semesterId === null) {
            return ['cpmk' => 0, 'subcpmk' => 0, 'asesmen' => 0, 'pemetaan' => 0, 'nilai' => 0];
        }

        return $this->cacheRingkasan[$mk->id.'|'.$semesterId]
            ??= app(ResetIsianMkSemesterService::class)->ringkasan($mk, $semesterId);
    }

    /**
     * @var array<string, array<string, mixed>>
     */
    protected array $cacheKelas = [];

    /**
     * @return array{kelas: int, mahasiswa: int, terisi: int, total: int, persen: int, penarikan: string, penilaian: string}
     */
    protected function kelasRingkas(Mk $mk): array
    {
        $semesterId = (string) $this->semesterId();

        /** @var array{kelas: int, mahasiswa: int, terisi: int, total: int, persen: int, penarikan: string, penilaian: string} */
        return $this->cacheKelas[$mk->id.'|'.$semesterId]
            ??= app(PemantauanMkService::class)->ringkasanKelas($mk, $semesterId);
    }

    protected function kendala(Mk $mk): ?string
    {
        $semesterId = $this->semesterId();

        if ($semesterId === null) {
            return 'Pilih semester lebih dulu.';
        }

        $kunci = $mk->id.'|'.$semesterId;

        if (! array_key_exists($kunci, $this->cacheKendala)) {
            $this->cacheKendala[$kunci] = app(PemantauanMkService::class)->kendalaIsian($mk, $semesterId);
        }

        return $this->cacheKendala[$kunci];
    }
}
