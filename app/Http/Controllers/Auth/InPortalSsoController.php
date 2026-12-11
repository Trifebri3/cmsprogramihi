<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Program;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class InPortalSsoController extends Controller
{
    public function redirectToInPortal()
    {
        $inUrl = rtrim((string) config('services.in_portal.url', 'https://in.instituthijauindonesia.or.id'), '/');
        $slug = (string) config('services.in_portal.app_slug', 'profil-ihi');

        return redirect()->away($inUrl . '/sso/launch/' . $slug);
    }

    public function callback(Request $request)
    {
        $token = trim((string) $request->query('token', ''));
        if (strlen($token) !== 64) {
            return redirect()->route('login')->with('status', 'Token SSO tidak valid.');
        }

        $apiUrl = rtrim((string) config('services.in_portal.api_url', 'https://in.instituthijauindonesia.or.id/api'), '/');
        $apiKey = (string) config('services.in_portal.api_key', '');

        try {
            $resp = Http::when(app()->isLocal(), fn ($http) => $http->withoutVerifying())
                ->timeout(10)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-IN-API-KEY' => $apiKey,
                ])
                ->post($apiUrl . '/sso/validate', ['token' => $token]);

            if (!$resp->successful()) {
                return redirect()->route('login')->with('status', 'Token SSO kedaluwarsa atau tidak valid.');
            }

            $data = $resp->json();
            $portalUser = $data['data']['user'] ?? $data['user'] ?? null;
            $email = Str::lower(trim((string) ($portalUser['email'] ?? '')));
            $portalRole = (string) ($portalUser['portal_role'] ?? $portalUser['role'] ?? '');

            if ($email === '') {
                return redirect()->route('login')->with('status', 'Email pengguna SSO tidak ditemukan.');
            }

            $isDtiSuperAdmin = $email === 'dti@instituthijauindonesia.or.id' || $portalRole === 'super_admin';

            $spatieRole = match (true) {
                $isDtiSuperAdmin => 'super-admin',
                in_array($portalRole, ['internal_admin', 'admin_program'], true) => 'program-admin',
                $portalRole === 'internal_staff' => 'editor',
                default => null,
            };

            if ($spatieRole === null) {
                abort(403, 'Akun Anda belum memiliki role akses ke Web Profil Program IHI.');
            }

            $managedProgramId = $portalUser['managed_program_id'] ?? null;
            $programId = null;
            if (!$isDtiSuperAdmin && $managedProgramId) {
                $programId = Program::where('id', $managedProgramId)->value('id');
            }

            $user = User::where('email', $email)->first();
            if (!$user) {
                $user = User::create([
                    'name' => (string) ($portalUser['name'] ?? ($isDtiSuperAdmin ? 'Digital Technology & Innovation' : $email)),
                    'email' => $email,
                    'password' => Hash::make(Str::random(32)),
                    'email_verified_at' => now(),
                    'program_id' => $programId,
                ]);
            } else {
                $user->forceFill([
                    'name' => (string) ($portalUser['name'] ?? $user->name),
                    'email_verified_at' => $user->email_verified_at ?? now(),
                    'program_id' => $isDtiSuperAdmin ? null : ($programId ?? $user->program_id),
                ])->save();
            }

            Role::firstOrCreate(['name' => $spatieRole, 'guard_name' => 'web']);
            $user->syncRoles([$spatieRole]);

            Auth::login($user, true);
            $request->session()->regenerate();

            return redirect()->route('dashboard');
        } catch (\Throwable $e) {
            return redirect()->route('login')->with('status', 'Gagal memverifikasi SSO IN Portal: ' . $e->getMessage());
        }
    }

    public function programsList(Request $request)
    {
        $expectedKey = (string) config('services.in_portal.api_key', '');
        $providedKey = (string) $request->header('X-IN-API-KEY', '');

        if ($expectedKey !== '' && !hash_equals($expectedKey, $providedKey)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        return response()->json([
            'programs' => Program::orderBy('name')->get(['id', 'name', 'slug']),
        ]);
    }
}