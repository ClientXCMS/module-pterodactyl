<?php

/*
 * This file is part of the CLIENTXCMS project.
 * This file is the property of the CLIENTXCMS association. Any unauthorized use, reproduction, or download is prohibited.
 * For more information, please consult our support: clientxcms.com/client/support.
 * Year: 2024
 */

namespace App\Modules\Pterodactyl\DTO;

use App\Exceptions\ServiceDeliveryException;
use App\Models\Account\Customer;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Modules\Pterodactyl\Http;

class PterodactylAccountDTO
{
    const ENDPOINT = 'users';

    const PER_PAGE = 250;

    public int $id;

    public ?string $external_id = null;

    public string $firstname;

    public string $lastname;

    public ?string $username = null;

    public string $email;

    public ?string $password = null;

    public bool $wasCreated = false;

    public function __construct(\stdClass $attributes, bool $wasCreated = false, ?string $password = null)
    {
        $this->id = (int) $attributes->id;
        $this->external_id = $attributes->external_id;
        $this->firstname = $attributes->first_name;
        $this->lastname = $attributes->last_name;
        $this->username = $attributes->username ?? null;
        $this->email = $attributes->email;
        $this->wasCreated = $wasCreated;
        $this->password = $password;
    }

    public static function createAccount(Customer $customer, Server $server, Service $service)
    {
        $externalId = self::freeExternalId($customer, $server);
        $password = \Str::random(16);
        $data = [
            'email' => $customer->email,
            'username' => \Str::slug($customer->firstname.'-'.$customer->lastname).'-'.$customer->id,
            'first_name' => $customer->firstname,
            'last_name' => $customer->lastname,
            'password' => $password,
            'root_admin' => false,
            'external_id' => $externalId,
        ];
        // Wisp server type does not require username
        if ($server->type == 'wisp') {
            unset($data['username']);
        }
        $response = Http::callApi($server, self::ENDPOINT, $data, 'POST');
        if ($response->successful()) {
            return new self($response->toJson()->attributes, true, $password);
        }
        throw new ServiceDeliveryException('Error while creating pterodactyl user : '.json_encode($response->toJson()), $service, $response->status());
    }

    /**
     * First external ID of the form CLIENTXCMS-<customer id> / CLIENTXCMS<n>-<customer id> not used on the panel.
     */
    private static function freeExternalId(Customer $customer, Server $server): string
    {
        $i = 0;
        $externalId = (string) 'CLIENTXCMS-'.str_pad($customer->id, 5);
        while (true) {
            $existingExternalId = Http::callApi($server, self::ENDPOINT.'/external/'.$externalId);
            if ($existingExternalId->status() == 404) {
                return $externalId;
            }
            $externalId = (string) "CLIENTXCMS$i-".str_pad($customer->id, 5);
            $i++;
        }
    }

    /**
     * Gives a panel account proven to belong to the customer (it holds one of the customer's servers) the
     * ClientXCMS external ID of the customer, so that it is still recognised once those servers are deleted.
     * An external ID set by someone else is never overwritten. Best effort: a failure is only logged.
     */
    public function linkToCustomer(Customer $customer, Server $server): void
    {
        if (trim((string) $this->external_id) !== '') {
            return;
        }
        $externalId = self::freeExternalId($customer, $server);
        $data = [
            'email' => $this->email,
            'username' => $this->username,
            'first_name' => $this->firstname,
            'last_name' => $this->lastname,
            'external_id' => $externalId,
        ];
        if ($server->type == 'wisp') {
            unset($data['username']);
        }
        $response = Http::callApi($server, self::ENDPOINT.'/'.$this->id, $data, 'PATCH');
        if ($response->successful()) {
            $this->external_id = $externalId;
        } else {
            logger()->warning('Could not set the external ID '.$externalId.' on the Pterodactyl account #'.$this->id.' of customer #'.$customer->id.' (HTTP '.$response->status().')');
        }
    }

    public static function isExternalIdOf(?string $externalId, Customer $customer): bool
    {
        return $externalId !== null && preg_match('/^CLIENTXCMS\d*-(\d+)\s*$/', $externalId, $matches) && (int) $matches[1] === (int) $customer->id;
    }

    public function resetPassword(Server $server, Service $service, ?string $password = null)
    {
        if ($password == null) {
            $password = \Str::random(16);
        }
        $request = Http::callApi($server, self::ENDPOINT.'/'.$this->id);
        if ($request->status() != 200) {
            throw new ServiceDeliveryException('Error while getting user', $service, $request->status());
        }
        $data = $request->toJson();
        $data = [
            'email' => $data->attributes->email,
            'username' => $data->attributes->username ?? null,
            'first_name' => $data->attributes->first_name,
            'last_name' => $data->attributes->last_name,
            'password' => $password,
        ];
        if ($server->type == 'wisp') {
            unset($data['username']);
        }
        $updateResult = Http::callApi($server, self::ENDPOINT.'/'.$this->id, $data, 'PATCH');
        if ($updateResult->status() != 200) {
            throw new ServiceDeliveryException('Error while updating user', $service, $updateResult->status());
        }
        $this->password = $password;

        return $this;
    }

    public static function getUserAccount(Customer $customer, Server $server, Service $service): PterodactylAccountDTO
    {
        $perPage = PterodactylAccountDTO::PER_PAGE;
        $initial = Http::callApi($server, 'users?filter[email]='.$customer->email.'&per_page='.$perPage);
        $userData = $initial->toJson()->data;
        $result = null;
        // Check if user is on the first page
        foreach ($userData as $key => $value) {
            if (strtolower($value->attributes->email) == strtolower($customer->email)) {
                $result = $value->attributes;
                break;
            }
        }
        // Check if user is other pages
        for ($i = 2; $i <= $initial->toJson()->meta->pagination->total_pages; $i++) {
            $userResult = Http::callApi($server, "users?per_page=$perPage&page=$i");
            $userData = $userResult->toJson()->data;
            foreach ($userData as $key => $value) {
                if (strtolower($value->attributes->email) == strtolower($customer->email)) {
                    $result = $value->attributes;
                    break;
                }
            }
            if ($result != null) {
                break;
            }
        }
        if ($result != null) {
            $account = new PterodactylAccountDTO($result);
            $servers = PterodactylServerDTO::getServersUser($account, $server);
            // The e-mail address is chosen by the customer and not necessarily verified: never take over
            // (and never reset the password of) a panel account that is not provably this customer's.
            if (! self::isExternalIdOf($account->external_id, $customer)) {
                if (! self::ownsServerOfCustomer($servers, $customer)) {
                    throw new ServiceDeliveryException('A Pterodactyl account already uses the e-mail address of customer #'.$customer->id.' but it was not created by ClientXCMS for this customer. Give it the external ID CLIENTXCMS-'.$customer->id.' on the panel if it really belongs to this customer, or change the customer e-mail address.', $service, 409);
                }
                // proven by one of the customer's servers: keep the link once these servers are gone
                $account->linkToCustomer($customer, $server);
            }
            if (count($servers) == 0 && ! $result->root_admin) {
                return $account->resetPassword($server, $service);
            }

            return $account;
        }

        return PterodactylAccountDTO::createAccount($customer, $server, $service);
    }

    /**
     * A panel account found by e-mail belongs to the customer only if ClientXCMS created it for this
     * customer (external ID CLIENTXCMS-<id> / CLIENTXCMS<n>-<id>, see createAccount(), checked with
     * isExternalIdOf()) or if it already owns a server delivered for one of this customer's services
     * (external ID <service id> for a Pterodactyl service, Box-<service id>-... for a Pterobox server).
     *
     * @param  PterodactylServerDTO[]  $servers  the servers owned by the account
     */
    private static function ownsServerOfCustomer(array $servers, Customer $customer): bool
    {
        $serviceIds = [];
        foreach ($servers as $panelServer) {
            $externalId = trim((string) $panelServer->externalId);
            if (ctype_digit($externalId)) {
                $serviceIds[] = (int) $externalId;
            } elseif (preg_match('/^Box-(\d+)-/', $externalId, $matches)) {
                $serviceIds[] = (int) $matches[1];
            }
        }

        return ! empty($serviceIds) && Service::where('customer_id', $customer->id)->whereIn('id', $serviceIds)->exists();
    }
}
