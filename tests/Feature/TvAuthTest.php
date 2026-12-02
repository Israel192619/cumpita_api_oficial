<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TvDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class TvAuthTest extends TestCase
{
    use RefreshDatabase;
    private function employee(string $role = 'Cocinero'): User
    {
        return User::factory()->create(['username' => 'persona'.random_int(10000,99999),
            'role_id' => Role::firstOrCreate(['nombre' => $role])->id,
            'password' => Hash::make('clave-segura-tv'), 'pin' => Hash::make('0471')]);
    }
    private function login(User $user, array $extra = [])
    {
        return $this->postJson('/api/auth/tv/login', array_merge(['identificador' => $user->username,
            'password' => 'clave-segura-tv', 'remember_device' => true], $extra))->assertOk();
    }
    private function cookie($response): string
    {
        foreach ($response->headers->getCookies() as $cookie) if ($cookie->getName() === 'tonito_tv_device') return $cookie->getValue();
        $this->fail('No se recibió la cookie de TV');
    }
    public function test_recuerda_tv_con_cookie_privada_y_hash_y_renueva_tras_vencer_el_jwt(): void
    {
        config(['jwt.ttl' => 1]);
        $user = $this->employee(); $response = $this->login($user); $cookie = $this->cookie($response);
        $response->assertJsonPath('remembered', true)->assertJsonMissingPath('password')->assertJsonMissingPath('secret');
        $device = TvDevice::firstOrFail();
        $this->assertNotSame(explode('.', $cookie)[1], $device->secret_hash);
        $header = $response->headers->getCookies()[0];
        $this->assertTrue($header->isHttpOnly()); $this->assertSame('strict', $header->getSameSite());
        $this->assertSame('/api/auth/tv', $header->getPath());
        $this->withToken($response->json('token'))->getJson('/api/me')->assertOk()->assertJsonPath('id', $user->id);
        $this->travel(2)->minutes();
        $this->withToken($response->json('token'))->getJson('/api/me')->assertUnauthorized();
        $renewed = $this->withCredentials()->withUnencryptedCookie('tonito_tv_device', $cookie)->postJson('/api/auth/tv/refresh')->assertOk();
        $this->assertNotSame($response->json('token'), $renewed->json('token'));
        $this->withToken($renewed->json('token'))->getJson('/api/me')->assertOk();
    }
    public function test_pin_de_cocina_y_parrilla_funciona_sin_modificar_el_acceso_pin_de_meseros(): void
    {
        foreach (['Cocinero', 'Parrilla'] as $role) {
            $user = $this->employee($role);
            $this->postJson('/api/auth/tv/login', ['identificador' => $user->username,
                'pin' => '0471', 'remember_device' => true])->assertOk()->assertJsonPath('pin_disponible', true);
        }
        $waiter = $this->employee('Mesero');
        $this->postJson('/api/auth/tv/login', ['identificador' => $waiter->username, 'pin' => '0471'])->assertUnauthorized();
        $this->assertDatabaseCount('tv_devices', 2);
    }
    public function test_intentos_de_pin_se_limitan_y_el_pin_incorrecto_no_crea_acceso(): void
    {
        Cache::flush(); $user = $this->employee();
        for ($i=0;$i<5;$i++) $this->postJson('/api/auth/tv/login', ['identificador' => $user->username, 'pin' => '9999'])->assertUnauthorized();
        $this->postJson('/api/auth/tv/login', ['identificador' => $user->username, 'pin' => '0471'])->assertStatus(429);
        $this->assertDatabaseCount('tv_devices', 0);
    }
    public function test_no_recordar_no_crea_dispositivo_y_no_se_recuerdan_cuentas_administrativas(): void
    {
        $this->login($this->employee(), ['remember_device' => false])->assertJsonPath('remembered', false);
        $admin = $this->employee('Admin');
        $this->postJson('/api/auth/tv/login', ['identificador' => $admin->username,
            'password' => 'clave-segura-tv', 'remember_device' => true])->assertForbidden();
        $this->assertDatabaseCount('tv_devices', 0);
    }
    public function test_administracion_retira_una_tv_y_el_otro_dispositivo_sigue_autorizado(): void
    {
        $user = $this->employee();
        $one = $this->login($user); $first = TvDevice::latest('created_at')->firstOrFail();
        $two = $this->login($user); $secondCookie = $this->cookie($two);
        $admin = $this->employee('Admin'); JWTAuth::factory()->emptyClaims(); $adminToken = JWTAuth::claims([])->fromUser($admin);
        $this->withToken($one->json('token'))->getJson('/api/auth/tv/devices?user_id='.$user->id)->assertForbidden();
        $list = $this->withToken($adminToken)->getJson('/api/auth/tv/devices?user_id='.$user->id)->assertOk();
        $list->assertJsonCount(2, 'dispositivos')->assertJsonMissingPath('dispositivos.0.secret_hash');
        $this->withToken($adminToken)->deleteJson('/api/auth/tv/devices/'.$first->id)->assertOk();
        $this->withToken($one->json('token'))->getJson('/api/me')->assertUnauthorized();
        $this->withCredentials()->withUnencryptedCookie('tonito_tv_device', $this->cookie($one))->postJson('/api/auth/tv/refresh')->assertUnauthorized();
        $this->withCredentials()->withUnencryptedCookie('tonito_tv_device', $secondCookie)->postJson('/api/auth/tv/refresh')->assertOk();
    }
    public function test_cerrar_sesion_y_cambiar_credenciales_invalidan_la_tv(): void
    {
        $user = $this->employee(); $response = $this->login($user); $cookie = $this->cookie($response);
        $this->withToken($response->json('token'))->withCredentials()->withUnencryptedCookie('tonito_tv_device', $cookie)
            ->postJson('/api/auth/tv/logout')->assertOk();
        $this->withCredentials()->withUnencryptedCookie('tonito_tv_device', $cookie)->postJson('/api/auth/tv/refresh')->assertUnauthorized();
        $another = $this->login($user); $user->update(['pin' => Hash::make('0472')]);
        $this->withCredentials()->withUnencryptedCookie('tonito_tv_device', $this->cookie($another))->postJson('/api/auth/tv/refresh')->assertUnauthorized();
    }
    public function test_pasados_30_dias_o_con_cookie_falsa_no_se_renueva(): void
    {
        $response = $this->login($this->employee());
        $this->withCredentials()->withUnencryptedCookie('tonito_tv_device', $this->cookie($response).'x')->postJson('/api/auth/tv/refresh')->assertUnauthorized();
        $this->travel(31)->days();
        $this->withCredentials()->withUnencryptedCookie('tonito_tv_device', $this->cookie($response))->postJson('/api/auth/tv/refresh')->assertUnauthorized();
    }
    public function test_un_origen_ajeno_no_puede_crear_o_renovar_la_sesion(): void
    {
        $this->withHeader('Origin', 'https://ajeno.example')->postJson('/api/auth/tv/refresh')->assertForbidden();
    }

    public function test_administrador_configura_pin_de_parrilla_desde_usuarios(): void
    {
        $user = $this->employee();
        $station = \App\Models\EstacionTrabajo::create(['codigo'=>'PARRILLA','nombre'=>'Parrilla','activa'=>true]);
        $admin = $this->employee('Admin');
        JWTAuth::factory()->emptyClaims();
        $token = JWTAuth::claims([])->fromUser($admin);
        $this->withToken($token)->putJson('/api/users/'.$user->id, [
            'name'=>$user->name,'username'=>$user->username,'email'=>$user->email,
            'role_id'=>$user->role_id,'estacion_id'=>$station->id,'pin'=>'0472','direccion'=>'Prueba local','numero_celular'=>'70000000',
        ])->assertOk();
        $this->assertTrue(Hash::check('0472', $user->fresh()->pin));
        $this->postJson('/api/auth/tv/login', ['identificador'=>$user->username,'pin'=>'0472','remember_device'=>true])->assertOk();
    }
    public function test_cambiar_contrasena_estacion_o_rol_rechaza_la_autorizacion_anterior(): void
    {
        $station = \App\Models\EstacionTrabajo::create(['codigo'=>'PARRILLA','nombre'=>'Parrilla','activa'=>true]);
        foreach (['password','estacion_id','role_id'] as $attribute) {
            $user = $this->employee(); $response = $this->login($user);
            $value = match($attribute) { 'password'=>Hash::make('otra-clave-segura'), 'estacion_id'=>$station->id,
                'role_id'=>Role::firstOrCreate(['nombre'=>'Admin'])->id };
            $user->update([$attribute=>$value]);
            $this->withCredentials()->withUnencryptedCookie('tonito_tv_device',$this->cookie($response))->postJson('/api/auth/tv/refresh')->assertUnauthorized();
            $this->withToken($response->json('token'))->getJson('/api/me')->assertUnauthorized();
        }
    }
}
