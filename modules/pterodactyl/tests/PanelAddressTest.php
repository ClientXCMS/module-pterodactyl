<?php

/*
 * This file is part of the CLIENTXCMS project.
 * This file is the property of the CLIENTXCMS association. Any unauthorized use, reproduction, or download is prohibited.
 * For more information, please consult our support: clientxcms.com/client/support.
 * Year: 2026
 */

namespace App\Modules\Pterodactyl\Tests;

use App\Models\Provisioning\Server;
use App\Modules\Pterodactyl\DTO\PterodactylServerDTO;
use App\Modules\Pterodactyl\Http as PanelHttp;
use App\Modules\Pterodactyl\PterodactylServerType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PanelAddressTest extends TestCase
{
    use RefreshDatabase {
        beginDatabaseTransaction as private beginTestTransaction;
    }

    private const HTTP_KEY = 'accept_unencrypted_connection';

    private const MIGRATION = 'modules/pterodactyl/database/migrations/2026_12_24_000000_keep_http_connection_of_existing_panel_servers.php';

    /** Tables created inside the transaction would end it, and every test would migrate the whole database again. */
    public function beginDatabaseTransaction()
    {
        Artisan::call('migrate', ['--path' => base_path('modules/pterodactyl/database/migrations'), '--realpath' => true, '--force' => true]);
        $this->beginTestTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $loader = require base_path('vendor/autoload.php');
        $loader->addPsr4('App\\Modules\\Pterodactyl\\', base_path('modules/pterodactyl/src'));
        $this->app->register(\App\Modules\Pterodactyl\PterodactylServiceProvider::class);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['data' => [], 'errors' => [['code' => 'ValidationException']]])]);
    }

    public static function addresses(): array
    {
        return [
            'default port' => ['panel.example.com', 443, 'https://panel.example.com'],
            'custom port' => ['panel.example.com', 8443, 'https://panel.example.com:8443'],
            'custom port and sub-folder' => ['panel.example.com/games', 8443, 'https://panel.example.com:8443/games'],
            'port already in the address' => ['panel.example.com:8443', 443, 'https://panel.example.com:8443'],
            'explicit http' => ['http://panel.example.com:8080', 8080, 'http://panel.example.com:8080'],
            'explicit http on the default port' => ['http://panel.example.com', 443, 'http://panel.example.com'],
            'explicit https' => ['https://panel.example.com/', 8443, 'https://panel.example.com'],
            'host name starting with http' => ['httpd.example.com', 443, 'https://httpd.example.com'],
            'server that accepts http' => ['panel.example.com', 8080, 'http://panel.example.com', 'true'],
            'server that refuses http' => ['panel.example.com', 8080, 'https://panel.example.com:8080', 'false'],
            'explicit https on a server that accepts http' => ['https://panel.example.com', 443, 'https://panel.example.com', 'true'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_api_calls_and_console_link_use_the_same_panel_address(string $hostname, int $port, string $expected, ?string $setting = null): void
    {
        $server = $this->server($hostname, $port);
        if ($setting !== null) {
            $server->attachMetadata(self::HTTP_KEY, $setting);
        }

        PanelHttp::callApi($server, 'nests');

        $this->assertSame([$expected.'/api/application/nests'], $this->calledUrls());
        $this->assertSame($expected.'/server/abc123', $this->panelServer()->getServerUrl($server));
    }

    public function test_existing_servers_reached_over_http_keep_their_connection(): void
    {
        $http = [
            'pterodactyl' => $this->server('panel.example.com', 80),
            'wisp' => $this->server('wisp.example.com', 8080, 'wisp'),
            'pterobox' => $this->server('box.example.com', 8080, 'pterobox'),
            'deleted' => $this->server('old.example.com', 80),
        ];
        $http['deleted']->delete();
        $others = [
            'https' => $this->server('secure.example.com', 443),
            'scheme' => $this->server('https://proxy.example.com', 8443),
            'type' => $this->server('node.example.com', 8006, 'proxmox'),
        ];
        $refusing = $this->server('refusing.example.com', 8080);
        $refusing->attachMetadata(self::HTTP_KEY, 'false');
        $accepting = $this->server('accepting.example.com', 8080);
        $accepting->attachMetadata(self::HTTP_KEY, 'true');
        $hostnames = $this->storedHostnames();
        $before = $this->storedMetadata();

        $migration = require base_path(self::MIGRATION);
        $migration->up();
        $migration->up();

        foreach ($http as $case => $server) {
            $this->assertSame(['true'], $this->storedSetting($server), $case);
        }
        foreach ($others as $case => $server) {
            $this->assertSame([], $this->storedSetting($server), $case);
        }
        $this->assertSame(['false'], $this->storedSetting($refusing));
        $this->assertSame($hostnames, $this->storedHostnames());

        PanelHttp::callApi($http['pterodactyl']->fresh(), 'nests');
        $this->assertSame(['http://panel.example.com/api/application/nests'], $this->calledUrls());

        $http['wisp']->fresh()->attachMetadata(self::HTTP_KEY, 'false');
        $migration->down();

        $this->assertSame(['false'], $this->storedSetting($http['wisp']));
        $http['wisp']->fresh()->detachMetadata(self::HTTP_KEY);
        $this->assertSame($before, $this->storedMetadata());
        $this->assertSame($hostnames, $this->storedHostnames());
    }

    public function test_the_connection_test_follows_the_http_setting_of_the_stored_server_only(): void
    {
        $accepting = $this->server('panel.example.com', 8080);
        $accepting->attachMetadata(self::HTTP_KEY, 'true');

        $this->connectionResult('panel.example.com', 8080);
        $this->assertStringStartsWith('https://panel.example.com:8080/', $this->calledUrls()[0]);

        request()->merge(['server_id' => [$accepting->id]]);
        $this->connectionResult('panel.example.com', 8080);
        $this->assertStringStartsWith('https://panel.example.com:8080/', collect($this->calledUrls())->last());

        request()->merge(['server_id' => $accepting->id]);
        $result = $this->connectionResult('panel.example.com', 8080);
        $this->assertStringStartsWith('http://panel.example.com/', collect($this->calledUrls())->last());
        $this->assertStringContainsString(__('pterodactyl::messages.http_connection_warning', ['key' => self::HTTP_KEY]), $result->toString());
    }

    public function test_a_panel_reached_over_http_is_reported_once_a_day_in_the_log(): void
    {
        Log::spy();
        $server = $this->server('http://panel.example.com', 80);

        PanelHttp::callApi($server, 'nests');
        PanelHttp::callApi($server, 'locations');
        PanelHttp::callApi($this->server('secure.example.com', 8443), 'nests');
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, '#'.$server->id)
            && ! str_contains($message, $server->password) && ! str_contains($message, $server->username));

        $this->travel(25)->hours();
        PanelHttp::callApi($server, 'nests');
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_the_connection_test_warns_about_a_panel_reached_over_http(): void
    {
        $warning = __('pterodactyl::messages.http_connection_warning', ['key' => self::HTTP_KEY]);
        $this->assertNotSame('pterodactyl::messages.http_connection_warning', $warning);

        $http = $this->connectionResult('http://panel.example.com', 80);
        $this->assertTrue($http->successful());
        $this->assertStringContainsString($warning, $http->toString());

        $https = $this->connectionResult('panel.example.com', 8443);
        $this->assertTrue($https->successful());
        $this->assertStringNotContainsString($warning, $https->toString());
    }

    public function test_the_connection_test_says_how_to_choose_http_when_https_does_not_answer(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => throw new ConnectionException('cURL error 35: wrong version number'));

        $result = $this->connectionResult('panel.example.com', 80);

        $this->assertFalse($result->successful());
        $this->assertStringContainsString(__('pterodactyl::messages.https_unavailable'), $result->toString());
    }

    public function test_the_single_sign_on_request_always_uses_https(): void
    {
        $server = $this->server('http://panel.example.com', 80);
        $server->attachMetadata('sso_key', 'sso-key');

        $this->assertSame('http://panel.example.com/server/abc123', $this->panelServer()->autologin($server->fresh()));

        $this->assertStringStartsWith('https://panel.example.com/sso-clientxcms?', $this->calledUrls()[0]);
    }

    private function connectionResult(string $hostname, int $port): \App\DTO\Provisioning\ConnectionResponse
    {
        return (new PterodactylServerType)->testConnection(['hostname' => $hostname, 'address' => $hostname, 'port' => $port, 'username' => 'client-key', 'password' => 'application-key', 'type' => 'pterodactyl']);
    }

    private function server(string $hostname, int $port, string $type = 'pterodactyl'): Server
    {
        return Server::create([
            'name' => 'Panel', 'port' => $port, 'username' => 'client-key', 'password' => 'application-key', 'type' => $type,
            'address' => $hostname, 'hostname' => $hostname, 'maxaccounts' => 0, 'status' => 'active',
        ]);
    }

    private function storedHostnames(): array
    {
        return \DB::table('servers')->orderBy('id')->pluck('hostname', 'id')->all();
    }

    private function storedMetadata(): array
    {
        return \DB::table('metadata')->orderBy('id')->get(['model_type', 'model_id', 'key', 'value'])->map(fn ($row) => (array) $row)->all();
    }

    private function storedSetting(Server $server): array
    {
        return $server->metadata()->where('key', self::HTTP_KEY)->pluck('value')->all();
    }

    private function panelServer(): PterodactylServerDTO
    {
        return new PterodactylServerDTO(json_decode(json_encode([
            'id' => 1, 'external_id' => null, 'uuid' => 'abc123-uuid', 'identifier' => 'abc123', 'name' => 'server', 'description' => '',
            'suspended' => false, 'user' => 1, 'node' => 1, 'allocation' => 1, 'nest' => 1, 'egg' => 5,
            'limits' => ['memory' => 1024, 'swap' => 0, 'disk' => 1024, 'io' => 500, 'cpu' => 100],
            'feature_limits' => ['databases' => 0, 'allocations' => 1, 'backups' => 0],
            'container' => ['startup' => './start', 'image' => 'image', 'installed' => 1, 'environment' => []],
        ])));
    }

    private function calledUrls(): array
    {
        return Http::recorded()->map(fn (array $call) => $call[0]->url())->values()->all();
    }
}
