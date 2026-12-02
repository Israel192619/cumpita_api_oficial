<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\TvDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;
use Tymon\JWTAuth\Facades\JWTAuth;

class TvAuthController extends Controller
{
    private const COOKIE = 'tonito_tv_device';
    private const PATH = '/api/auth/tv';

    private function sameOrigin(Request $request): void
    {
        $origin = $request->header('Origin');
        abort_if($origin && rtrim($origin, '/') !== $request->getSchemeAndHttpHost(), 403, 'Origen no autorizado.');
    }
    private function cookie(string $value, int $minutes = 43200): HttpCookie
    {
        return Cookie::make(self::COOKIE, $value, $minutes, self::PATH, null,
            !app()->environment(['local', 'testing']), true, false, 'strict');
    }
    private function forget(): HttpCookie { return $this->cookie('', -2628000); }
    private function fromCookie(Request $request): ?TvDevice
    {
        $parts = explode('.', (string)$request->cookie(self::COOKIE), 2);
        if (count($parts) !== 2 || !Str::isUuid($parts[0]) || strlen($parts[1]) !== 64 || !ctype_xdigit($parts[1])) return null;
        $device = TvDevice::find($parts[0]);
        return $device && hash_equals($device->secret_hash, hash('sha256', $parts[1])) ? $device : null;
    }
    private function token(User $user, ?TvDevice $device = null): array
    {
        $ttl = (int)JWTAuth::factory()->getTTL();
        JWTAuth::factory()->emptyClaims();
        $token = JWTAuth::claims($device ? ['tv_device_id' => $device->id] : [])->fromUser($user);
        return ['token' => $token, 'expires_in' => $ttl * 60, 'remembered' => (bool)$device,
            'remembered_until' => $device?->expires_at->toIso8601String(), 'pin_disponible' => TvDevice::eligible($user) && (bool)$user->pin];
    }
    public function login(Request $request)
    {
        $this->sameOrigin($request);
        $data = $request->validate([
            'identificador' => ['required', 'string', 'max:255'],
            'password' => ['required_without:pin', 'nullable', 'string'],
            'pin' => ['required_without:password', 'nullable', 'digits_between:4,6'],
            'remember_device' => ['sometimes', 'boolean'],
            'device_name' => ['sometimes', 'string', 'max:80'],
        ]);
        $identifier = Str::lower(trim($data['identificador']));
        $limit = 'tv-login:'.hash('sha256', $identifier);
        abort_if(RateLimiter::tooManyAttempts($limit, 5), 429, 'Demasiados intentos. Espera unos minutos.');
        $user = User::whereRaw('LOWER(email) = ?', [$identifier])->orWhereRaw('LOWER(username) = ?', [$identifier])->first();
        $pin = filled($data['pin'] ?? null);
        $valid = $user && ($pin ? TvDevice::eligible($user) && $user->pin && Hash::check($data['pin'], $user->pin)
            : Hash::check($data['password'], $user->password));
        if (!$valid) {
            RateLimiter::hit($limit, 600);
            return response()->json(['message' => 'Usuario, contraseña o PIN incorrectos.'], 401);
        }
        RateLimiter::clear($limit);
        $remember = $request->boolean('remember_device');
        abort_if($remember && !TvDevice::eligible($user), 403, 'Recordar TV está disponible para cuentas de Cocina o Parrilla.');
        $old = $this->fromCookie($request);
        $device = null;
        $cookie = $this->forget();
        if ($remember) {
            $secret = bin2hex(random_bytes(32));
            $device = TvDevice::create([
                'id' => (string)Str::uuid(), 'user_id' => $user->id,
                'name' => $data['device_name'] ?? 'Toñito TV',
                'secret_hash' => hash('sha256', $secret), 'auth_fingerprint' => TvDevice::fingerprint($user),
                'expires_at' => now()->addDays(30), 'last_used_at' => now(),
            ]);
            $cookie = $this->cookie($device->id.'.'.$secret);
        }
        $response = response()->json($this->token($user, $device))->withCookie($cookie);
        if ($old) $old->update(['revoked_at' => now()]);
        return $response;
    }
    public function refresh(Request $request)
    {
        $this->sameOrigin($request);
        $device = $this->fromCookie($request);
        $user = $device?->user;
        if (!$user || !$device->permits($user)) {
            return response()->json(['message' => 'Vuelve a iniciar sesión en esta TV.'], 401)->withCookie($this->forget());
        }
        $device->update(['last_used_at' => now()]);
        return response()->json($this->token($user, $device));
    }
    public function logout(Request $request)
    {
        $this->sameOrigin($request);
        $this->fromCookie($request)?->update(['revoked_at' => now()]);
        try { if ($request->bearerToken()) JWTAuth::parseToken()->invalidate(); } catch (\Throwable) { }
        return response()->json(['message' => 'Sesión cerrada en esta TV.'])->withCookie($this->forget());
    }
    public function index(Request $request)
    {
        $data = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        $user = User::findOrFail($data['user_id']);
        return response()->json(['dispositivos' => !TvDevice::eligible($user) ? [] : TvDevice::where('user_id', $user->id)
            ->where('auth_fingerprint', TvDevice::fingerprint($user))
            ->whereNull('revoked_at')->where('expires_at', '>', now())->orderByDesc('last_used_at')
            ->get(['id', 'name', 'expires_at', 'last_used_at', 'created_at'])]);
    }
    public function destroy(TvDevice $device)
    {
        $device->update(['revoked_at' => now()]);
        return response()->json(['message' => 'Acceso retirado. Esta TV deberá iniciar sesión nuevamente.']);
    }
}
