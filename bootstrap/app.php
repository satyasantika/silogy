<?php

use App\Modules\Simulasi\Http\Middleware\SesiSandboxTab;
use App\Support\AlihkanAksesDitolak;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sesi per tab simulasi (/s/<token>/...): harus mendahului StartSession
        // (grup web), tapi SESUDAH TrustProxies. Origin tab dibaca dari request;
        // bila dibaca sebelum X-Forwarded-Proto dipercaya, di balik proxy TLS
        // produksi aset dan root URL tab jadi http:// dan diblokir browser
        // (mixed content). Middleware global selalu berjalan sebelum grup web.
        $middleware->append(SesiSandboxTab::class);

        // Di belakang reverse proxy Apache (mis. supportfkip.unsil.ac.id/demo-silogy),
        // percayai semua proxy agar skema/host/port asli (X-Forwarded-*) terbaca benar —
        // tanpa ini, URL::forceScheme()/forceRootUrl() di AppServiceProvider tidak cukup
        // karena Request::isSecure() dkk. masih menganggap koneksi internal (http) apa adanya.
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Menu di luar hak peran aktif (mis. tab lama sebagai Dosen Pengampu
        // dibuka saat berperan Tim Kurikulum): alihkan ke dasbor dengan notifikasi,
        // bukan halaman 403.
        $exceptions->render(fn (AuthorizationException $e, Request $request) => AlihkanAksesDitolak::tanggapi($request));
        $exceptions->render(fn (HttpExceptionInterface $e, Request $request) => $e->getStatusCode() === 403 ? AlihkanAksesDitolak::tanggapi($request) : null);
    })->create();
