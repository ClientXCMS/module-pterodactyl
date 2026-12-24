<?php

/*
 * This file is part of the CLIENTXCMS project.
 * This file is the property of the CLIENTXCMS association. Any unauthorized use, reproduction, or download is prohibited.
 * For more information, please consult our support: clientxcms.com/client/support.
 * Year: 2024
 */

namespace App\Modules\Pterodactyl\Tests;

use App\DTO\Store\ProductDataDTO;
use App\Events\Core\Service\ServiceDeliveryFailed;
use App\Exceptions\ServiceDeliveryException;
use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Account\EmailMessage;
use App\Models\Admin\Admin;
use App\Models\Admin\EmailTemplate;
use App\Models\Admin\Permission;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Store\Group;
use App\Models\Store\Product;
use App\Modules\Pterodactyl\DTO\PterodactylAccountDTO;
use App\Modules\Pterodactyl\PterodactylData;
use App\Modules\Pterodactyl\PterodactylMail;
use App\Modules\Pterodactyl\PterodactylServerType;
use App\Services\Provisioning\ClientServiceFields;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Security regression tests of the Pterodactyl module (power, change egg / reinstall, panel account).
 *
 * Runs from a ClientXCMS checkout where modules/pterodactyl is installed:
 *   vendor/bin/phpunit modules/pterodactyl/tests/SecurityTest.php
 *
 * The Pterodactyl panel is replaced by a small in-memory fake that records every request.
 */
class SecurityTest extends TestCase
{
    use RefreshDatabase {
        beginDatabaseTransaction as private beginTestTransaction;
    }

    const PANEL_HOST = 'panel.pterodactyl.test';

    const OTHER_EMAIL = 'someone.else@example.org';

    private array $panelServers = [];

    private array $panelUsers = [];

    private array $panelCalls = [];

    private int $nextId = 100;

    /** @var array<string, \Closure> answers that replace those of the fake panel, by method and path */
    private array $panelAnswers = [];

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
        $this->app['router']->getRoutes()->refreshNameLookups();
        Http::preventStrayRequests();
        $this->fakePanel();
    }

    // ------------------------------------------------------------------ owner actions

    public function test_the_owner_can_power_and_reinstall_an_active_service(): void
    {
        $owner = Customer::factory()->create();
        [$service, $panelServer] = $this->makeService($owner);

        $this->actingAs($owner, 'web')->post("/pterodactyl/power/{$service->id}/start")
            ->assertSessionHas('success', __('client.alerts.power_success'));
        $this->assertSame(['signal' => 'start'], $this->panelCalls('POST', '#^client/servers/[^/]+/power$#')[0]['body']);

        $this->actingAs($owner, 'web')->post("/pterodactyl/change-egg/{$service->id}", ['egg_id' => '5'])
            ->assertSessionHas('success', __('pterodactyl::panel.reinstall_success'));
        $this->assertCount(1, $this->panelCalls('POST', "#^application/servers/{$panelServer['id']}/reinstall$#"));
    }

    // ------------------------------------------------------------------ change egg

    public function test_change_egg_refuses_an_egg_that_is_not_sold_with_the_product(): void
    {
        $owner = Customer::factory()->create();
        [$service] = $this->makeService($owner, ['5---------1']);

        $this->actingAs($owner, 'web')->post("/pterodactyl/change-egg/{$service->id}", ['egg_id' => '999'])
            ->assertSessionHas('error', __('pterodactyl::panel.egg_not_allowed'));

        $this->assertNoPanelWrite();
    }

    public function test_change_egg_accepts_another_egg_of_the_product_and_a_plain_reinstall(): void
    {
        $owner = Customer::factory()->create();
        [$service, $panelServer] = $this->makeService($owner, ['5---------1', '7---------2'], ['egg' => 42]);

        // the current egg (42) is not sold any more, but reinstalling it as it is stays possible
        $this->actingAs($owner, 'web')->post("/pterodactyl/change-egg/{$service->id}")
            ->assertSessionHas('success', __('pterodactyl::panel.reinstall_success'));
        $this->assertSame(42, $this->panelCalls('PATCH', '#/startup$#')[0]['body']['egg']);

        $this->actingAs($owner, 'web')->post("/pterodactyl/change-egg/{$service->id}", ['egg_id' => '7'])
            ->assertSessionHas('success', __('pterodactyl::panel.reinstall_success'));
        $this->assertSame(7, $this->panelCalls('PATCH', '#/startup$#')[1]['body']['egg']);
        $this->assertCount(2, $this->panelCalls('POST', "#^application/servers/{$panelServer['id']}/reinstall$#"));
    }

    #[DataProvider('startupAnswers')]
    public function test_the_values_of_the_egg_variables_are_not_logged(?int $refusal): void
    {
        $owner = Customer::factory()->create();
        [$service, $panelServer] = $this->makeService($owner, ['5---------1'], ['egg' => 42, 'container' => ['startup' => './start', 'image' => 'img', 'installed' => 1, 'environment' => ['LICENSE' => 'cfxk_private']]]);
        if ($refusal !== null) {
            $this->panelAnswers = ["PATCH servers/{$panelServer['id']}/startup" => fn () => Http::response(['errors' => [['code' => 'x', 'detail' => 'refused', 'meta' => ['value' => 'cfxk_private']]]], $refusal)];
        }
        $logged = '';
        Log::listen(function (MessageLogged $event) use (&$logged) {
            $logged .= $event->message.json_encode($event->context);
        });

        $this->actingAs($owner, 'web')->post("/pterodactyl/change-egg/{$service->id}");

        $this->assertSame('cfxk_private', $this->panelCalls('PATCH', '#/startup$#')[0]['body']['environment']['LICENSE']);
        $this->assertStringContainsString('LICENSE', $logged);
        $this->assertStringNotContainsString('cfxk_private', $logged);
    }

    public static function startupAnswers(): array
    {
        return ['accepted' => [null], 'refused' => [422]];
    }

    // ------------------------------------------------------------------ egg chosen with an order

    public function test_an_order_only_accepts_the_eggs_of_its_own_product(): void
    {
        $basic = $this->product(['5---------1', '6---------1']);
        $premium = $this->product(['7---------2', '8---------2']);
        $data = fn (Product $product, string $egg) => (new PterodactylData)->parameters(new ProductDataDTO($product, [], ['eggname' => $egg]));

        $this->assertEquals(['7', '2'], [$data($premium, 'Egg 7')['eggId'], $data($premium, 'Egg 7')['nestId']]);
        $this->assertSame(['error' => __('pterodactyl::panel.egg_not_allowed')], $data($basic, 'Egg 7'), 'an egg resolved for another product');

        $this->assertSame(['error' => __('pterodactyl::panel.egg_not_allowed')], $data($premium, 'Egg 5'));
        $this->assertEquals('5', $data($basic, 'Egg 5')['eggId'], 'a name refused for a product stays available for the others');
    }

    public function test_an_egg_is_available_again_after_a_panel_error(): void
    {
        $product = $this->product(['5---------1', '6---------1']);
        $data = fn () => (new PterodactylData)->parameters(new ProductDataDTO($product, [], ['eggname' => 'Egg 6']));
        $this->panelAnswers = ['GET nests/1/eggs/6' => self::panelErrors()['too many requests'][0]];

        $this->assertArrayHasKey('error', $data());
        $this->assertSame(['Egg 5' => 'Egg 5'], (new PterodactylData)->getEggs(['5---------1', '6---------1'], $this->panel()->id, $product->id));

        $this->panelAnswers = [];
        $this->travel(2)->minutes();
        $this->assertEquals('6', $data()['eggId']);
        $this->assertSame(['Egg 5', 'Egg 6'], array_keys((new PterodactylData)->getEggs(['5---------1', '6---------1'], $this->panel()->id, $product->id)));

        $this->panelCalls = [];
        $data();
        $this->assertSame([], $this->panelCalls, 'a complete list is kept');
    }

    public function test_a_delivery_refuses_an_egg_that_is_not_sold_with_the_product(): void
    {
        $service = $this->pendingService(Customer::factory()->create());
        \DB::table('pterodactyl_configs')->where('product_id', $service->product_id)->update(['eggs' => json_encode(['5---------1', '6---------1'])]);

        $service->update(['data' => ['eggname' => 'Egg 7', 'eggId' => '7', 'nestId' => '2']]);
        $this->assertFalse((new PterodactylServerType)->createAccount($service->fresh())->success);
        $this->assertCount(0, $this->panelCalls('POST', '#^application/servers$#'));

        $service->update(['data' => ['eggname' => 'Egg 6', 'eggId' => 6, 'nestId' => 1]]);
        $this->assertTrue((new PterodactylServerType)->createAccount($service->fresh())->success);
        $this->assertEquals(6, $this->panelCalls('POST', '#^application/servers$#')[0]['body']['egg']);
    }

    // ------------------------------------------------------------------ service state

    public static function inactiveStatuses(): array
    {
        return [['suspended'], ['expired'], ['cancelled'], ['pending']];
    }

    #[DataProvider('inactiveStatuses')]
    public function test_power_and_reinstall_are_refused_while_the_service_is_not_active(string $status): void
    {
        $owner = Customer::factory()->create();
        [$service] = $this->makeService($owner, ['5---------1'], [], $status);

        $this->actingAs($owner, 'web')->post("/pterodactyl/power/{$service->id}/start")
            ->assertSessionHas('error', __('client.alerts.service_suspended'));
        $this->actingAs($owner, 'web')->post("/pterodactyl/change-egg/{$service->id}", ['egg_id' => '5'])
            ->assertSessionHas('error', __('client.alerts.service_suspended'));

        $this->assertNoPanelWrite();
    }

    // ------------------------------------------------------------------ renewal

    /** Answers of the panel to a renewal that it does not apply. */
    public static function unconfirmedRenewals(): array
    {
        return [
            'refusal' => [fn () => Http::response(['errors' => [['code' => 'ValidationException', 'detail' => 'The user is invalid.']]], 422), 'The user is invalid.'],
            'refusal that describes the server' => [fn () => Http::response(['object' => 'server', 'attributes' => ['id' => 1]], 409), 'HTTP 409'],
            'error page' => [fn () => Http::response('<html>Bad gateway</html>', 502), 'HTTP 502'],
            'page instead of the server' => [fn () => Http::response('<html>Maintenance</html>'), 'HTTP 200'],
            'no answer' => [fn () => throw new ConnectionException('Connection timed out'), 'Connection timed out'],
        ];
    }

    #[DataProvider('unconfirmedRenewals')]
    public function test_a_renewal_that_the_panel_does_not_confirm_is_kept_and_can_be_sent_again(\Closure $answer, string $reason): void
    {
        [$service, $panelServer] = $this->makeService(Customer::factory()->create(), ['5---------1'], ['description' => 'Exp: 01/01/26']);
        $service->forceFill(['billing' => 'monthly', 'expires_at' => now()->addDays(3)])->saveQuietly();
        foreach (["PATCH servers/{$panelServer['id']}/details", "GET servers/external/{$service->id}"] as $call) {
            $this->panelAnswers = [$call => $answer];
            $this->panelCalls = [];
            $service->fresh()->renew();

            $stored = $service->fresh();
            $this->assertSame(['monthly'], $stored->refusedServerRenewal()['billings'] ?? null, $call);
            if ($reason !== 'HTTP 200' || str_starts_with($call, 'PATCH')) {
                $this->assertStringContainsString($reason, $stored->refusedServerRenewal()['message'], $call);
            }

            $this->panelAnswers = [];
            $this->assertTrue($stored->retryServerRenewal()->success);
            $this->assertEquals($stored->expires_at, $service->fresh()->expires_at);
            $sent = $this->panelCalls('PATCH', '#/details$#');
            $this->assertCount(1, array_unique($sent, SORT_REGULAR));
            $this->assertSame('Exp: '.$stored->expires_at->format('d/m/y'), $sent[0]['body']['description']);
        }
    }

    // ------------------------------------------------------------------ suspension and end of a service

    public static function panelErrors(): array
    {
        return [
            'too many requests' => [fn () => Http::response(['errors' => [['code' => 'ThrottleRequestsException', 'detail' => 'Too Many Attempts.']]], 429)],
            'error page' => [fn () => Http::response('<html>Bad gateway</html>', 502)],
            'page instead of the server' => [fn () => Http::response('<html>Maintenance</html>')],
            'address without a panel' => [fn () => Http::response('<html>Not found</html>', 404)],
            'no answer' => [fn () => throw new ConnectionException('Connection timed out')],
        ];
    }

    #[DataProvider('panelErrors')]
    public function test_a_panel_error_is_not_announced_as_a_suspension_or_an_end(\Closure $answer): void
    {
        [$service, $panelServer] = $this->makeService(Customer::factory()->create());
        $this->panelAnswers = ["GET servers/external/{$service->id}" => $answer];

        $this->assertFalse($service->suspend()->success);
        $this->assertFalse($service->fresh()->expire()->success);

        $this->assertSame('active', $service->fresh()->status);
        $this->assertNoPanelWrite();

        $this->panelAnswers = [];
        $this->assertTrue($service->fresh()->suspend()->success);
        $this->assertTrue($this->panelServers[$panelServer['id']]['suspended']);
        $this->assertTrue($service->fresh()->expire()->success);
        $this->assertArrayNotHasKey($panelServer['id'], $this->panelServers);
    }

    public function test_a_suspension_or_a_deletion_refused_by_the_panel_is_not_announced_as_done(): void
    {
        [$service, $panelServer] = $this->makeService(Customer::factory()->create());
        foreach (['too many requests', 'error page', 'page instead of the server', 'no answer'] as $error) {
            $answer = self::panelErrors()[$error][0];
            $this->panelAnswers = ["POST servers/{$panelServer['id']}/suspend" => $answer, "DELETE servers/{$panelServer['id']}" => $answer];

            $this->assertFalse($service->fresh()->suspend()->success, $error);
            $this->assertFalse($service->fresh()->expire()->success, $error);
            $this->assertSame('active', $service->fresh()->status, $error);
        }
    }

    public function test_a_server_deleted_on_the_panel_does_not_block_the_suspension_or_the_end_of_its_service(): void
    {
        [$service, $panelServer] = $this->makeService(Customer::factory()->create());
        $service->update(['data' => ['server_id' => $panelServer['id']]]);
        $this->panelServers = [];

        $this->assertTrue($service->suspend()->success);
        Event::fake([ServiceDeliveryFailed::class]);
        $this->assertFalse($service->fresh()->unsuspend()->success);
        Event::assertDispatched(ServiceDeliveryFailed::class);
        $this->assertSame('suspended', $service->fresh()->status);
        $this->assertTrue($service->fresh()->expire()->success);
        $this->assertSame('expired', $service->fresh()->status);
    }

    public function test_a_server_that_lost_its_external_id_is_still_suspended_and_ended(): void
    {
        [$service, $panelServer] = $this->makeService(Customer::factory()->create(), ['5---------1'], ['external_id' => null]);
        $service->update(['data' => ['server_id' => $panelServer['id']]]);

        $this->assertTrue($service->suspend()->success);
        $this->assertTrue($this->panelServers[$panelServer['id']]['suspended']);
        $this->assertTrue($service->fresh()->unsuspend()->success);
        $this->assertFalse($this->panelServers[$panelServer['id']]['suspended']);
        $this->assertTrue($service->fresh()->expire()->success);

        $this->assertArrayNotHasKey($panelServer['id'], $this->panelServers);
        $this->assertSame('expired', $service->fresh()->status);
    }

    public static function doubtfulServers(): array
    {
        return [
            'external ID of another service' => [['external_id' => '999999'], true, null],
            'other owner' => [['external_id' => null], true, self::OTHER_EMAIL],
            'ID of the server never recorded' => [['external_id' => null], false, null],
        ];
    }

    #[DataProvider('doubtfulServers')]
    public function test_a_server_that_may_not_be_the_one_of_the_service_is_left_and_not_announced_as_ended(array $server, bool $recorded, ?string $owner): void
    {
        [$service, $panelServer] = $this->makeService(Customer::factory()->create(), ['5---------1'], $server);
        if ($recorded) {
            $service->update(['data' => ['server_id' => $panelServer['id']]]);
        }
        if ($owner !== null) {
            $this->panelServers[$panelServer['id']]['user'] = $this->addPanelUser($owner)['id'];
        }

        $this->assertFalse($service->fresh()->suspend()->success);
        $this->assertFalse($service->fresh()->expire()->success);

        $this->assertSame('active', $service->fresh()->status);
        $this->assertStringContainsString('external ID', $service->fresh()->delivery_errors);
        $this->assertNoPanelWrite();
    }

    #[DataProvider('panelErrors')]
    public function test_a_panel_error_on_the_recorded_server_is_not_taken_for_a_deleted_server(\Closure $answer): void
    {
        [$service, $panelServer] = $this->makeService(Customer::factory()->create(), ['5---------1'], ['external_id' => null]);
        $service->update(['data' => ['server_id' => $panelServer['id']]]);
        $this->panelAnswers = ["GET servers/{$panelServer['id']}" => $answer];

        $this->assertFalse($service->fresh()->suspend()->success);
        $this->assertFalse($service->fresh()->expire()->success);
        $this->assertSame('active', $service->fresh()->status);
    }

    public function test_a_service_that_was_never_delivered_can_be_ended(): void
    {
        $service = $this->pendingService(Customer::factory()->create());

        $this->assertTrue($service->expire()->success);
        $this->assertSame('expired', $service->fresh()->status);
    }

    public static function changedAccounts(): array
    {
        return [
            'server recorded at the delivery' => [true, null],
            'account linked to the customer' => [false, 'CLIENTXCMS-'],
        ];
    }

    #[DataProvider('changedAccounts')]
    public function test_the_server_follows_its_service_after_the_customer_changed_the_email_of_the_panel_account(bool $recorded, ?string $prefix): void
    {
        $owner = Customer::factory()->create();
        $account = $this->addPanelUser($owner->email, $prefix === null ? null : $prefix.str_pad($owner->id, 5));
        [$service, $panelServer] = $this->makeService($owner);
        if ($recorded) {
            $service->update(['data' => ['server_id' => $panelServer['id']]]);
        }
        $this->panelUsers[$account['id']]['email'] = 'changed@example.org';

        $this->assertTrue($service->suspend()->success);
        $this->assertTrue($this->panelServers[$panelServer['id']]['suspended']);
        $this->assertTrue($service->fresh()->unsuspend()->success);
        $this->assertFalse($this->panelServers[$panelServer['id']]['suspended']);
        $this->assertTrue($service->fresh()->expire()->success);

        $this->assertArrayNotHasKey($panelServer['id'], $this->panelServers);
        $this->assertCount(0, $this->panelCalls('POST', '#^application/users$#'), 'no second account is created');
    }

    public function test_the_server_of_somebody_else_with_the_same_external_id_is_left_alone(): void
    {
        $service = $this->pendingService(Customer::factory()->create());
        $foreign = $this->addPanelServer($this->addPanelUser(self::OTHER_EMAIL, 'CLIENTXCMS-99999')['id'], ['external_id' => (string) $service->id]);

        $this->assertFalse($service->suspend()->success);
        $this->assertFalse($service->fresh()->expire()->success);

        $this->assertNoPanelWrite();
        $this->assertArrayHasKey($foreign['id'], $this->panelServers);
    }

    // ------------------------------------------------------------------ change of customer

    public function test_a_server_moves_to_the_panel_account_of_its_new_customer(): void
    {
        [$service, $panelServer] = $this->makeService(Customer::factory()->create(), ['5---------1'], ['description' => 'Exp: 01/01/26']);
        $service->forceFill(['expires_at' => now()->addMonth()])->saveQuietly();
        Notification::fake();
        $new = Customer::factory()->create(['id' => 5000]); // no account of the fake panel has this ID yet
        $account = $this->addPanelUser($new->email, 'CLIENTXCMS-'.str_pad($new->id, 5));
        $this->makeService($new);
        // an account of the panel whose own ID is the one of the customer in ClientXCMS
        $this->panelUsers[$new->id] = ['id' => $new->id, 'email' => 'stranger@example.org', 'external_id' => null] + $account;

        $result = (new PterodactylServerType)->changeCustomer($service->fresh(), $new);

        $this->assertTrue($result->success, $result->message);
        $details = $this->panelCalls('PATCH', "#^application/servers/{$panelServer['id']}/details$#");
        $this->assertCount(1, $details);
        $this->assertSame($account['id'], $details[0]['body']['user']);
        $this->assertSame((string) $service->id, $details[0]['body']['external_id']);
        Notification::assertNothingSent();
    }

    public function test_a_new_customer_without_a_panel_account_receives_one_with_its_access(): void
    {
        [$service, $panelServer] = $this->makeService(Customer::factory()->create());
        Notification::fake();
        $new = Customer::factory()->create();

        $this->assertTrue((new PterodactylServerType)->changeCustomer($service, $new)->success);

        $this->assertSame($this->panelUserByEmail($new->email)['id'], $this->panelServers[$panelServer['id']]['user']);
        Notification::assertSentTo($new, PterodactylMail::class);
    }

    // ------------------------------------------------------------------ connection to the panel

    public function test_only_a_full_administrator_accepts_an_unencrypted_connection(): void
    {
        if (! method_exists(app('extension'), 'addReservedMetadataKeys')) {
            $this->markTestSkipped('This version of ClientXCMS has no reserved metadata keys.');
        }
        $this->assertTrue(\App\Models\Metadata::isReserved('accept_unencrypted_connection', Server::class));
        $this->assertFalse(\App\Models\Metadata::isReserved('note', Server::class));
    }

    // ------------------------------------------------------------------ mail with the access to the panel

    public function test_the_mail_gives_the_password_and_its_archived_copy_hides_it(): void
    {
        if (! defined(EmailTemplate::class.'::ARCHIVED_COPY')) {
            $this->markTestSkipped('This version of ClientXCMS does not mask the passwords in the archive of the mails.');
        }
        config(['mail.default' => 'array']);
        EmailTemplate::where('name', 'pterodactyl')->delete();
        EmailTemplate::create(['name' => 'pterodactyl', 'locale' => 'en_GB', 'subject' => 'Server', 'content' => 'Access to {{ ip }} : {{ password }}', 'button_text' => 'Login']);
        $account = new PterodactylAccountDTO((object) $this->addPanelUser('player@example.org'), true, 'Panel-Passw0rd');
        Customer::factory()->create()->notifyNow(new PterodactylMail('203.0.113.10:25565', $account, 'https://'.self::PANEL_HOST));

        $this->assertStringContainsString('Panel-Passw0rd', app('mailer')->getSymfonyTransport()->messages()->last()->toString());
        $archived = EmailMessage::latest('id')->first()->content;
        $this->assertStringContainsString('Access to 203.0.113.10:25565', $archived);
        $this->assertStringNotContainsString('Panel-Passw0rd', $archived);
    }

    // ------------------------------------------------------------------ client API

    public function test_the_client_api_returns_the_declared_fields_of_a_service_and_no_access_to_the_panel(): void
    {
        if (! class_exists(ClientServiceFields::class)) {
            $this->markTestSkipped('The client API reads the declared fields from ClientXCMS 2.18.');
        }
        $undeclared = [];
        Log::listen(function (MessageLogged $event) use (&$undeclared) {
            if ($event->message === ClientServiceFields::UNDECLARED) {
                $undeclared = $event->context['fields'];
            }
        });
        $owner = Customer::factory()->create();
        [$service] = $this->makeService($owner);
        $data = ['eggId' => '5', 'nestId' => '1', 'eggname' => 'Egg 5', 'domain_subdomain' => 'play.games.example', 'server_id' => 9000];
        $service->forceFill(['data' => $data])->saveQuietly();
        Sanctum::actingAs($owner, ['client-api']);

        $response = $this->getJson('/api/client/services/'.$service->id)->assertOk()
            ->assertDontSee('ptlc_CLIENT_KEY')->assertDontSee('ptla_APPLICATION_KEY')->assertDontSee(self::PANEL_HOST);

        $this->assertEquals(['eggname' => 'Egg 5', 'domain_subdomain' => 'play.games.example'], Arr::only($response->json('data.data'), (new PterodactylData)->clientFields()));
        $this->assertEqualsCanonicalizing(['eggId', 'nestId', 'server_id'], $undeclared);
    }

    // ------------------------------------------------------------------ access control

    public function test_a_visitor_or_another_customer_cannot_power_or_reinstall(): void
    {
        [$service] = $this->makeService(Customer::factory()->create());

        $this->post("/pterodactyl/power/{$service->id}/stop")->assertNotFound();
        $this->post("/pterodactyl/change-egg/{$service->id}", ['egg_id' => '5'])->assertNotFound();
        $attacker = Customer::factory()->create();
        $this->actingAs($attacker, 'web')->post("/pterodactyl/power/{$service->id}/stop")->assertNotFound();
        $this->actingAs($attacker, 'web')->post("/pterodactyl/change-egg/{$service->id}", ['egg_id' => '5'])->assertNotFound();

        $this->assertNoPanelWrite();
    }

    public function test_a_staff_member_without_the_manage_services_permission_cannot_power_or_reinstall(): void
    {
        [$service] = $this->makeService(Customer::factory()->create());
        $staff = $this->staff([]);

        $this->actingAs($staff, 'admin')->post("/pterodactyl/power/{$service->id}/stop")->assertForbidden();
        $this->actingAs($staff, 'admin')->post("/pterodactyl/change-egg/{$service->id}", ['egg_id' => '5'])->assertForbidden();

        $this->assertNoPanelWrite();
    }

    public function test_a_staff_member_logged_in_as_the_customer_can_power_without_the_staff_permission(): void
    {
        $owner = Customer::factory()->create();
        [$service] = $this->makeService($owner);

        $this->actingAs($this->staff([]), 'admin')->actingAs($owner, 'web')->post("/pterodactyl/power/{$service->id}/start")
            ->assertSessionHas('success', __('client.alerts.power_success'));
        $this->assertCount(1, $this->panelCalls('POST', '#^client/servers/[^/]+/power$#'));
    }

    public function test_a_staff_member_with_the_manage_services_permission_can_power(): void
    {
        [$service] = $this->makeService(Customer::factory()->create());

        $this->actingAs($this->staff([Permission::MANAGE_SERVICES]), 'admin')->post("/pterodactyl/power/{$service->id}/stop")
            ->assertSessionHas('success', __('client.alerts.power_success'));
        $this->assertSame(['signal' => 'stop'], $this->panelCalls('POST', '#^client/servers/[^/]+/power$#')[0]['body']);
    }

    // ------------------------------------------------------------------ tabs shared with a sub-user

    public static function tabPermissions(): array
    {
        return [
            'no permission' => [[], []],
            'every permission of the core' => [CustomerAccountAccess::PERMISSIONS, []],
            'connection' => [['pterodactyl.panel.connect'], ['connect']],
            'reinstallation' => [['pterodactyl.panel.reinstall'], ['reinstall']],
        ];
    }

    #[DataProvider('tabPermissions')]
    public function test_a_sub_user_only_reaches_the_tabs_that_the_owner_shared(array $permissions, array $shared): void
    {
        $owner = Customer::factory()->create();
        [$service, $panelServer] = $this->makeService($owner);
        $this->actingAs($this->createSubUser($owner, ['service.show', ...$permissions]), 'web');

        $page = $this->get(route('front.services.show', $service))->assertOk();
        foreach (['connect' => 302, 'reinstall' => 200] as $tab => $opened) {
            $visible = in_array($tab, $shared, true);
            $visible ? $page->assertSee($this->tab($service, $tab)) : $page->assertDontSee($this->tab($service, $tab));
            $this->get($this->tab($service, $tab))->assertStatus($visible ? $opened : 404);
        }
        $this->get(route('front.services.status', ['service' => $service, 'panel' => 1, 'tab' => 'reinstall']))->assertStatus(in_array('reinstall', $shared, true) ? 200 : 404);
        $this->assertNoPanelWrite();

        $reinstall = $this->post("/pterodactyl/change-egg/{$service->id}", ['egg_id' => '5']);
        in_array('reinstall', $shared, true) ? $reinstall->assertSessionHas('success', __('pterodactyl::panel.reinstall_success')) : $reinstall->assertNotFound();
        $this->assertCount(in_array('reinstall', $shared, true) ? 1 : 0, $this->panelCalls('POST', "#^application/servers/{$panelServer['id']}/reinstall$#"));
    }

    public static function powerPermissions(): array
    {
        return [
            'every permission of the core' => [CustomerAccountAccess::PERMISSIONS, false],
            'every tab' => [['pterodactyl.panel.connect', 'pterodactyl.panel.reinstall'], false],
            'power' => [['pterodactyl.power'], true],
        ];
    }

    #[DataProvider('powerPermissions')]
    public function test_a_sub_user_powers_the_server_once_the_owner_shared_it(array $permissions, bool $shared): void
    {
        $owner = Customer::factory()->create();
        [$service] = $this->makeService($owner);
        $this->actingAs($this->createSubUser($owner, ['service.show', ...$permissions]), 'web');

        $page = $this->get(route('front.services.show', $service))->assertOk()->assertSee(__('provisioning.memory'));
        foreach (['stop', 'restart'] as $power) {
            $url = route('pterodactyl.power', ['service' => $service, 'power' => $power]);
            $shared ? $page->assertSee($url) : $page->assertDontSee($url);
            $answer = $this->post($url);
            $shared ? $answer->assertSessionHas('success', __('client.alerts.power_success')) : $answer->assertNotFound();
        }

        $this->assertCount($shared ? 2 : 0, $this->panelCalls('POST', '#^client/servers/[^/]+/power$#'));
        $this->actingAs($owner, 'web')->get(route('front.services.show', $service))->assertOk()->assertSee(route('pterodactyl.power', ['service' => $service, 'power' => 'stop']));
    }

    public function test_the_owner_and_the_staff_open_every_tab(): void
    {
        $owner = Customer::factory()->create();
        [$service] = $this->makeService($owner);

        $this->actingAs($owner, 'web')->get($this->tab($service, 'reinstall'))->assertOk();
        $this->get($this->tab($service, 'connect'))->assertRedirectContains(self::PANEL_HOST);
        auth('web')->logout();
        $this->actingAs($this->staff([Permission::SHOW_SERVICES]), 'admin');
        $this->get(route('admin.services.tab', ['service' => $service, 'tab' => 'reinstall']))->assertOk();
        $this->get(route('admin.services.tab', ['service' => $service, 'tab' => 'connect']))->assertRedirectContains(self::PANEL_HOST);
    }

    public function test_the_owner_can_share_every_tab_and_the_power_under_a_label_in_each_language(): void
    {
        $owner = Customer::factory()->create();
        [$service] = $this->makeService($owner);
        $panel = $service->productType()->panel();
        $this->actingAs($owner, 'web');
        $permissions = array_column($panel->tabs($service), 'permission');

        $this->assertSame(['pterodactyl.panel.connect', 'pterodactyl.panel.reinstall'], $permissions);
        $permissions[] = 'pterodactyl.power';
        if (method_exists($owner, 'shareableServicePermissions')) {
            $this->assertSame([], array_diff($permissions, $owner->shareableServicePermissions()));
        }
        foreach (array_map('basename', glob(base_path('modules/pterodactyl/lang/*'), GLOB_ONLYDIR)) as $locale) {
            foreach (['connect', 'reinstall', 'power'] as $key) {
                $this->assertTrue(app('translator')->hasForLocale('pterodactyl::panel.permissions.'.$key, $locale), "$key, $locale");
            }
            app()->setLocale($locale);
            $this->assertSame($permissions, array_keys($panel->permissions()));
            foreach ($panel->permissions() as $label) {
                $this->assertStringContainsString('Pterodactyl', $label, $locale);
            }
        }
    }

    private function tab(Service $service, string $tab): string
    {
        return route('front.services.tab', ['service' => $service->id, 'tab' => $tab]);
    }

    // ------------------------------------------------------------------ panel account bound by e-mail

    public function test_delivery_does_not_take_over_a_panel_account_that_only_shares_the_email(): void
    {
        $victim = $this->addPanelUser(self::OTHER_EMAIL);   // e.g. a staff / sub-user account without own server
        $attacker = Customer::factory()->create(['email' => self::OTHER_EMAIL, 'email_verified_at' => null]);
        $service = $this->pendingService($attacker);

        try {
            (new PterodactylServerType)->createAccount($service);
            $this->fail('the delivery must be refused');
        } catch (ServiceDeliveryException $e) {
            $this->assertStringContainsString('not created by ClientXCMS for this customer', $e->getMessage());
        }

        $this->assertNoPanelWrite();
        $this->assertSame($victim, $this->panelUsers[$victim['id']]);
    }

    public function test_delivery_does_not_adopt_a_root_admin_or_a_user_with_servers_found_by_email(): void
    {
        $admin = $this->addPanelUser(self::OTHER_EMAIL, null, true);
        $this->addPanelServer($admin['id'], ['external_id' => null]);
        $attacker = Customer::factory()->create(['email' => self::OTHER_EMAIL]);

        $this->expectException(ServiceDeliveryException::class);
        try {
            (new PterodactylServerType)->createAccount($this->pendingService($attacker));
        } finally {
            $this->assertCount(0, $this->panelCalls('POST', '#^application/servers$#'));
        }
    }

    public function test_changing_the_profile_email_does_not_reset_someone_elses_panel_password(): void
    {
        $victim = $this->addPanelUser(self::OTHER_EMAIL);
        $attacker = Customer::factory()->create();
        [$service] = $this->makeService($attacker);
        $attacker->forceFill(['email' => self::OTHER_EMAIL, 'email_verified_at' => null])->save();

        try {
            $this->actingAs($attacker->fresh(), 'web')->post("/pterodactyl/power/{$service->id}/start");
        } catch (ServiceDeliveryException $e) {
            // depending on the exception handling of the test environment
        }

        $this->assertNoPanelWrite();
        $this->assertCount(0, $this->panelCalls('PATCH', "#^application/users/{$victim['id']}$#"));
    }

    public function test_delivery_creates_a_panel_account_for_a_new_customer(): void
    {
        $customer = Customer::factory()->create();

        $result = (new PterodactylServerType)->createAccount($this->pendingService($customer));

        $this->assertTrue($result->success, (string) $result->message);
        $created = $this->panelCalls('POST', '#^application/users$#');
        $this->assertCount(1, $created);
        $this->assertSame($customer->email, $created[0]['body']['email']);
        $this->assertSame($this->panelUserByEmail($customer->email)['id'], $this->panelCalls('POST', '#^application/servers$#')[0]['body']['user']);
    }

    public function test_delivery_reuses_the_panel_account_clientxcms_created_for_the_customer(): void
    {
        $customer = Customer::factory()->create();
        $account = $this->addPanelUser($customer->email, 'CLIENTXCMS-'.str_pad($customer->id, 5));

        $result = (new PterodactylServerType)->createAccount($this->pendingService($customer));

        $this->assertTrue($result->success, (string) $result->message);
        $this->assertCount(0, $this->panelCalls('POST', '#^application/users$#'));
        $this->assertSame($account['id'], $this->panelCalls('POST', '#^application/servers$#')[0]['body']['user']);
    }

    public function test_delivery_reuses_a_panel_account_that_already_holds_a_server_of_the_customer(): void
    {
        // an account without ClientXCMS external id (created by hand / by an older version) holding one of the customer's services
        $customer = Customer::factory()->create();
        $account = $this->addPanelUser($customer->email);
        $this->makeService($customer);

        $result = (new PterodactylServerType)->createAccount($this->pendingService($customer));

        $this->assertTrue($result->success, (string) $result->message);
        $this->assertCount(0, $this->panelCalls('POST', '#^application/users$#'));
        $this->assertSame($account['id'], $this->panelCalls('POST', '#^application/servers$#')[0]['body']['user']);
        // the proven link is recorded on the account, without touching its password
        $patch = $this->panelCalls('PATCH', "#^application/users/{$account['id']}$#");
        $this->assertCount(1, $patch);
        $this->assertSame('CLIENTXCMS-'.str_pad($customer->id, 5), $patch[0]['body']['external_id']);
        $this->assertArrayNotHasKey('password', $patch[0]['body']);
    }

    public function test_an_account_linked_through_a_server_stays_usable_after_the_servers_are_deleted(): void
    {
        $customer = Customer::factory()->create();
        $account = $this->addPanelUser($customer->email);   // adopted by an older version: no external id
        [$service] = $this->makeService($customer);
        // any use of the service proves the link and records it
        $this->actingAs($customer, 'web')->post("/pterodactyl/power/{$service->id}/start")
            ->assertSessionHas('success', __('client.alerts.power_success'));
        $this->panelServers = [];

        $result = (new PterodactylServerType)->createAccount($this->pendingService($customer));

        $this->assertTrue($result->success, (string) $result->message);
        $this->assertCount(0, $this->panelCalls('POST', '#^application/users$#'));
        $this->assertSame($account['id'], $this->panelCalls('POST', '#^application/servers$#')[0]['body']['user']);
    }

    public function test_a_proven_account_keeps_an_external_id_set_by_someone_else(): void
    {
        $customer = Customer::factory()->create();
        $account = $this->addPanelUser($customer->email, 'OTHER-SYSTEM-7');
        $this->makeService($customer);

        $result = (new PterodactylServerType)->createAccount($this->pendingService($customer));

        $this->assertTrue($result->success, (string) $result->message);
        $this->assertCount(0, $this->panelCalls('PATCH', '#^application/users/#'));
        $this->assertSame('OTHER-SYSTEM-7', $this->panelUsers[$account['id']]['external_id']);
    }

    // ------------------------------------------------------------------ import

    public function test_import_keeps_the_server_owner_that_has_the_customer_email(): void
    {
        // a server created by hand on the panel, for an account created by hand with the customer's e-mail
        $customer = Customer::factory()->create();
        $account = $this->addPanelUser($customer->email);
        $panelServer = $this->addPanelServer($account['id']);
        $service = $this->pendingService($customer);

        $result = (new \App\Modules\Pterodactyl\ImportServicePterodactyl)->import($service, ['pterodactylserver_id' => $panelServer['id']]);

        $this->assertTrue($result->success, (string) $result->message);
        $details = $this->panelCalls('PATCH', "#^application/servers/{$panelServer['id']}/details$#");
        $this->assertSame($account['id'], $details[0]['body']['user']);
        $this->assertSame((string) $service->id, $details[0]['body']['external_id']);
        $this->assertSame('CLIENTXCMS-'.str_pad($customer->id, 5), $this->panelUsers[$account['id']]['external_id']);
        $this->assertSame($panelServer['id'], $service->fresh()->data['server_id']);
        $this->assertCount(0, $this->panelCalls('POST', '#^application/users$#'));
    }

    public function test_import_reports_an_error_instead_of_taking_over_an_account_that_only_shares_the_email(): void
    {
        $victim = $this->addPanelUser(self::OTHER_EMAIL);
        $panelServer = $this->addPanelServer($this->addPanelUser('owner@example.org')['id']);
        $customer = Customer::factory()->create(['email' => self::OTHER_EMAIL]);
        $service = $this->pendingService($customer);

        $result = (new \App\Modules\Pterodactyl\ImportServicePterodactyl)->import($service, ['pterodactylserver_id' => $panelServer['id']]);

        $this->assertFalse($result->success);
        $this->assertStringContainsString('not created by ClientXCMS for this customer', (string) $result->message);
        $this->assertNoPanelWrite();
        $this->assertSame($victim, $this->panelUsers[$victim['id']]);
    }

    public function test_import_does_not_hand_a_panel_administrator_account_to_a_customer(): void
    {
        $admin = $this->addPanelUser(self::OTHER_EMAIL, null, true);
        $panelServer = $this->addPanelServer($admin['id']);
        $customer = Customer::factory()->create(['email' => self::OTHER_EMAIL]);

        $result = (new \App\Modules\Pterodactyl\ImportServicePterodactyl)->import($this->pendingService($customer), ['pterodactylserver_id' => $panelServer['id']]);

        $this->assertFalse($result->success);
        $this->assertNoPanelWrite();
    }

    // ------------------------------------------------------------------ fixtures

    private function assertNoPanelWrite(): void
    {
        $writes = array_filter($this->panelCalls, fn ($call) => $call['method'] !== 'GET');
        $this->assertSame([], array_values($writes), 'no request that changes anything was sent to the panel');
    }

    private function staff(array $permissions): Admin
    {
        $this->seed(AdminSeeder::class);
        $staff = Admin::first();
        $role = $staff->role;
        $role->permissions()->detach();
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['label' => $name, 'group' => 'services']));
        }
        $role->is_admin = false;
        $role->save();

        return $staff->fresh();
    }

    private function product(array $eggs): Product
    {
        $server = $this->panel();
        $group = Group::first() ?? Group::factory()->create(['name' => 'Games', 'description' => 'Games', 'status' => 'active', 'sort_order' => 1]);
        $product = Product::factory(['group_id' => $group->id])->create(['type' => 'pterodactyl', 'status' => 'active']);
        // not PterodactylConfig::create(): the model's default attributes contain a column the table does not have
        \DB::table('pterodactyl_configs')->insert([
            'product_id' => $product->id, 'server_id' => $server->id, 'memory' => 2, 'disk' => 5, 'io' => 500, 'cpu' => 100,
            'eggs' => json_encode($eggs), 'location_id' => 1, 'backups' => 1, 'databases' => 1, 'allocations' => 1, 'swap' => 0,
            'dedicated_ip' => 0, 'oom_kill' => 0, 'server_name' => "%owner_username%'s server", 'server_description' => '%service_expiration%',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $product;
    }

    private function panel(): Server
    {
        return Server::where('type', 'pterodactyl')->first() ?? Server::create([
            'name' => 'Panel', 'port' => 443, 'username' => 'ptlc_CLIENT_KEY', 'password' => 'ptla_APPLICATION_KEY', 'type' => 'pterodactyl',
            'address' => self::PANEL_HOST, 'hostname' => self::PANEL_HOST, 'maxaccounts' => 0, 'status' => 'active',
        ]);
    }

    /** A delivered service of $owner: one panel server (external id = service id) under the owner's panel account. */
    private function makeService(Customer $owner, array $eggs = ['5---------1'], array $serverOverrides = [], string $status = 'active'): array
    {
        $product = $this->product($eggs);
        // the panel account ClientXCMS created for the customer, unless the test created another one before
        $account = $this->panelUserByEmail($owner->email) ?? $this->addPanelUser($owner->email, 'CLIENTXCMS-'.str_pad($owner->id, 5));
        $service = Service::factory()->create([
            'customer_id' => $owner->id, 'type' => 'pterodactyl', 'product_id' => $product->id,
            'server_id' => $this->panel()->id, 'status' => $status, 'name' => 'Server of '.$owner->id,
        ]);
        $panelServer = $this->addPanelServer($account['id'], array_merge(['external_id' => (string) $service->id], $serverOverrides));
        $this->panelCalls = [];

        return [$service->fresh(), $panelServer];
    }

    private function pendingService(Customer $customer): Service
    {
        $product = $this->product(['5---------1']);
        $this->panelCalls = [];

        return Service::factory()->create([
            'customer_id' => $customer->id, 'type' => 'pterodactyl', 'product_id' => $product->id,
            'server_id' => $this->panel()->id, 'status' => 'pending', 'data' => ['eggname' => 'Egg 5'],
        ])->fresh();
    }

    // ------------------------------------------------------------------ fake Pterodactyl panel

    private function addPanelUser(string $email, ?string $externalId = null, bool $rootAdmin = false): array
    {
        $id = $this->nextId++;

        return $this->panelUsers[$id] = [
            'id' => $id, 'external_id' => $externalId, 'uuid' => 'user-'.$id, 'username' => 'user'.$id, 'email' => $email,
            'first_name' => 'Panel', 'last_name' => 'User'.$id, 'language' => 'en', 'root_admin' => $rootAdmin, '2fa' => false,
        ];
    }

    private function panelUserByEmail(string $email): ?array
    {
        foreach ($this->panelUsers as $user) {
            if (strtolower($user['email']) === strtolower($email)) {
                return $user;
            }
        }

        return null;
    }

    private function addPanelServer(int $userId, array $overrides = []): array
    {
        $id = $this->nextId++;

        return $this->panelServers[$id] = array_replace_recursive([
            'id' => $id, 'external_id' => null, 'uuid' => 'server-'.$id, 'identifier' => 'ident'.$id, 'name' => 'server '.$id,
            'description' => '', 'suspended' => false, 'user' => $userId, 'node' => 1, 'allocation' => 1000 + $id, 'nest' => 1, 'egg' => 5,
            'limits' => ['memory' => 1024, 'swap' => 0, 'disk' => 1024, 'io' => 500, 'cpu' => 100],
            'feature_limits' => ['databases' => 0, 'allocations' => 1, 'backups' => 0],
            'container' => ['startup' => './start', 'image' => 'ghcr.io/test/image', 'installed' => 1, 'environment' => []],
            'relationships' => ['allocations' => ['object' => 'list', 'data' => [
                ['object' => 'allocation', 'attributes' => ['id' => 1000 + $id, 'ip' => '203.0.113.10', 'alias' => null, 'port' => 25000 + $id, 'assigned' => true]],
            ]]],
        ], $overrides);
    }

    private function panelCalls(?string $method = null, ?string $pathRegex = null): array
    {
        return array_values(array_filter($this->panelCalls, fn ($call) => ($method === null || $call['method'] === $method)
            && ($pathRegex === null || preg_match($pathRegex, $call['api'].'/'.$call['path']))));
    }

    private function fakePanel(): void
    {
        Http::fake(function (Request $request) {
            $parts = parse_url($request->url());
            if (($parts['host'] ?? '') !== self::PANEL_HOST || ! preg_match('#^/api/(application|client)/(.*)$#', $parts['path'] ?? '', $m)) {
                return $this->notFound();
            }
            [$api, $path, $query] = [$m[1], rtrim($m[2], '/'), urldecode($parts['query'] ?? '')];
            $body = json_decode($request->body(), true) ?: [];
            $this->panelCalls[] = ['method' => $request->method(), 'api' => $api, 'path' => $path, 'query' => $query, 'body' => $body];
            if (isset($this->panelAnswers[$request->method().' '.$path])) {
                return $this->panelAnswers[$request->method().' '.$path]();
            }
            if ($api === 'client') {
                if ($request->method() === 'POST' && preg_match('#^servers/[^/]+/power$#', $path)) {
                    return Http::response('', 204);
                }
                if ($request->method() === 'GET' && preg_match('#^servers/[^/]+/resources$#', $path)) {
                    return Http::response(['object' => 'stats', 'attributes' => ['current_state' => 'running', 'resources' => []]]);
                }

                return $this->notFound();
            }

            return $this->application($request->method(), $path, $query, $body);
        });
    }

    private function notFound()
    {
        return Http::response(['errors' => [['code' => 'NotFoundHttpException', 'status' => '404', 'detail' => 'Not found']]], 404);
    }

    private function collection(string $object, array $rows)
    {
        return Http::response([
            'object' => 'list',
            'data' => array_map(fn ($row) => ['object' => $object, 'attributes' => $row], array_values($rows)),
            'meta' => ['pagination' => ['total' => count($rows), 'count' => count($rows), 'per_page' => 250, 'current_page' => 1, 'total_pages' => 1]],
        ]);
    }

    private function application(string $method, string $path, string $query, array $body)
    {
        if ($path === 'users' && $method === 'GET') {
            preg_match('/filter\[email\]=([^&]*)/', $query, $m);

            return $this->collection('user', array_filter($this->panelUsers, fn ($u) => empty($m[1]) || stripos($u['email'], $m[1]) !== false));
        }
        if ($path === 'users' && $method === 'POST') {
            if ($this->panelUserByEmail($body['email'] ?? '')) {
                return Http::response(['errors' => [['code' => 'ValidationException', 'detail' => 'The email has already been taken.']]], 422);
            }
            $user = $this->addPanelUser($body['email'], $body['external_id'] ?? null);

            return Http::response(['object' => 'user', 'attributes' => $user], 201);
        }
        if (preg_match('#^users/external/(.+)$#', $path, $m)) {
            foreach ($this->panelUsers as $user) {
                if ((string) $user['external_id'] === $m[1]) {
                    return Http::response(['object' => 'user', 'attributes' => $user]);
                }
            }

            return $this->notFound();
        }
        if (preg_match('#^users/(\d+)$#', $path, $m) && isset($this->panelUsers[$m[1]])) {
            if ($method === 'PATCH') {
                $this->panelUsers[$m[1]] = array_replace($this->panelUsers[$m[1]], array_intersect_key($body, ['email' => 1, 'username' => 1, 'first_name' => 1, 'last_name' => 1, 'external_id' => 1]));
            }

            return Http::response(['object' => 'user', 'attributes' => $this->panelUsers[$m[1]]]);
        }
        if ($method === 'GET' && preg_match('#^nests/(\d+)/eggs/(\d+)$#', $path, $m)) {
            return Http::response(['object' => 'egg', 'attributes' => [
                'id' => (int) $m[2], 'nest' => (int) $m[1], 'name' => 'Egg '.$m[2], 'docker_image' => 'ghcr.io/test/egg', 'startup' => './egg',
                'relationships' => ['variables' => ['object' => 'list', 'data' => []]],
            ]]);
        }
        if ($path === 'servers' && $method === 'GET') {
            return $this->collection('server', $this->panelServers);
        }
        if ($path === 'servers' && $method === 'POST') {
            $server = $this->addPanelServer((int) $body['user'], ['external_id' => $body['external_id'] ?? null, 'egg' => $body['egg'] ?? 5]);

            return Http::response(['object' => 'server', 'attributes' => $server], 201);
        }
        if ($method === 'GET' && preg_match('#^servers/external/(.+)$#', $path, $m)) {
            foreach ($this->panelServers as $server) {
                if ((string) $server['external_id'] === $m[1]) {
                    return Http::response(['object' => 'server', 'attributes' => $server]);
                }
            }

            return $this->notFound();
        }
        if (preg_match('#^servers/(\d+)(?:/(build|details|startup|reinstall|suspend|unsuspend))?$#', $path, $m) && isset($this->panelServers[$m[1]])) {
            $id = (int) $m[1];
            if ($method === 'DELETE') {
                unset($this->panelServers[$id]);

                return Http::response('', 204);
            }
            if (in_array($m[2] ?? null, ['suspend', 'unsuspend'], true)) {
                $this->panelServers[$id]['suspended'] = $m[2] === 'suspend';
            }
            if ($method === 'POST') {
                return Http::response('', 204);
            }
            if ($method === 'PATCH' && ($m[2] ?? null) === 'details') {
                $this->panelServers[$id] = array_merge($this->panelServers[$id], array_intersect_key($body, ['name' => 1, 'user' => 1, 'description' => 1]));
            }
            if ($method === 'PATCH' && ($m[2] ?? null) === 'startup') {
                $this->panelServers[$id]['egg'] = $body['egg'] ?? $this->panelServers[$id]['egg'];
            }

            return Http::response(['object' => 'server', 'attributes' => $this->panelServers[$id]]);
        }

        return $this->notFound();
    }
}
